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

/** Fetch a matching pair of read-only reports for one remote poller. */
final class CollectorReport {
	/** Use the main server clock for freshness checks. */
	public function __construct(private readonly Clock $clock) {
	}

	/** @return array<string, mixed> */
	public function fetch(int $pollerId, int $localId, string $urlPath): array {
		$stale = ['plugin' => 'pfs', 'poller_id' => $pollerId, 'retrieval' => 'stale', 'filesystems' => []];
		if ($localId !== 1 || $pollerId <= 1 || $pollerId > 65535 || get_url_type() !== 'https') {
			return $stale;
		}

		if (!(new PollerRepository(false))->enabled($pollerId)) {
			return $stale;
		}

		$base = trim($urlPath, '/');
		$path = ($base === '' ? '/' : '/' . $base . '/') . 'remote_agent.php?action=';

		try {
			$expected = (new FilesystemRepository(false, $this->clock))->all(true);
			$inventory = $this->read($pollerId, $path . 'pfs_inventory');
			$health    = $this->read($pollerId, $path . 'pfs_health');
			$completed = $health['last_completed'];
			$checked   = $health['checked_at'];

			if ($health['poller_id'] !== $pollerId || !is_int($completed) || !is_string($checked)) {
				return $stale;
			}

			$time = strtotime($checked);
			if ($time === false || gmdate('Y-m-d\TH:i:s\Z', $time) !== $checked || $completed > $time) {
				return $stale;
			}

			$rows = $this->combine($pollerId, $expected, $inventory['filesystems'], $health['filesystems'], $completed, $time);
		} catch (\JsonException | \RuntimeException | \ValueError) {
			return $stale;
		}

		return [
			'plugin'         => 'pfs',
			'poller_id'      => $pollerId,
			'retrieval'      => 'received',
			'checked_at'     => $checked,
			'last_completed' => $completed,
			'filesystems'    => $rows,
		];
	}

	/**
	 * @return array{poller_id: mixed, checked_at: mixed, last_completed: mixed, filesystems: array<int, array<array-key, mixed>>}
	 */
	private function read(int $pollerId, string $path): array {
		// Core reads the response as a stream. A timeout must not prefix the JSON with a PHP warning.
		set_error_handler(static function (): never {
			throw new \RuntimeException('Collector request failed');
		}, E_WARNING | E_USER_WARNING);
		try {
			$raw = call_remote_data_collector($pollerId, $path, 'PFS');
		} finally {
			restore_error_handler();
		}

		if (!is_string($raw) || $raw === '') {
			throw new \RuntimeException('Collector unavailable');
		}

		$data = json_decode($raw, false, 32, JSON_THROW_ON_ERROR);
		if (!$data instanceof \stdClass || ($data->plugin ?? null) !== 'pfs' || ($data->poller_id ?? $pollerId) !== $pollerId) {
			throw new \RuntimeException('Unexpected collector response');
		}

		$rows = $data->filesystems ?? null;
		if (!is_array($rows) || !array_is_list($rows)) {
			throw new \RuntimeException('Missing filesystem list');
		}

		return [
			'poller_id'      => $data->poller_id ?? null,
			'checked_at'     => $data->checked_at ?? null,
			'last_completed' => $data->last_completed ?? null,
			'filesystems'    => $this->index($rows, $pollerId),
		];
	}

	/**
	 * @param list<mixed> $rows
	 * @return array<int, array<array-key, mixed>>
	 */
	private function index(array $rows, int $pollerId): array {
		$indexed = [];

		foreach ($rows as $row) {
			if (!$row instanceof \stdClass || ($row->poller_id ?? null) !== $pollerId || !is_int($row->id ?? null) || isset($indexed[$row->id])) {
				throw new \RuntimeException('Unexpected filesystem identity');
			}
			$indexed[$row->id] = get_object_vars($row);
		}

		return $indexed;
	}

	/**
	 * @param list<Filesystem> $expected
	 * @param array<int, array<array-key, mixed>> $inventory
	 * @param array<int, array<array-key, mixed>> $health
	 * @return list<array<string, mixed>>
	 */
	private function combine(int $pollerId, array $expected, array $inventory, array $health, int $completed, int $checked): array {
		$rows      = [];
		$freshness = new FreshnessEvaluator($this->clock);

		foreach ($expected as $fs) {
			if ($fs->pollerId !== $pollerId) {
				continue;
			}

			$item  = $inventory[$fs->id] ?? [];
			$state = $health[$fs->id] ?? [];
			$age   = $freshness->evaluate($completed, $fs->interval);
			if ($fs->enabled() && (!$age->usable() || !$freshness->evaluate($checked, $fs->interval)->usable())) {
				throw new \RuntimeException('Stale reader');
			}

			$this->validate($fs, $item, $state);
			$rows[] = [
				'id'                => $fs->id,
				'name'              => $fs->name,
				'backend'           => $fs->backend,
				'admin_state'       => $fs->adminState->value,
				'expected_interval' => $fs->interval,
				'reader_freshness'  => $age->value,
				'severity'          => $state['severity'],
				'nodes_failed'      => $state['nodes_failed'],
			];
		}

		if (count($rows) !== count($inventory) || count($rows) !== count($health)) {
			throw new \RuntimeException('Unexpected filesystems');
		}
		return $rows;
	}

	/**
	 * @param array<array-key, mixed> $item
	 * @param array<array-key, mixed> $state
	 */
	private function validate(Filesystem $fs, array $item, array $state): void {
		foreach ([$item, $state] as $row) {
			if (($row['name'] ?? null) !== $fs->name || ($row['backend'] ?? null) !== $fs->backend
				|| ($row['admin_state'] ?? null) !== $fs->adminState->value) {
				throw new \RuntimeException('Collector configuration mismatch');
			}
		}

		if (($item['expected_interval'] ?? null) !== $fs->interval
			|| !in_array($state['severity'] ?? null, ['ok', 'warning', 'critical', 'unknown'], true)
			|| !is_int($state['nodes_failed'] ?? null) || $state['nodes_failed'] < 0) {
			throw new \RuntimeException('Incomplete filesystem health');
		}
	}
}
