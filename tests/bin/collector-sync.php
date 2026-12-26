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
 * A remote data collector, included by tests/bin/lifecycle.php for the
 * collector_sync action. A second database on the same server stands in for
 * the collector's: its settings are copied as Cacti copies them and the plugin's
 * replication hook runs, then the reader runs with that database as its default, as
 * poller_pfs.php does on a collector. Sets $result. Must parse on PHP 8.0.
 */

use Somethingwithproof\Pfs\AccessMethod;
use Somethingwithproof\Pfs\FixedClock;
use Somethingwithproof\Pfs\FixtureNodeSource;
use Somethingwithproof\Pfs\NodeSources;
use Somethingwithproof\Pfs\Schema;
use Somethingwithproof\Pfs\Settings;

include_once($config['base_path'] . '/plugins/pfs/setup.php');
pfs_boot();

const COLLECTOR_DATABASE = 'cacti_collector';

global $database_hostname, $database_default, $database_port, $database_sessions;

$main = $database_default;
$key  = "$database_hostname:$database_port:$database_default";

/**
 * An empty database for one collector.
 */
function collector_database($name) {
	global $database_hostname, $database_username, $database_password, $database_port;

	db_execute("DROP DATABASE IF EXISTS $name");
	db_execute("CREATE DATABASE $name");

	$connection = db_connect_real($database_hostname, $database_username, $database_password, $name, 'mysql', $database_port);

	if (!is_object($connection)) {
		throw new RuntimeException("The test user cannot use the database $name");
	}

	return $connection;
}

$collector = collector_database(COLLECTOR_DATABASE);
$second    = collector_database(COLLECTOR_DATABASE . '_b');
$existing  = collector_database(COLLECTOR_DATABASE . '_c');

/**
 * Cacti replicates its settings, with the plugin's schema version, and then
 * calls the plugin's hook.
 */
function collector_sync($collector, $main, $poller = 2) {
	db_execute('DROP TABLE IF EXISTS settings', true, $collector);
	db_execute("CREATE TABLE settings LIKE `$main`.settings", true, $collector);
	db_execute("INSERT INTO settings SELECT * FROM `$main`.settings", true, $collector);
	pfs_replicate_out(array('remote_poller_id' => $poller, 'rcnn_id' => $collector, 'class' => 'all'));
}

/**
 * The columns of every plugin table in one database.
 */
function collector_columns($database) {
	$out = array();

	foreach (db_fetch_assoc_prepared("SELECT TABLE_NAME AS t, COLUMN_NAME AS c, CONCAT(COLUMN_TYPE, ' ', IS_NULLABLE, ' ', IFNULL(COLUMN_DEFAULT, '-')) AS y FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME LIKE 'plugin\\_pfs\\_%' ORDER BY TABLE_NAME, ORDINAL_POSITION", array($database)) as $row) {
		$out[$row['t']][$row['c']] = $row['y'];
	}

	return $out;
}

/**
 * What the reader finds missing in the collector's database.
 */
function collector_missing($collector, $key) {
	global $database_sessions;

	$main                    = $database_sessions[$key];
	$database_sessions[$key] = $collector;

	try {
		return (new Schema(false))->firstMissing();
	} finally {
		$database_sessions[$key] = $main;
	}
}

/**
 * Run the reader of poller 2 on the collector's database.
 */
function collector_read($collector, $key, $clock, $sources) {
	global $database_sessions;

	$main                    = $database_sessions[$key];
	$database_sessions[$key] = $collector;

	try {
		$current = (new Schema(false))->isCurrent();
		$run     = pfs_reader_with(2, $sources, $clock)->run(2, 240, 4, Settings::DEFAULT_TIMEOUT);

		return array(
			'current' => $current,
			'read'    => $run->nodesRead,
			'targets' => db_fetch_assoc('SELECT name, condition_state, condition_flags, last_seen, first_seen FROM plugin_pfs_target ORDER BY name'),
			'values'  => (int) db_fetch_cell('SELECT COUNT(*) FROM plugin_pfs_observation WHERE value_kib IS NOT NULL'),
		);
	} finally {
		$database_sessions[$key] = $main;
	}
}

