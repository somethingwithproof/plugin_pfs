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

/*
 * A full filesystem through the real reader and database: a node that no
 * longer serves it gives up its places, one that does never loses them.
 *
 *   PFS_TEST_DATABASE=disposable php plugins/pfs/tests/bin/limit-flow.php
 *
 * Prints PASS or FAIL lines, exits 1 on a failure, and removes what it made.
 * Must parse on PHP 8.0.
 */

chdir(dirname(__DIR__, 4));

require('./include/cli_check.php');
require_once($config['base_path'] . '/plugins/pfs/setup.php');

if (getenv('PFS_TEST_DATABASE') !== 'disposable') {
	fwrite(STDERR, "Set PFS_TEST_DATABASE=disposable\n");
	exit(2);
}

if (!pfs_boot()) {
	fwrite(STDERR, "PHP 8.2 or later is required\n");
	exit(2);
}

use Somethingwithproof\Pfs\AccessMethod;
use Somethingwithproof\Pfs\FixedClock;
use Somethingwithproof\Pfs\FixtureNodeSource;
use Somethingwithproof\Pfs\GpfsBackend;
use Somethingwithproof\Pfs\InventoryReconciler;
use Somethingwithproof\Pfs\NodeSource;
use Somethingwithproof\Pfs\NodeSources;

$failures = 0;
$now      = time();

