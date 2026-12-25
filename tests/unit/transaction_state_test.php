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

beforeEach(function () {
	$GLOBALS['__pfs_db_exec'] = [];
	$GLOBALS['__pfs_db_fail'] = [];
});

afterEach(function () {
	$GLOBALS['__pfs_in_tx'] = [];
	$GLOBALS['__pfs_db_fail'] = [];
});

function pfs_state_sql(): array {
	return array_column($GLOBALS['__pfs_db_exec'], 'sql');
}

it('commits only the transaction it began', function () {
	expect(TransactionStateRepository::begin(false))->toBeTrue()
		->and(TransactionStateRepository::held(false))->toBeTrue()
		->and(TransactionStateRepository::commit(false))->toBeTrue()
		->and(pfs_state_sql())->toBe(['BEGIN', 'COMMIT']);

	// After a deadlock the savepoint is gone, even when a repeated statement
	// has opened another transaction.
	TransactionStateRepository::begin(false);
	$GLOBALS['__pfs_in_tx'] = [0];
	expect(TransactionStateRepository::commit(false))->toBeFalse()
		->and(array_count_values(pfs_state_sql())['COMMIT'])->toBe(1);
});

it('runs a write without the retry that Cacti ties to its logging', function () {
	expect(TransactionStateRepository::write('DELETE FROM t WHERE id = ?', [1], false))->toBeTrue()
		->and($GLOBALS['__pfs_db_log'])->toBeFalse();

	$GLOBALS['__pfs_db_fail'] = ['DELETE FROM t'];
	expect(TransactionStateRepository::write('DELETE FROM t WHERE id = ?', [1], false))->toBeFalse()
		->and(pfs_state_sql())->toHaveCount(2);
});

it('rolls back in SQL, and through Cacti only when that fails', function () {
	// Two entries in the second case: the refused statement and Cacti's call.
	expect(TransactionStateRepository::rollback(false))->toBeTrue()
		->and(pfs_state_sql())->toBe(['ROLLBACK']);

	$GLOBALS['__pfs_db_fail'] = ['ROLLBACK'];
	expect(TransactionStateRepository::rollback(false))->toBeTrue()
		->and(pfs_state_sql())->toBe(['ROLLBACK', 'ROLLBACK', 'ROLLBACK']);
});
