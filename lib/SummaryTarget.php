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
 * A target as the summary sees it after a reader run: its identity, review,
 * presence, and condition, and its cached observations by value name.
 */
final readonly class SummaryTarget {
	/**
	 * @param array<string, Observation> $values value name => observation
	 */
	public function __construct(
		public TargetId $id,
		public Review $review,
		public Presence $presence,
		public Condition $condition,
		public array $values,
		public ?TargetFlags $flags = null,
	) {
	}

	/**
	 * Value.
	 *
	 * @param string $metric
	 * @return ?Observation
	 */
	public function value(string $metric): ?Observation {
		return $this->values[$metric] ?? null;
	}
}
