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

use Somethingwithproof\Pfs\Tests\Scratch;

require_once dirname(__DIR__) . '/support/Scratch.php';

// Run the shipped command from outside Cacti. Only the Cacti bootstrap and
// the two responses at its transport boundary are supplied by the fixture.
function pfs_collector_cli(string $scenario, string ...$args): array {
	$s = new Scratch();

	try {
		$s->file('include/cli_check.php', '<?php $scenario = ' . var_export($scenario, true) . ';' . <<<'BOOT'
$config = ['base_path' => getcwd()];
function get_url_type() {
	return $GLOBALS['scenario'] === 'http' ? 'http' : 'https';
}
function call_remote_data_collector($id, $url, $type = 'WEBUI') {
	global $scenario;
	file_put_contents('calls', "$id $url\n", FILE_APPEND);
	$row = $GLOBALS['__pfs_db_rows']['FROM plugin_pfs_filesystem'][0];
	if ($scenario === 'hook') {
		$GLOBALS['config']['poller_id'] = $id;
		$GLOBALS['local_db_cnn_id'] = new PfsTestConnection([
			'FROM plugin_pfs_filesystem' => [$row],
			'FROM plugin_pfs_reader' => [['poller_id' => $id, 'last_completed' => time() - 500]],
		]);
		ob_start();
		try {
			pfs_remote_agent(explode('=', $url)[1]);
		} finally {
			$json = ob_get_clean();
			$GLOBALS['config']['poller_id'] = 1;
		}
		return $json;
	}
	if ($scenario === 'timeout') {
		trigger_error('Transport timed out', E_USER_WARNING);
		return false;
	}
	if ($url === '/cacti/remote_agent.php?action=pfs_inventory') {
		return $scenario === 'offline' ? false : json_encode(['plugin' => 'pfs', 'filesystems' => [$row]]);
	}
	$row['severity'] = 'warning';
	$row['nodes_failed'] = 1;
	$report = ['poller_id' => 2, 'plugin' => 'pfs', 'filesystems' => [$row],
		'checked_at' => gmdate('Y-m-d\TH:i:s\Z'), 'last_completed' => time() - 10];
	switch ($scenario) {
		case 'clock': $report['checked_at'] = gmdate('Y-m-d\TH:i:s\Z', time() + 999999); break;
		case 'object': $report['filesystems'] = (object) [$row]; break;
		case 'config': $report['filesystems'][0]['name'] = 'old'; break;
		case 'bad-date': $report['checked_at'] = '2026-11-31T00:00:00Z'; break;
		case 'future': $report['last_completed'] = time() + 900; break;
		case 'blank': return '';
		case 'invalid': return 'Unknown Agent Request';
		case 'other': $report['poller_id'] = 3; break;
		case 'mixed': $report['filesystems'][0]['poller_id'] = 3; break;
		case 'missing': $report['filesystems'] = []; break;
		case 'duplicate': $report['filesystems'][] = $row; break;
		case 'old': $report['last_completed'] = time() - 1000; break;
		case 'never': unset($report['last_completed']); break;
	}
	return json_encode($report);
}
BOOT);
		$s->file('plugins/pfs/setup.php', '<?php require_once ' . var_export(dirname(__DIR__) . '/bootstrap-unit.php', true) . ';' . <<<'SETUP'
$config['poller_id'] = $scenario === 'remote' ? 3 : 1;
$config['url_path'] = $scenario === 'hook' ? '/' : '/cacti/';
$GLOBALS['__pfs_db_rows'] = [
	'FROM poller' => $scenario === 'disabled' ? [] : [['count' => 1]],
	'FROM plugin_pfs_filesystem' => [
		['id' => 7, 'name' => 'scratch', 'poller_id' => 2, 'backend' => 'lustre', 'admin_state' => 'enabled', 'expected_interval' => 300],
		['id' => 8, 'name' => 'other', 'poller_id' => 3, 'backend' => 'gpfs', 'admin_state' => 'enabled', 'expected_interval' => 300],
	],
];
SETUP);
		$cli = $s->file('plugins/pfs/cli/pfs.php', (string) file_get_contents(dirname(__DIR__, 2) . '/cli/pfs.php'));
		$proc = proc_open([PHP_BINARY, $cli, 'collector', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		expect(is_resource($proc))->toBeTrue();
		$out = stream_get_contents($pipes[1]);
		$err = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exit = proc_close($proc);
		$calls = is_file($s->dir . '/calls') ? file($s->dir . '/calls', FILE_IGNORE_NEW_LINES) : [];

		return [$exit, $out, $err, $calls];
	} finally {
		$s->remove();
	}
}

it('retrieves only the selected collector and keeps health distinct from delivery', function () {
	[$exit, $out, $err, $calls] = pfs_collector_cli('online', '--poller=2');
	expect($exit)->toBe(0, $err)
		->and($calls)->toBe(['2 /cacti/remote_agent.php?action=pfs_inventory', '2 /cacti/remote_agent.php?action=pfs_health']);
	$report = json_decode($out, true, 16, JSON_THROW_ON_ERROR);
	expect($report['retrieval'])->toBe('received')
		->and(array_column($report['filesystems'], 'name'))->toBe(['scratch'])
		->and($report['filesystems'][0]['severity'])->toBe('warning')
		->and($report['filesystems'][0]['nodes_failed'])->toBe(1);
});

it('consumes both live hook payloads and uses reader time for freshness', function () {
	[$exit, $out, $err, $calls] = pfs_collector_cli('hook', '--poller=2');
	expect($exit)->toBe(0, $err)
		->and($calls)->toBe(['2 /remote_agent.php?action=pfs_inventory', '2 /remote_agent.php?action=pfs_health']);
	$report = json_decode($out, true, 16, JSON_THROW_ON_ERROR);
	expect($report['filesystems'][0]['reader_freshness'])->toBe('delayed')
		->and($report['filesystems'][0]['name'])->toBe('scratch');
});

it('reports stale without substituting central data', function (string $scenario) {
	[$exit, $out, $err, $calls] = pfs_collector_cli($scenario, '--poller=2');
	expect($exit)->toBe(1, $err);
	$report = json_decode($out, true, 16, JSON_THROW_ON_ERROR);
	expect($report['retrieval'])->toBe('stale')
		->and($report['filesystems'])->toBe([])
		->and($report['poller_id'])->toBe(2);
	if (in_array($scenario, ['disabled', 'remote', 'http'], true)) {
		expect($calls)->toBe([]);
	}
})->with(['object', 'clock', 'config', 'bad-date', 'future', 'timeout', 'disabled', 'remote', 'http', 'offline', 'blank', 'invalid', 'other', 'mixed', 'missing', 'duplicate', 'old', 'never']);

it('rejects invalid collector selections before contacting Cacti', function (array $args) {
	[$exit, , , $calls] = pfs_collector_cli('online', ...$args);
	expect($exit)->toBe(2)->and($calls)->toBe([]);
})->with([[[]], [['--poller=1']], [['--poller=2.5']], [['--poller=2', '--poller=3']], [['--poller=0']], [['--poller=999999999999999999999']]]);
