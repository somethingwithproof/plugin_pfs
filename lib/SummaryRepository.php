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
 * Reads the summary the reader stored per filesystem. The reader writes it
 * through CacheRepository, in the same transaction as the observations it
 * was computed from. A rate row's observed_at holds the read time its
 * counter was summed at (Summary::$counterAt). A counter row keeps its
 * oldest contributor's time even for a sum from different reads. The inode
 * gauge has its own time. Other gauges share the oldest capacity time.
 */
final class SummaryRepository {
	/**
	 * Initialize SummaryRepository.
	 *
	 * @param \PDO|false $connection
	 */
	public function __construct(private readonly \PDO|false $connection) {
	}

	/**
	 * Find.
	 *
	 * @param int $filesystemId
	 * @return ?Summary
	 */
	public function find(int $filesystemId): ?Summary {
		$rows = Row::rows(db_fetch_assoc_prepared('SELECT metric, value, members, observed_at, computed_at FROM plugin_pfs_summary WHERE filesystem_id = ?', [$filesystemId], true, $this->connection));

		if ($rows === []) {
			return null;
		}

		$known    = array_merge(Summary::GAUGES, Summary::COUNTERS, Summary::RATES);
		$values   = array_fill_keys($known, null);
		$members  = [];
		$at       = [];
		$oldest   = [];
		$observed = 0;
		$inodeAt  = null;
		$computed = 0;

		foreach ($rows as $row) {
			$metric = Row::string($row, 'metric');

			if (!in_array($metric, $known, true)) {
				continue;
			}

			$values[$metric] = Row::float($row, 'value');
			$computed        = Row::int($row, 'computed_at', 0, 0);
			$counter         = Summary::counterOf($metric);

			if ($counter !== null) {
				$at[$counter] = Row::int($row, 'observed_at', 0, 0);

				continue;
			}

			if ($metric === 'inode_max_pct') {
				// An empty read retains the last observation time for age only.
				$inodeAt = Row::int($row, 'observed_at', 0, 0) ?: null;

				if ($inodeAt === null) {
					$values[$metric] = null;
				}

				continue;
			}

			if (in_array($metric, Summary::COUNTERS, true)) {
				$oldest[$metric]  = Row::int($row, 'observed_at', 0, 0);
				$hash             = Row::string($row, 'members');
				$members[$metric] = preg_match('/^[0-9a-f]{40}$/', $hash) === 1 ? $hash : '';

				continue;
			}

			$observed = Row::int($row, 'observed_at', 0, 0);
		}

		return new Summary($values, $members, $observed, $computed, $at, $inodeAt, $oldest);
	}
}
