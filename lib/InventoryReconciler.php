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
 * Turns one run's node reports for one filesystem into inventory decisions
 * (REQ-INV-001 to REQ-INV-004), following the authoritative-node rule in
 * docs/research/failover.md:
 *
 *  1. A target is identified by filesystem, type, and index from its name;
 *     a target named for another filesystem is not stored, only counted.
 *  2. Reported by exactly one node read successfully this run: present, with
 *     that node as its source. Since failed reads report nothing, the
 *     freshest successful observation always wins over an older one from a
 *     node that failed.
 *  3. Reported by two or more nodes in the same run: conflict; neither value
 *     is used, never summed and never the larger.
 *  4. Not reported, while the node that last supplied it was read
 *     successfully this run: missing. Its row and history stay.
 *  5. Not reported, while its last source failed or was not read: unchanged,
 *     so its age shows the outage. A conflict ends as missing only when
 *     every node read this run answered without it.
 *  6. A filesystem holds at most MAX_TARGETS, and one node supplies at most
 *     MAX_NODE_TARGETS of them, missing ones included, so no node can take
 *     the space of all others. At a limit, a node's new targets take the
 *     place of targets that are missing and that nobody reviewed: its own at
 *     once, those of another node only after SPARE_AFTER seconds unseen, the
 *     longest unseen first. Targets nobody reviewed whose node was deleted,
 *     disabled, or moved are given up at once too, missing or not, because no read
 *     will ever report them missing. When new targets still do not fit, none of the
 *     node's is stored and its health shows a partial read; rules 2 to 5
 *     still apply to the targets already known.
 *
 * It decides only; the cache writer applies the plan.
 */
final class InventoryReconciler {
	/** Targets one filesystem may hold; the design goal is 2,000 (REQ-PERF-001). */
	public const MAX_TARGETS = 10000;

	/** Targets one node may supply. */
	public const MAX_NODE_TARGETS = 5000;

	/** Seconds unseen after which another node may take a missing target's place. */
	public const SPARE_AFTER = 7 * 86400;

	/**
	 * @param array<int, ?NodeReport> $reads    node id => usable report, or null for a failed read
	 * @param array<string, Target>   $existing target name => stored target of this filesystem
	 * @param int                     $now      time of this run
	 * @param ?list<int>              $active   ids of the nodes that serve this filesystem, or null when not known
	 */
	public static function reconcile(Filesystem $filesystem, array $reads, array $existing, int $now = 0, ?array $active = null): InventoryPlan {
		$reporters = [];
		$foreign   = [];
		$refused   = [];
		$total     = count($existing);
		$dropped   = [];
		$spare     = null;
		$supplied  = null;
		$orphan    = static fn (Target $t): bool => $active !== null && !in_array($t->sourceNodeId, $active, true);

		foreach ($reads as $nodeId => $report) {
			$known = [];
			$new   = [];

			foreach ($report->targets ?? [] as $name => $target) {
				if ($target->id->filesystem !== $filesystem->name) {
					$foreign[$nodeId] = ($foreign[$nodeId] ?? 0) + 1;
				} elseif (isset($existing[$name]) || isset($reporters[$name])) {
					$known[$name] = $target;
				} else {
					$new[$name] = $target;
				}
			}

			$supplied ??= array_count_values(array_map(static fn (Target $t): int => $t->sourceNodeId, array_values($existing)));

			$overNode  = ($supplied[$nodeId] ?? 0) + count($new) - self::MAX_NODE_TARGETS;
			$overTotal = $total + count($new) - self::MAX_TARGETS;

			if ($new !== [] && max($overNode, $overTotal) > 0) {
				$spare ??= self::spare($reads, $existing, $orphan);
				$own     = array_filter($spare, static fn (Target $t): bool => $t->sourceNodeId === $nodeId);
				$others  = array_filter($spare, static fn (Target $t): bool => $t->sourceNodeId !== $nodeId && ($t->lastSeen < $now - self::SPARE_AFTER || $orphan($t)));

				if ($overNode > count($own) || $overTotal > count($own) + count($others)) {
					$refused[$nodeId] = count($new);
					$new              = [];
				} else {
					$gone     = array_slice($own + $others, 0, max($overNode, $overTotal));
					$dropped += $gone;
					$spare    = array_diff_key($spare, $gone);
					$total   -= count($gone);
				}
			}

			$total += count($new);

			foreach ($known + $new as $name => $target) {
				$reporters[$name][$nodeId] = $target;
			}
		}

		$updates = [];

		foreach ($reporters as $name => $byNode) {
			$first = reset($byNode);

			if (count($byNode) > 1) {
				$updates[$name] = new TargetUpdate($first->id, $existing[$name] ?? null, Presence::Conflict, 0, null);

				continue;
			}

			$updates[$name] = new TargetUpdate($first->id, $existing[$name] ?? null, Presence::Present, (int) array_key_first($byNode), $first);
		}

		// A read whose new targets were refused was still answered in full, so
		// the known targets it leaves out are missing.
		$completeReads = array_filter($reads, static fn (?NodeReport $report): bool => $report !== null && $report->complete && !$report->partial);
		$allNodesAnswered = $reads !== [] && count($completeReads) === count($reads);

		foreach ($existing as $name => $target) {
			if (isset($updates[$name]) || $target->presence === Presence::Missing) {
				continue;
			}

			// Rule 4 needs its last source read successfully this run. A
			// conflict has no single source (the stored one is only the last
			// node that held it alone), so it ends as missing only when every
			// node read this run answered and none reports it.
			$source = $target->presence === Presence::Conflict ? 0 : $target->sourceNodeId;
			$seenBy = $source > 0
				? isset($completeReads[$source])
				: $allNodesAnswered;

			if ($seenBy) {
				$updates[$name] = new TargetUpdate($target->targetId, $target, Presence::Missing, $source, null);
			}
		}

		ksort($updates);

		return new InventoryPlan($updates, $foreign, $refused, $dropped);
	}

	/**
	 * Stored targets a full filesystem may give up: missing or without a
	 * serving node, never reviewed, and not reported in this run.
	 *
	 * @param array<int, ?NodeReport> $reads
	 * @param array<string, Target>   $existing
	 * @param \Closure(Target): bool  $orphan
	 *
	 * @return array<string, Target> longest unseen first
	 */
	private static function spare(array $reads, array $existing, \Closure $orphan): array {
		$spare = array_filter($existing, static fn (Target $t): bool => $t->review === Review::Proposed && ($t->presence === Presence::Missing || ($t->presence === Presence::Present && $orphan($t))));

		foreach ($reads as $report) {
			$spare = array_diff_key($spare, $report->targets ?? []);
		}

		uasort($spare, static fn (Target $a, Target $b): int => $a->lastSeen <=> $b->lastSeen);

		return $spare;
	}
}
