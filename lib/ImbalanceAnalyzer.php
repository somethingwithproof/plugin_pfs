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
 * Capacity, fill-ratio, target imbalance, headroom, and status-flag analysis
 * across OSTs and MDTs (REQ-CAP-001 to REQ-CAP-005).
 *
 * Enforces REQ-CAP-004: summary imbalance and headroom values are published
 * only when contributing observations fall within one reader interval of the
 * newest observation, and missing_targets is always reported alongside them.
 */
final class ImbalanceAnalyzer {
	/** Default warn fill pct constant. */
	public const DEFAULT_WARN_FILL_PCT     = 80.0;
	/** Default crit fill pct constant. */
	public const DEFAULT_CRIT_FILL_PCT     = 90.0;
	/** Default warn spread pct constant. */
	public const DEFAULT_WARN_SPREAD_PCT   = 15.0;
	/** Default crit spread pct constant. */
	public const DEFAULT_CRIT_SPREAD_PCT   = 30.0;

	/**
	 * Compute detailed OST/MDT fill ratios, skew/imbalance index, headroom,
	 * missing target count, and per-target status flags using single-pass
	 * Welford online variance so summary statistics require O(1) extra memory.
	 *
	 * @param list<SummaryTarget> $targets
	 * @param int                 $interval
	 * @param int                 $topK
	 * @param ?int                $now      optional current Unix timestamp for absolute freshness checks
	 *
	 * @return array{
	 *   severity: string,
	 *   targets_total: int,
	 *   targets_contributing: int,
	 *   missing_targets: int,
	 *   ost_count: int,
	 *   mdt_count: int,
	 *   fill_max_pct: ?float,
	 *   fill_min_pct: ?float,
	 *   fill_mean_pct: ?float,
	 *   fill_spread_pct: ?float,
	 *   imbalance_index: ?float,
	 *   headroom_min_pct: ?float,
	 *   headroom_min_kbytes: ?float,
	 *   headroom_kbytes_total: ?float,
	 *   mdt_fill_max_pct: ?float,
	 *   mdt_inode_max_pct: ?float,
	 *   mdt_headroom_min_pct: ?float,
	 *   top_skewed_targets: list<array{name: string, type: string, fill_pct: float, skew_delta_pct: ?float, headroom_pct: ?float, status_flags: list<string>, unknown_flags: list<string>}>,
	 *   targets: list<array{name: string, type: string, presence: string, condition: string, fill_pct: ?float, inode_pct: ?float, headroom_pct: ?float, kbytes_avail: ?float, status_flags: list<string>, unknown_flags: list<string>}>
	 * }
	 */
	public static function analyze(array $targets, int $interval, int $topK = TopKTracker::DEFAULT_K, ?int $now = null): array {
		$interval = max(1, $interval);
		$newest   = 0;

		foreach ($targets as $target) {
			if ($target->review === Review::Ignored) {
				continue;
			}

			foreach ($target->values as $observation) {
				// Match FreshnessEvaluator's one-interval clock skew allowance.
				// A bad timestamp must not age out the other targets.
				if ($now !== null && $observation->observedAt - $now > $interval) {
					continue;
				}

				if ($observation->observedAt > $newest) {
					$newest = $observation->observedAt;
				}
			}
		}

		$reference = $now !== null ? max($now, $newest) : $newest;

		$consideredCount = 0;
		$ostCount        = 0;
		$mdtCount        = 0;
		$contributing    = 0;
		$allOstsFresh    = true;
		$kbAvailTotal    = 0.0;
		$ostFillCount    = 0;
		$ostFillSum      = 0.0;
		$ostFillMean     = 0.0;
		$ostFillM2       = 0.0;
		$ostFillMin      = null;
		$ostFillMax      = null;
		$ostAvailMin     = null;
		$mdtFillMax      = null;
		$mdtInodeMax     = null;
		$targetDetails   = [];

		foreach ($targets as $target) {
			if ($target->review === Review::Ignored) {
				continue;
			}

			$consideredCount++;
			$isOst = $target->id->type === TargetType::Ost;

			if ($isOst) {
				$ostCount++;
			} else {
				$mdtCount++;
			}

			$totalObs  = $target->values['kbytes_total'] ?? null;
			$freeObs   = $target->values['kbytes_free'] ?? null;
			$availObs  = $target->values['kbytes_avail'] ?? null;
			$fTotalObs = $target->values['files_total'] ?? null;
			$fFreeObs  = $target->values['files_free'] ?? null;

			$present      = $target->presence === Presence::Present;
			$bytesFresh   = $present
				&& self::isFresh($totalObs, $reference, $interval)
				&& self::isFresh($freeObs, $reference, $interval)
				&& self::isFresh($availObs, $reference, $interval);
			$inodesFresh  = $present
				&& self::isFresh($fTotalObs, $reference, $interval)
				&& self::isFresh($fFreeObs, $reference, $interval);
			$fillPct      = $bytesFresh ? UsedPercent::space($totalObs?->value, $freeObs?->value, $availObs?->value) : null;
			$inodePct     = $inodesFresh ? UsedPercent::inodes($fTotalObs?->value, $fFreeObs?->value) : null;
			$headroom     = $fillPct === null ? null : max(0.0, round(100.0 - $fillPct, 2));
			$availKb      = $bytesFresh ? $availObs?->value : null;
			$filesFreeVal = ($present && self::isFresh($fFreeObs, $reference, $interval)) ? $fFreeObs?->value : null;
			$flags        = self::statusFlags($target, $availKb, $filesFreeVal);

			$targetDetails[] = [
				'name'         => $target->id->name(),
				'type'         => $target->id->type->value,
				'presence'     => $target->presence->value,
				'condition'    => $target->condition->value,
				'fill_pct'     => $fillPct,
				'inode_pct'    => $inodePct,
				'headroom_pct' => $headroom,
				'kbytes_avail' => $availKb,
				'status_flags' => $flags['set'],
				'unknown_flags' => $flags['unknown'],
			];

			if (!$isOst && $inodePct !== null && ($mdtInodeMax === null || $inodePct > $mdtInodeMax)) {
				$mdtInodeMax = $inodePct;
			}

			if ($fillPct === null) {
				if ($isOst) {
					$allOstsFresh = false;
				}

				continue;
			}

			$contributing++;

			if ($isOst) {
				// REQ-CAP-003: every OST counts, whatever its condition. A full or
				// degraded OST is the one an operator most needs to see here.
				$ostFillCount++;
				$ostFillSum  += $fillPct;
				$delta        = $fillPct - $ostFillMean;
				$ostFillMean += $delta / $ostFillCount;
				$ostFillM2   += $delta * ($fillPct - $ostFillMean);

				if ($ostFillMax === null || $fillPct > $ostFillMax) {
					$ostFillMax = $fillPct;
				}

				if ($ostFillMin === null || $fillPct < $ostFillMin) {
					$ostFillMin = $fillPct;
				}

				if ($availKb !== null) {
					$kbAvailTotal += $availKb;

					if ($ostAvailMin === null || $availKb < $ostAvailMin) {
						$ostAvailMin = $availKb;
					}
				} else {
					$allOstsFresh = false;
				}
			} else {
				if ($mdtFillMax === null || $fillPct > $mdtFillMax) {
					$mdtFillMax = $fillPct;
				}
			}
		}

		$missing = $consideredCount - $contributing;

		// REQ-CAP-004: summary fill/imbalance values are unknown unless every OST observation is within one reader interval.
		$fillMax        = null;
		$fillMin        = null;
		$fillMean       = null;
		$fillSpread     = null;
		$imbalanceIndex = null;
		$headroomMinPct = null;
		$headroomMinKb  = null;
		$headroomTotal  = null;

		if ($ostCount > 0 && $allOstsFresh && $ostFillCount > 0 && $ostFillMax !== null && $ostFillMin !== null) {
			$fillMax        = $ostFillMax;
			$fillMin        = $ostFillMin;
			$fillMean       = round($ostFillSum / $ostFillCount, 2);
			$fillSpread     = round($fillMax - $fillMin, 2);
			$headroomMinPct = max(0.0, round(100.0 - $fillMax, 2));
			$headroomTotal  = $kbAvailTotal;
			$headroomMinKb  = $ostAvailMin;
			$imbalanceIndex = $ostFillCount >= 2 ? round(sqrt($ostFillM2 / $ostFillCount), 2) : null;
		}

		$mdtHeadroomMin = $mdtFillMax !== null ? max(0.0, round(100.0 - $mdtFillMax, 2)) : null;
		$severity       = self::classifySeverity($fillMax, $fillSpread, $mdtFillMax, $mdtInodeMax, $missing, $ostCount);
		$topSkew        = TopKTracker::topSkewedTargets($targetDetails, $fillMean, $topK);

		return [
			'severity'              => $severity,
			'targets_total'         => $consideredCount,
			'targets_contributing'  => $contributing,
			'missing_targets'       => $missing,
			'ost_count'             => $ostCount,
			'mdt_count'             => $mdtCount,
			'fill_max_pct'          => $fillMax,
			'fill_min_pct'          => $fillMin,
			'fill_mean_pct'         => $fillMean,
			'fill_spread_pct'       => $fillSpread,
			'imbalance_index'       => $imbalanceIndex,
			'headroom_min_pct'      => $headroomMinPct,
			'headroom_min_kbytes'   => $headroomMinKb,
			'headroom_kbytes_total' => $headroomTotal,
			'mdt_fill_max_pct'      => $mdtFillMax,
			'mdt_inode_max_pct'     => $mdtInodeMax,
			'mdt_headroom_min_pct'  => $mdtHeadroomMin,
			'top_skewed_targets'    => $topSkew,
			'targets'               => $targetDetails,
		];
	}

