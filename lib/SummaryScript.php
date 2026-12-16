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
 * Answers the "Parallel Filesystem Summary" script server input: every
 * summary value as name:value pairs in one call (ADR 0011), from the summary
 * the reader stored. Nothing here contacts a node.
 *
 * Gauges are served while their oldest contributing observation is
 * current or delayed, counters and their rates only while it is current
 * (ADR 0012), and age whenever anything was ever observed. A counter can
 * trail capacity. Its oldest contribution must still be current, and a
 * rate also needs a common read time.
 */
final class SummaryScript {
	/**
	 * Initialize SummaryScript.
	 *
	 * @param FilesystemRepository $filesystems
	 * @param SummaryRepository $summaries
	 * @param Clock $clock
	 */
	public function __construct(
		private readonly FilesystemRepository $filesystems,
		private readonly SummaryRepository $summaries,
		private readonly Clock $clock,
	) {
	}

	/**
	 * Answer.
	 *
	 * @param int $hostId
	 * @return string
	 */
	public function answer(int $hostId): string {
		$filesystem = $hostId > 0 ? $this->filesystems->findByHost($hostId) : null;
		$summary    = $filesystem === null ? null : $this->summaries->find($filesystem->id);

		return self::format($summary, $filesystem->interval ?? Filesystem::DEFAULT_INTERVAL, $this->clock);
	}

	/**
	 * Format.
	 *
	 * @param ?Summary $summary
	 * @param int $interval
	 * @param Clock $clock
	 * @return string
	 */
	public static function format(?Summary $summary, int $interval, Clock $clock): string {
		// A fresh inode-only read confirms that all byte readings are
		// missing. A retained timestamp by itself confirms nothing.
		$missing    = $summary?->value('targets_missing');
		$allMissing = $missing !== null && $missing === $summary->value('targets_total');
		$evaluator  = new FreshnessEvaluator($clock);
		$freshness  = $summary === null || $allMissing
			? Freshness::Never
			: $evaluator->evaluate($summary->capacityAt, $interval);
		$inode      = $summary?->inodeAt === null ? $freshness : $evaluator->evaluate($summary->inodeAt, $interval);
		$inodeOnly  = $allMissing && $summary?->value('inode_max_pct') !== null;
		$pairs      = [];

		foreach (Summary::GAUGES as $name) {
			$state   = $name === 'inode_max_pct' || ($name === 'targets_missing' && $inodeOnly) ? $inode : $freshness;
			$served  = $state === Freshness::Current || $state === Freshness::Delayed;
			$pairs[] = $name . ':' . ($served ? Number::format($summary?->value($name)) : 'U');
		}

		foreach (Summary::COUNTERS as $name) {
			$read    = $evaluator->evaluate($summary?->counterObservedAt($name) ?? 0, $interval);
			$served  = $freshness === Freshness::Current && $read === Freshness::Current;
			$pairs[] = $name . ':' . ($served ? Number::format($summary?->value($name)) : 'U');
		}

		foreach (Summary::COUNTERS as $counter) {
			$read    = $evaluator->evaluate($summary?->counterAt[$counter] ?? 0, $interval);
			$served  = $freshness === Freshness::Current && $read === Freshness::Current;
			$pairs[] = $counter . Summary::RATE_SUFFIX . ':' . ($served ? Number::format($summary?->value($counter . Summary::RATE_SUFFIX)) : 'U');
		}

		$age     = $summary === null || $summary->observedAt <= 0 ? null : (float) max(0, $clock->now() - $summary->observedAt);
		$pairs[] = Summary::AGE . ':' . Number::format($age);

		return implode(' ', $pairs);
	}
}
