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
 * Reconciled target creations, updates, and missing-target transitions.
 */
final readonly class InventoryPlan {
	/**
	 * @param array<string, TargetUpdate> $updates target name => decision
	 * @param array<int, int>             $foreign node id => targets of another filesystem it reported
	 * @param array<int, int>             $refused node id => new targets refused because the filesystem would exceed its limit
	 * @param array<string, Target>       $dropped target name => stored target removed to make room
	 */
	public function __construct(
		public array $updates,
		public array $foreign,
		public array $refused = [],
		public array $dropped = [],
	) {
	}
}
