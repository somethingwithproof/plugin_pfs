<?php
/*
 * SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This file is part of plugin_pfs, a plugin for Cacti.
 * https://github.com/somethingwithproof/plugin_pfs
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation; either version 2 of the License, or (at your option)
 * any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 */

namespace Somethingwithproof\Pfs;

/**
 * Applies one reader run's results for one filesystem: targets, their
 * observations, the node health rows, and the summary computed from them,
 * in one transaction that commits
 * only while the run's lease is held (REQ-READ-004). A run that lost its
 * lease, or whose transaction InnoDB ended, writes nothing; every statement
 * is an upsert keyed on the target and value, so the next run simply writes
 * again.
 *
 * Missing targets keep their observations, so their age keeps growing from
 * the last real read. Values of a failed node are never touched, because
 * the plan holds no update for them.
 */
final class CacheRepository {
	/** O(1) lookup map of KiB capacity metrics stored in value_kib BIGINT UNSIGNED. */
	private const KIB_METRIC_MAP = [
		'kbytes_total' => true,
		'kbytes_free'  => true,
		'kbytes_avail' => true,
	];

	/** Observation table columns in insert order. */
	private const OBS_COLUMNS = [
		'target_id', 'metric', 'value', 'value_kib', 'observed_at', 'ingested_at',
		'source_node_id', 'expected_interval', 'continuity', 'start_marker', 'epoch',
	];

	/** Observation table columns updated on duplicate key. */
	private const OBS_UPDATE_COLUMNS = [
		'value', 'value_kib', 'observed_at', 'ingested_at', 'source_node_id',
		'expected_interval', 'continuity', 'start_marker', 'epoch',
	];

	/**
	 * Initialize CacheRepository.
	 *
	 * @param \PDO|false $connection
	 */
	public function __construct(private readonly \PDO|false $connection) {
	}

	/**
	 * Upsert observations in streamed 500-row multi-row INSERT statements so
	 * large filesystems execute O(targets / 500) SQL round-trips in O(batchSize)
	 * working memory.
	 *
	 * @param iterable<array{target_id: int, observation: Observation}> $entries
	 * @param int                                                       $batchSize
	 *
	 * @return int
	 */
	public function upsertObservationsBatch(iterable $entries, int $batchSize = BatchUpserter::DEFAULT_BATCH_SIZE): int {
		$rowStream = (static function (iterable $items): \Generator {
			foreach ($items as $entry) {
				$o      = $entry['observation'];
				$valKib = isset(self::KIB_METRIC_MAP[$o->metric]) ? FramedReportParser::kibToUint64($o->value) : null;

				yield [
					$entry['target_id'],
					$o->metric,
					$o->value,
					$valKib,
					$o->observedAt,
					$o->ingestedAt,
					$o->sourceNodeId,
					$o->expectedInterval,
					$o->continuity->value,
					$o->startMarker ?? '',
					$o->epoch,
				];
			}
		})($entries);

		$batches = BatchUpserter::streamUpsertBatches(
			'plugin_pfs_observation',
			self::OBS_COLUMNS,
			$rowStream,
			self::OBS_UPDATE_COLUMNS,
			$batchSize,
		);

		return BatchUpserter::execute(
			$batches,
			fn (string $sql, array $params): bool => TransactionStateRepository::write($sql, $params, $this->connection),
		);
	}