	/**
	 * Target status flags (REQ-CAP-005), split into those set and those the
	 * source did not report. A flag in neither list is clear. Space and
	 * inodes come from the counts: the displayed percentages round up to 100
	 * even when blocks or inodes remain.
	 *
	 * @param SummaryTarget $target
	 * @param ?float        $availKb
	 * @param ?float        $filesFree
	 *
	 * @return array{set: list<string>, unknown: list<string>}
	 */
	private static function statusFlags(SummaryTarget $target, ?float $availKb, ?float $filesFree): array {
		$full  = $target->presence === Presence::Present && $target->condition === Condition::OutOfSpace;
		$flags = ($target->flags ?? TargetFlags::fromCondition($target->condition))->all() + [
			'out_of_space'  => $full ? true : ($availKb === null ? null : $availKb === 0.0),
			'out_of_inodes' => $filesFree === null ? null : $filesFree === 0.0,
		];

		return ['set' => array_keys($flags, true, true), 'unknown' => array_keys($flags, null, true)];
	}

	/**
	 * Check whether an observation exists and falls within one interval of the reference time.
	 *
	 * @param ?Observation $observation
	 * @param int          $reference
	 * @param int          $interval
	 *
	 * @return bool
	 */
	private static function isFresh(?Observation $observation, int $reference, int $interval): bool {
		return $observation !== null
			&& $observation->observedAt > 0
			&& $observation->observedAt <= $reference
			&& ($reference - $observation->observedAt) < $interval;
	}

