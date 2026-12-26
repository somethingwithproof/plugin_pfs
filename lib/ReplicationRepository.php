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
 * Queries plugin configuration tables scoped to a remote poller so
 * replicate_out can push only that poller's filesystems, nodes, and allowed
 * networks (REQ-REMOTE-002).
 */
final class ReplicationRepository {
	/** Tables whose rows the main server sends to a collector. */
	public const TABLES = ['plugin_pfs_filesystem', 'plugin_pfs_node', 'plugin_pfs_network'];

	/**
	 * Initialize ReplicationRepository.
	 *
	 * @param \PDO|false $connection
	 */
	public function __construct(private readonly \PDO|false $connection) {
	}

	/**
	 * Rows for every replicated plugin table belonging to $pollerId.
	 *
	 * @return array<string, list<array<array-key, mixed>>>
	 */
	public function tablesForPoller(int $pollerId): array {
		if ($pollerId < 1) {
			return [];
		}

		$filesystemsRaw = db_fetch_assoc_prepared(
			'SELECT * FROM plugin_pfs_filesystem WHERE poller_id = ? ORDER BY id',
			[$pollerId],
			true,
			$this->connection,
		);

		if (!is_array($filesystemsRaw)) {
			Log::warning(sprintf('Replication for poller %d aborted: could not read plugin_pfs_filesystem', $pollerId));

			return [];
		}

		$nodesRaw = db_fetch_assoc_prepared(
			'SELECT * FROM plugin_pfs_node WHERE poller_id = ? ORDER BY id',
			[$pollerId],
			true,
			$this->connection,
		);

		if (!is_array($nodesRaw)) {
			Log::warning(sprintf('Replication for poller %d aborted: could not read plugin_pfs_node', $pollerId));

			return [];
		}

		$networksRaw = db_fetch_assoc_prepared(
			'SELECT * FROM plugin_pfs_network WHERE poller_id = ? ORDER BY id',
			[$pollerId],
			true,
			$this->connection,
		);

		if (!is_array($networksRaw)) {
			Log::warning(sprintf('Replication for poller %d aborted: could not read plugin_pfs_network', $pollerId));

			return [];
		}

		return [
			'plugin_pfs_filesystem' => Row::rows($filesystemsRaw),
			'plugin_pfs_node'       => Row::rows($nodesRaw),
			'plugin_pfs_network'    => Row::rows($networksRaw),
		];
	}
}