	/**
	 * Apply targets, batched observations, node health, and summary within one
	 * lease-verified database transaction.
	 *
	 * @param int                                                                $pollerId
	 * @param string                                                             $holder
	 * @param int                                                                $now
	 * @param Filesystem                                                         $filesystem
	 * @param list<array{update: TargetUpdate, observations: list<Observation>}> $writes
	 * @param list<NodeHealth>                                                   $health
	 * @param ?Summary                                                           $summary
	 * @param list<Target>                                                       $dropped targets removed to make room for new ones
	 *
	 * @return bool
	 */
	public function apply(int $pollerId, string $holder, int $now, Filesystem $filesystem, array $writes, array $health, ?Summary $summary = null, array $dropped = []): bool {
		if (!TransactionStateRepository::begin($this->connection)) {
			return false;
		}

		$ok         = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_pfs_reader WHERE poller_id = ? AND holder = ? AND expires_at >= ? FOR UPDATE', [$pollerId, $holder, $now], '', false, $this->connection) === 1;
		$obsPending = [];

		foreach (array_chunk($dropped, BatchUpserter::DEFAULT_BATCH_SIZE) as $targets) {
			$ok = $ok && $this->drop($targets) && $this->inTransaction();
		}

		foreach ($writes as $write) {
			if (!$ok) {
				break;
			}

			$targetId = $this->target($filesystem, $write['update'], $now);
			$ok       = $targetId > 0 && $this->inTransaction();

			if (!$ok) {
				break;
			}

			foreach ($write['observations'] as $observation) {
				$obsPending[] = ['target_id' => $targetId, 'observation' => $observation];

				if (count($obsPending) >= BatchUpserter::DEFAULT_BATCH_SIZE) {
					$ok         = $this->upsertObservationsBatch($obsPending) >= 0 && $this->inTransaction();
					$obsPending = [];

					if (!$ok) {
						break;
					}
				}
			}
		}

		if ($ok && $obsPending !== []) {
			$ok = $this->upsertObservationsBatch($obsPending) >= 0 && $this->inTransaction();
		}

		foreach ($health as $record) {
			if (!$ok) {
				break;
			}

			$ok = $this->health($record) && $this->inTransaction();
		}

		foreach ($summary === null ? [] : $summary->values as $metric => $value) {
			if (!$ok || $summary === null) {
				break;
			}

			$ok = $this->summary($filesystem->id, $metric, $value, $summary) && $this->inTransaction();
		}

		if ($ok && TransactionStateRepository::commit($this->connection)) {
			return true;
		}

		TransactionStateRepository::rollback($this->connection);

		return false;
	}

	/**
	 * Remove targets and their observations. The conditions are checked again
	 * here, since an administrator may have reviewed a target or enabled its
	 * node meanwhile. When one no longer holds, nothing is written: the new
	 * targets were planned into its place.
	 *
	 * @param list<Target> $targets
	 */
	private function drop(array $targets): bool {
		$ids  = array_map(static fn (Target $t): int => $t->id, $targets);
		$in   = implode(', ', array_fill(0, count($ids), '?'));
		$only = "t.id IN ($in) AND t.review = ? AND (t.presence = ? OR (t.presence = ? AND NOT EXISTS (SELECT 1 FROM plugin_pfs_node n INNER JOIN plugin_pfs_filesystem f ON f.id = n.filesystem_id AND f.poller_id = n.poller_id WHERE n.id = t.source_node_id AND n.filesystem_id = t.filesystem_id AND n.admin_state = ?)))";
		$args = array_merge($ids, [Review::Proposed->value, Presence::Missing->value, Presence::Present->value, AdminState::Enabled->value]);

		return (int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_pfs_target t WHERE $only FOR UPDATE", $args, '', false, $this->connection) === count($ids)
			&& TransactionStateRepository::write("DELETE FROM plugin_pfs_observation WHERE target_id IN ($in)", $ids, $this->connection)
			&& TransactionStateRepository::write("DELETE FROM plugin_pfs_target WHERE id IN ($in)", $ids, $this->connection);
	}

	/**
	 * Upsert the target and return its id. A new target is proposed for
	 * review; review is never changed here.
	 *
	 * @param Filesystem   $filesystem
	 * @param TargetUpdate $update
	 * @param int          $now
	 *
	 * @return int
	 */
	private function target(Filesystem $filesystem, TargetUpdate $update, int $now): int {
		$present  = $update->presence === Presence::Present;
		$report   = $update->report;
		$lastSeen = $present ? $now : ($update->existing->lastSeen ?? 0);

		$ok = TransactionStateRepository::write('INSERT INTO plugin_pfs_target (filesystem_id, type, target_index, name, review, presence, condition_state, condition_flags, recovery, source_node_id, first_seen, last_seen)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), presence = VALUES(presence), condition_state = VALUES(condition_state), condition_flags = VALUES(condition_flags), recovery = VALUES(recovery),
				source_node_id = IF(VALUES(source_node_id) > 0, VALUES(source_node_id), source_node_id), last_seen = GREATEST(last_seen, VALUES(last_seen))', [
			$filesystem->id, $update->id->type->value, $update->id->index, $update->id->name(), Review::Proposed->value, $update->presence->value,
			($report->condition ?? ($update->presence === Presence::Missing ? ($update->existing->condition ?? Condition::Unknown) : Condition::Unknown))->value,
			// As the condition: a missing target keeps what it last reported.
			($report === null && $update->presence === Presence::Missing ? $update->existing?->flags : $report?->flags)?->stored() ?? '',
			$report->recovery ?? '', $present ? $update->sourceNodeId : 0, $present ? $now : 0, $lastSeen,
		], $this->connection);

		return $ok ? (int) db_fetch_insert_id($this->connection) : 0;
	}