	/**
	 * Classify severity.
	 *
	 * @param ?float $fillMax
	 * @param ?float $spread
	 * @param ?float $mdtFillMax
	 * @param ?float $mdtInodeMax
	 * @param int    $missing
	 * @param int    $ostCount
	 *
	 * @return string
	 */
	private static function classifySeverity(?float $fillMax, ?float $spread, ?float $mdtFillMax, ?float $mdtInodeMax, int $missing, int $ostCount): string {
		if (
			($fillMax !== null && $fillMax >= self::DEFAULT_CRIT_FILL_PCT)
			|| ($spread !== null && $spread >= self::DEFAULT_CRIT_SPREAD_PCT)
			|| ($mdtFillMax !== null && $mdtFillMax >= self::DEFAULT_CRIT_FILL_PCT)
			|| ($mdtInodeMax !== null && $mdtInodeMax >= self::DEFAULT_CRIT_FILL_PCT)
		) {
			return 'critical';
		}

		if (
			($fillMax !== null && $fillMax >= self::DEFAULT_WARN_FILL_PCT)
			|| ($spread !== null && $spread >= self::DEFAULT_WARN_SPREAD_PCT)
			|| ($mdtFillMax !== null && $mdtFillMax >= self::DEFAULT_WARN_FILL_PCT)
			|| ($mdtInodeMax !== null && $mdtInodeMax >= self::DEFAULT_WARN_FILL_PCT)
		) {
			return 'warning';
		}

		if ($ostCount === 0 || $fillMax === null) {
			return $missing > 0 ? 'unknown' : 'ok';
		}

		if ($missing > 0) {
			return 'warning';
		}

		return 'ok';
	}
}
