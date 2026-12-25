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
 * One transaction that knows whether it is still the one it began. InnoDB
 * ends a transaction on a deadlock, and Cacti may then repeat the failed
 * statement, which stores it on its own or, on MariaDB 10.6, opens a second
 * transaction with only the later statements. A savepoint set at the start
 * exists only in the first one.
 */
final class TransactionStateRepository {
	/** Savepoint name, which lives as long as the transaction. */
	private const SAVEPOINT = 'plugin_pfs_tx';

	/**
	 * Begin.
	 *
	 * @param \PDO|false $connection false for Cacti's default connection
	 *
	 * @return bool
	 */
	public static function begin(\PDO|false $connection): bool {
		if (!db_begin_transaction($connection)) {
			return false;
		}

		if (db_execute_prepared('SAVEPOINT ' . self::SAVEPOINT, [], false, $connection) !== false) {
			return true;
		}

		self::rollback($connection);

		return false;
	}

	/**
	 * Whether the transaction from begin() is still open. Read the insert id
	 * and the affected rows of the last statement before asking.
	 *
	 * @phpstan-impure
	 *
	 * @param \PDO|false $connection false for Cacti's default connection
	 *
	 * @return bool
	 */
	public static function held(\PDO|false $connection): bool {
		return db_execute_prepared('RELEASE SAVEPOINT ' . self::SAVEPOINT, [], false, $connection) !== false
			&& db_execute_prepared('SAVEPOINT ' . self::SAVEPOINT, [], false, $connection) !== false;
	}

	/**
	 * Run one statement of the transaction. Cacti's own logging also turns on
	 * its retry after a deadlock, so it is off and the error is logged here.
	 *
	 * @param string                      $sql
	 * @param array<int, mixed>           $params
	 * @param \PDO|false                  $connection false for Cacti's default connection
	 *
	 * @return bool
	 */
	public static function write(string $sql, array $params, \PDO|false $connection): bool {
		if (db_execute_prepared($sql, $params, false, $connection) !== false) {
			return true;
		}

		Log::warning(sprintf('A write failed and its transaction is rolled back: %s, in %s ...', db_error(), substr((string) preg_replace('/\s+/', ' ', $sql), 0, 60)));

		return false;
	}

	/**
	 * Commit the transaction from begin(), or return false. Cacti 1.2.31
	 * looks at the default connection even when given another one, so another
	 * one is committed directly.
	 *
	 * @param \PDO|false $connection false for Cacti's default connection
	 *
	 * @return bool
	 */
	public static function commit(\PDO|false $connection): bool {
		if (!self::held($connection)) {
			return false;
		}

		try {
			// Later releases follow a replaced connection, which PDO cannot.
			return ($connection === false || function_exists('db_current_connection') ? db_commit_transaction($connection) : $connection->commit()) === true;
		} catch (\PDOException) {
			return false;
		}
	}

	/**
	 * End whatever transaction is open. Sent even when none seems to be:
	 * after a deadlock MariaDB 10.6 reports none, yet holds the next writes
	 * in one and drops them when the connection closes. It does nothing when
	 * none is open, where PDO's own rollback would throw. It fails on a lost
	 * connection, which is then replaced.
	 *
	 * @param \PDO|false $connection false for Cacti's default connection
	 *
	 * @return bool
	 */
	public static function rollback(\PDO|false $connection): bool {
		if (db_execute_prepared('ROLLBACK', [], false, $connection) !== false) {
			return true;
		}

		try {
			if (db_rollback_transaction($connection)) {
				return true;
			}
		} catch (\PDOException) {
			// PDO has lost the connection or knows of no transaction.
		}

		// The server rolled back when the connection was lost. Cacti 1.2.31
		// would lose the next statement as well before it connects again.
		return $connection === false && db_check_reconnect();
	}
}