	/**
	 * Summary.
	 *
	 * @param int     $filesystemId
	 * @param string  $metric
	 * @param ?float  $value
	 * @param Summary $summary
	 *
	 * @return bool
	 */
	private function summary(int $filesystemId, string $metric, ?float $value, Summary $summary): bool {
		$counter = Summary::counterOf($metric);
		$valKib  = isset(self::KIB_METRIC_MAP[$metric]) ? FramedReportParser::kibToUint64($value) : null;

		// A rate row keeps its counter's read time, which the next run's rate
		// is measured from (SummaryRepository).
		$observedAt = $counter === null ? $summary->capacityAt : ($summary->counterAt[$counter] ?? 0);

		if ($metric === 'inode_max_pct') {
			$observedAt = $summary->inodeAt ?? $observedAt;
		} elseif (in_array($metric, Summary::COUNTERS, true)) {
			$observedAt = $summary->counterObservedAt($metric);
		}

		return TransactionStateRepository::write('INSERT INTO plugin_pfs_summary (filesystem_id, metric, value, value_kib, members, observed_at, computed_at)
			VALUES (?, ?, ?, ?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE value = VALUES(value), value_kib = VALUES(value_kib), members = VALUES(members), observed_at = VALUES(observed_at), computed_at = VALUES(computed_at)', [
			$filesystemId, $metric, $value, $valKib, $summary->members[$metric] ?? '', $observedAt, $summary->computedAt,
		], $this->connection);
	}

	/**
	 * Health.
	 *
	 * @param NodeHealth $h
	 *
	 * @return bool
	 */
	private function health(NodeHealth $h): bool {
		return TransactionStateRepository::write('INSERT INTO plugin_pfs_node_health (node_id, last_attempt, last_success, duration, bytes, outcome, error, version, unexpected_sections, rejected_names)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE last_attempt = VALUES(last_attempt), last_success = VALUES(last_success), duration = VALUES(duration), bytes = VALUES(bytes), outcome = VALUES(outcome),
				error = VALUES(error), version = VALUES(version), unexpected_sections = VALUES(unexpected_sections), rejected_names = VALUES(rejected_names)', [
			$h->nodeId, $h->lastAttempt, $h->lastSuccess, $h->duration, $h->bytes, $h->outcome->value, $h->error->value ?? '', $h->version ?? '', $h->unexpectedSections, $h->rejectedNames,
		], $this->connection);
	}

	/**
	 * The transaction is checked after every statement, and the run's writes
	 * for this filesystem are abandoned when it has ended.
	 *
	 * @return bool
	 */
	private function inTransaction(): bool {
		return TransactionStateRepository::held($this->connection);
	}
}
