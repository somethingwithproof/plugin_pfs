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
 * Reads the inventory and records administrator review. The reader's
 * writes go through CacheRepository.
 */
final class TargetRepository {
	/**
	 * Initialize TargetRepository.
	 *
	 * @param \PDO|false $connection
	 */
	public function __construct(private readonly \PDO|false $connection) {
	}

	/**
	 * @return array<string, Target> target name => target
	 */
	public function forFilesystem(int $filesystemId, bool $strict = false): array {
		$result = db_fetch_assoc_prepared('SELECT * FROM plugin_pfs_target WHERE filesystem_id = ? ORDER BY type, target_index', [$filesystemId], true, $this->connection);

		if ($strict && !is_array($result)) {
			throw new \RuntimeException('Filesystem targets could not be read');
		}
		$out = [];

		foreach ($this->targets(Row::rows($result)) as $target) {
			$out[$target->name()] = $target;
		}

		return $out;
	}

	/**
	 * Indexed keyset pagination over a filesystem's targets (WHERE id > ? ORDER BY id ASC LIMIT ?),
	 * avoiding O(N) OFFSET scans on 10k-50k target filesystems.
	 *
	 * @return list<Target>
	 */
	public function forFilesystemPage(int $filesystemId, int $afterId = 0, int $limit = BatchUpserter::DEFAULT_PAGE_SIZE): array {
		$bounds = BatchUpserter::keysetBounds($afterId, $limit);

		return $this->targets(Row::rows(db_fetch_assoc_prepared(
			'SELECT * FROM plugin_pfs_target WHERE filesystem_id = ? AND id > ? ORDER BY id ASC LIMIT ?',
			[$filesystemId, $bounds['after_id'], $bounds['limit']],
			true,
			$this->connection,
		)));
	}

	/**
	 * @return list<Target>
	 */
	public function all(): array {
		return $this->targets(Row::rows(db_fetch_assoc_prepared('SELECT * FROM plugin_pfs_target ORDER BY filesystem_id, type, target_index', [], true, $this->connection)));
	}

	/**
	 * One page of the targets nobody reviewed yet. Cacti binds every value as
	 * a string, which MySQL refuses in LIMIT, so the integers are formatted in.
	 *
	 * @param list<int> $filesystemIds
	 *
	 * @return list<Target>
	 */
	public function proposed(array $filesystemIds, int $limit, int $offset): array {
		if ($filesystemIds === []) {
			return [];
		}

		return $this->targets(Row::rows(db_fetch_assoc_prepared('SELECT * FROM plugin_pfs_target WHERE review = ? AND filesystem_id IN (' . implode(', ', array_fill(0, count($filesystemIds), '?')) . ') ORDER BY filesystem_id, type, target_index' . sprintf(' LIMIT %d OFFSET %d', $limit, $offset), [Review::Proposed->value, ...$filesystemIds], true, $this->connection)));
	}

	/**
	 * @param list<int> $filesystemIds
	 */
	public function countProposed(array $filesystemIds): int {
		if ($filesystemIds === []) {
			return 0;
		}

		return (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_pfs_target WHERE review = ? AND filesystem_id IN (' . implode(', ', array_fill(0, count($filesystemIds), '?')) . ')', [Review::Proposed->value, ...$filesystemIds], '', true, $this->connection);
	}

	/**
	 * Find.
	 *
	 * @param int $id
	 * @return ?Target
	 */
	public function find(int $id): ?Target {
		$row = db_fetch_row_prepared('SELECT * FROM plugin_pfs_target WHERE id = ?', [$id], true, $this->connection);

		return is_array($row) ? Target::fromRow($row) : null;
	}

	/**
	 * Review.
	 *
	 * @param int $id
	 * @param Review $review
	 * @return bool
	 */
	public function review(int $id, Review $review): bool {
		return $this->find($id) !== null && db_execute_prepared('UPDATE plugin_pfs_target SET review = ? WHERE id = ?', [$review->value, $id], true, $this->connection);
	}

	/**
	 * @param list<array<array-key, mixed>> $rows
	 *
	 * @return list<Target>
	 */
	private function targets(array $rows): array {
		$out = [];

		foreach ($rows as $row) {
			$target = Target::fromRow($row);

			if ($target !== null) {
				$out[] = $target;
			}
		}

		return $out;
	}
}
