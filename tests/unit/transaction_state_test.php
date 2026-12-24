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

use Somethingwithproof\Pfs\TransactionStateRepository;

afterEach(function () {
	$GLOBALS['__pfs_in_tx']   = [];
	$GLOBALS['__pfs_db_fail'] = [];
});

it('believes MariaDB and sends nothing else', function () {
	$GLOBALS['__pfs_in_tx']   = [1, 0];
	$GLOBALS['__pfs_db_exec'] = [];

	expect(TransactionStateRepository::active(false))->toBeTrue()
		->and(TransactionStateRepository::active(false))->toBeFalse()
		->and($GLOBALS['__pfs_db_exec'])->toBe([]);
});

it('uses a savepoint on MySQL, which has no @@in_transaction', function (mixed $refused) {
	$GLOBALS['__pfs_in_tx']   = [$refused, $refused];
	$GLOBALS['__pfs_db_exec'] = [];

	expect(TransactionStateRepository::active(false))->toBeTrue()
		->and(array_column($GLOBALS['__pfs_db_exec'], 'sql'))
		->toBe(['SAVEPOINT plugin_pfs_state', 'RELEASE SAVEPOINT plugin_pfs_state']);

	// Outside a transaction the savepoint is already gone.
	$GLOBALS['__pfs_db_fail'] = ['RELEASE SAVEPOINT'];
	expect(TransactionStateRepository::active(false))->toBeFalse();
})->with(['null' => [null], 'false' => [false], 'empty' => ['']]);

it('rolls back without asking whether a transaction is open', function () {
	// After a deadlock MariaDB 10.6 says none is, and holds the next writes.
	$GLOBALS['__pfs_in_tx']   = [0];
	$GLOBALS['__pfs_db_exec'] = [];

	expect(TransactionStateRepository::rollback(false))->toBeTrue()
		->and(array_column($GLOBALS['__pfs_db_exec'], 'sql'))->toBe(['ROLLBACK'])
		->and($GLOBALS['__pfs_in_tx'])->toBe([0]);
});