db_execute("INSERT INTO plugin_pfs_filesystem (name, backend, poller_id, expected_interval, admin_state) VALUES ('scratch', 'lustre', 2, 300, 'enabled')");
$fs = (int) db_fetch_insert_id();
db_execute_prepared("INSERT INTO plugin_pfs_node (filesystem_id, name, role, poller_id, endpoint, port, ssh_user, access_method, admin_state) VALUES (?, 'oss01', 'oss', 2, '10.20.0.1', 22, 'pfsread', 'ssh', 'enabled')", array($fs));
$node = (int) db_fetch_insert_id();

$clock   = new FixedClock(1800000000);
$source  = new FixtureNodeSource(array());
$sources = new NodeSources();
$sources->register(AccessMethod::Ssh, $source);
$source->answer($node, (string) file_get_contents($config['base_path'] . '/plugins/pfs/tests/fixtures/lustre/oss-2.15.txt'));

$result = array();

try {
	// 1. An existing collector, so that Cacti 1.2.31 remembers its tables as
	// present, and then a new one in the same run.
	foreach (array_keys(array_diff_key(collector_columns($main), array('plugin_pfs_created_devices' => true))) as $table) {
		db_execute("CREATE TABLE $table LIKE `$main`.$table", true, $existing);
	}

	collector_sync($existing, $main, 4);
	$result['missing'][]    = collector_missing($collector, $key);
	collector_sync($collector, $main);
	$result['missing'][]    = collector_missing($collector, $key);
	$result['tables']       = array_keys(collector_columns(COLLECTOR_DATABASE));
	$result['first']        = collector_read($collector, $key, $clock, $sources);

	// 2. In the same run, another new collector without a filesystem.
	collector_sync($second, $main, 3);
	$result['collations']    = array_column(db_fetch_assoc_prepared("SELECT DISTINCT COLLATION_NAME AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME LIKE 'plugin\\_pfs\\_%' AND COLLATION_NAME IS NOT NULL", array(COLLECTOR_DATABASE . '_b')), 'n');
	$result['second_tables'] = array_keys(collector_columns(COLLECTOR_DATABASE . '_b'));

	// 3. A collector from before migrations 4 and 5, with readings.
	db_execute('ALTER TABLE plugin_pfs_observation DROP COLUMN value_kib', true, $collector);
	db_execute('ALTER TABLE plugin_pfs_summary DROP COLUMN value_kib', true, $collector);
	db_execute('ALTER TABLE plugin_pfs_target DROP COLUMN condition_flags', true, $collector);
	$result['missing'][] = collector_missing($collector, $key);
	$readings           = db_fetch_assoc('SELECT * FROM plugin_pfs_observation', true, $collector);
	collector_sync($collector, $main);
	$kept = db_fetch_assoc('SELECT * FROM plugin_pfs_observation', true, $collector);

	foreach ($kept as $i => $row) {
		unset($kept[$i]['value_kib']);
	}

	$result['readings'] = count($readings);
	$result['kept']     = $kept == $readings;
	$result['upgraded'] = collector_columns(COLLECTOR_DATABASE) == array_diff_key(collector_columns($main), array('plugin_pfs_created_devices' => true));

	$clock->advance(300);
	$result['later']        = collector_read($collector, $key, $clock, $sources);
	$result['main_targets'] = (int) db_fetch_cell('SELECT COUNT(*) FROM plugin_pfs_target');
} finally {
	db_execute('DROP DATABASE IF EXISTS ' . COLLECTOR_DATABASE);
	db_execute('DROP DATABASE IF EXISTS ' . COLLECTOR_DATABASE . '_b');
	db_execute('DROP DATABASE IF EXISTS ' . COLLECTOR_DATABASE . '_c');
}