function limit_expect($ok, $message) {
	global $failures;

	print ($ok ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
	$failures += $ok ? 0 : 1;
}

function limit_filesystem($name) {
	db_execute_prepared("INSERT INTO plugin_pfs_filesystem (name, backend, poller_id, expected_interval, admin_state) VALUES (?, 'gpfs', 1, 300, 'enabled')", array($name));

	return (int) db_fetch_insert_id();
}

function limit_node($fsId, $name) {
	db_execute_prepared("INSERT INTO plugin_pfs_node (filesystem_id, name, role, poller_id, endpoint, port, ssh_user, access_method, admin_state) VALUES (?, ?, 'oss', 1, '10.20.0.9', 22, 'pfsread', 'ssh', 'enabled')", array($fsId, $name));

	return (int) db_fetch_insert_id();
}

/** Answers as its inner source does, then no node serves any filesystem. */
final class LimitVanishing implements NodeSource {
	private $inner;

	public function __construct($inner) {
		$this->inner = $inner;
	}

	public function readAll(array $nodes, int $concurrency, float $deadline): array {
		$reads = $this->inner->readAll($nodes, $concurrency, $deadline);
		db_execute("UPDATE plugin_pfs_node SET admin_state = 'disabled'");

		return $reads;
	}
}

/** Read now: node id => [first index, count]; every other node fails. */
function limit_read(array $answers, $vanish = false) {
	global $now;

	$source  = new FixtureNodeSource(array());
	$sources = new NodeSources();

	foreach ($answers as $node => $range) {
		$out = array(GpfsBackend::PROTOCOL, '== mmdf');

		for ($i = $range[0]; $i < $range[0] + $range[1]; $i++) {
			$out[] = "pool fs=limit type=ost index=$i kbytes_total=1000 kbytes_free=500";
		}

		$out[] = GpfsBackend::END;
		$source->answer($node, implode("\n", $out) . "\n");
	}

	$sources->register(AccessMethod::Ssh, $vanish ? new LimitVanishing($source) : $source);
	$now += 600;
	pfs_reader_with(1, $sources, new FixedClock($now))->run(1, 240, 4, 30);
}

function limit_count($fsId, $node = null) {
	return $node === null
		? (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_pfs_target WHERE filesystem_id = ?', array($fsId))
		: (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_pfs_target WHERE filesystem_id = ? AND source_node_id = ?', array($fsId, $node));
}

$others = array_column(db_fetch_assoc("SELECT id FROM plugin_pfs_filesystem WHERE admin_state = 'enabled'"), 'id');
db_execute("UPDATE plugin_pfs_filesystem SET admin_state = 'disabled'");

$fs    = limit_filesystem('limit');
$other = limit_filesystem('limit2');
$first = limit_node($fs, 'limit-1');
$second = limit_node($fs, 'limit-2');
$good  = limit_node($fs, 'limit-3');
$half  = InventoryReconciler::MAX_NODE_TARGETS;
$max   = InventoryReconciler::MAX_TARGETS;

limit_read(array($first => array(0, $half), $second => array($half, $half)));
limit_expect(limit_count($fs) === $max, 'two nodes fill the filesystem: ' . limit_count($fs));

db_execute_prepared("UPDATE plugin_pfs_target SET review = 'accepted' WHERE filesystem_id = ? AND target_index < 3", array($fs));

// The first two nodes fail from here on, as unreachable nodes do.
limit_read(array($good => array(20000, 10)));
$error = (string) db_fetch_cell_prepared('SELECT error FROM plugin_pfs_node_health WHERE node_id = ?', array($good));
limit_expect(limit_count($fs, $good) === 0 && limit_count($fs, $first) === $half && $error === 'target_limit', 'nodes that serve the filesystem but fail to answer lose no target');

// Cacti's full sync empties a remote collector's node table for a moment.
$enabled = array_column(db_fetch_assoc("SELECT id FROM plugin_pfs_node WHERE admin_state = 'enabled'"), 'id');
limit_read(array($good => array(20000, 10)), true);
$left = (int) db_fetch_cell("SELECT COUNT(*) FROM plugin_pfs_node WHERE admin_state = 'enabled'");

foreach ($enabled as $id) {
	db_execute_prepared("UPDATE plugin_pfs_node SET admin_state = 'enabled' WHERE id = ?", array($id));
}

limit_expect($left === 0 && limit_count($fs, $good) === 0 && limit_count($fs) === $max, 'a node list that lacks a node just read frees nothing');

$cases = array(
	'moved to another filesystem' => array('UPDATE plugin_pfs_node SET filesystem_id = ? WHERE id = ?', array($other, $first), 'UPDATE plugin_pfs_node SET filesystem_id = ? WHERE id = ?', array($fs, $first)),
	'moved to another poller'     => array('UPDATE plugin_pfs_node SET poller_id = 2 WHERE id = ?', array($first), 'UPDATE plugin_pfs_node SET poller_id = 1 WHERE id = ?', array($first)),
	'disabled'                    => array("UPDATE plugin_pfs_node SET admin_state = 'disabled' WHERE id = ?", array($first), "UPDATE plugin_pfs_node SET admin_state = 'enabled' WHERE id = ?", array($first)),
	'deleted'                     => array('DELETE FROM plugin_pfs_node WHERE id = ?', array($first), '', array()),
);
$offered = 0;

foreach ($cases as $what => $case) {
	$offered += 10;

	db_execute_prepared($case[0], $case[1]);
	limit_read(array($good => array(20000, $offered)));
	limit_expect(limit_count($fs, $good) === $offered && limit_count($fs) === $max && limit_count($fs, $second) === $half, "a node that was $what makes room: " . limit_count($fs, $good) . ' new targets, ' . limit_count($fs) . ' in all');

	if ($case[2] !== '') {
		db_execute_prepared($case[2], $case[3]);
	}
}

limit_expect((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_pfs_target WHERE filesystem_id = ? AND source_node_id = ? AND review = 'accepted'", array($fs, $first)) === 3, 'accepted targets of the deleted node are kept');

// The plan was made while a node was disabled; it serves again at the write.
$targets = (new \Somethingwithproof\Pfs\TargetRepository(false))->forFilesystem($fs);
$victim  = array_values(array_filter($targets, static function ($t) use ($second) {
	return $t->sourceNodeId === $second;
}))[0];
$runs    = new \Somethingwithproof\Pfs\ReaderRepository(false, new FixedClock($now));
$runs->acquire(1, 'limit-flow', 60);
$stored  = (new \Somethingwithproof\Pfs\CacheRepository(false))->apply(1, 'limit-flow', $now, (new \Somethingwithproof\Pfs\FilesystemRepository(false, new FixedClock($now)))->find($fs), array(), array(), null, array($victim));
$runs->release(1, 'limit-flow');
limit_expect(!$stored && limit_count($fs) === $max, 'a plan that would remove a target of a serving node is not written');
limit_expect((int) db_fetch_cell('SELECT COUNT(*) FROM plugin_pfs_observation o LEFT JOIN plugin_pfs_target t ON t.id = o.target_id WHERE t.id IS NULL') === 0, 'no observation is left without its target');

$repo = new \Somethingwithproof\Pfs\FilesystemRepository(false, new FixedClock($now));
$repo->delete($fs);
$repo->delete($other);

foreach ($others as $id) {
	db_execute_prepared("UPDATE plugin_pfs_filesystem SET admin_state = 'enabled' WHERE id = ?", array($id));
}

exit($failures > 0 ? 1 : 0);
