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
 * Node-local I/O and metadata counters collected from one reporting node
 * (for example IBM Storage Scale mmpmon fs_io_s and io_s).
 *
 * Kept separate from shared TargetId capacity targets so multiple nodes
 * reporting per-node activity for the same filesystem do not collide in
 * InventoryReconciler::reconcile(), and node-wide io_s totals are never
 * assigned to an arbitrary filesystem.
 */
final readonly class NodeIoMetrics {
	/**
	 * Initialize node-local I/O counters.
	 *
	 * @param ?string                              $nodeName    reported node hostname (_nn_) or address (_n_)
	 * @param ?array<string, ?float>               $nodeTotals  node-wide counters (mmpmon io_s, without _fs_)
	 * @param array<string, array<string, ?float>> $filesystems filesystem name => per-node filesystem counters (mmpmon fs_io_s)
	 */
	public function __construct(
		public ?string $nodeName = null,
		public ?array $nodeTotals = null,
		public array $filesystems = [],
	) {
	}

	/**
	 * Return true when neither node-wide totals nor per-filesystem counters were recorded.
	 *
	 * @return bool
	 */
	public function isEmpty(): bool {
		return $this->nodeTotals === null && $this->filesystems === [];
	}

	/**
	 * Return per-node counters recorded for a specific filesystem, or null if absent.
	 *
	 * @param string $filesystem filesystem name
	 *
	 * @return ?array<string, ?float>
	 */
	public function forFilesystem(string $filesystem): ?array {
		return $this->filesystems[$filesystem] ?? null;
	}
}
