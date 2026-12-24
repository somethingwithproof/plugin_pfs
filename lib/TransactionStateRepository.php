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
 * Whether a connection is inside a transaction. InnoDB ends one on a
 * deadlock, and Cacti may then repeat the failed statement outside it, so
 * the repositories ask between statements.
 */
final class TransactionStateRepository {
	/**
	 * MariaDB answers from @@in_transaction, which MySQL does not have. There
	 * a savepoint tells: outside a transaction it is gone as soon as it is
	 * set, so releasing it succeeds only inside one.
	 *
	 * @phpstan-impure
	 *
	 * @param \PDO|false $connection false for Cacti's default connection
	 *
	 * @return bool
	 */
	public static function active(\PDO|false $connection): bool {
		// Not logged: MySQL refuses the first statement every time, and the
		// last one fails whenever no transaction is open.
		$state = db_fetch_cell_prepared('SELECT @@in_transaction', [], '', false, $connection);

		if (is_numeric($state)) {
			return (int) $state === 1;
		}

		return db_execute_prepared('SAVEPOINT plugin_pfs_state', [], false, $connection)
			&& db_execute_prepared('RELEASE SAVEPOINT plugin_pfs_state', [], false, $connection);
	}

	/**
	 * End whatever transaction is open. Sent even when none seems to be:
	 * after a deadlock MariaDB 10.6 reports none, yet holds the next writes
	 * in one and drops them when the connection closes. It does nothing when
	 * none is open, where PDO's own rollback would throw.
	 *
	 * @param \PDO|false $connection false for Cacti's default connection
	 *
	 * @return bool
	 */
	public static function rollback(\PDO|false $connection): bool {
		return db_execute_prepared('ROLLBACK', [], false, $connection) !== false;
	}
}
