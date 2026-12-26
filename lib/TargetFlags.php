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
 * The status flags a node reported for one target, each set, clear, or null
 * when the source did not expose it (REQ-CAP-005). A target can have several
 * at once; Condition keeps only the worst.
 */
final readonly class TargetFlags {
	/**
	 * Initialize TargetFlags.
	 *
	 * @param ?bool $degraded
	 * @param ?bool $noCreate no new objects are created on the target
	 * @param ?bool $readOnly
	 */
	public function __construct(
		public ?bool $degraded = null,
		public ?bool $noCreate = null,
		public ?bool $readOnly = null,
	) {
	}

	/**
	 * From the Lustre OST parameters read. Either of no_create and
	 * no_precreate stops new objects. Released Lustre 2.15 has only no_precreate,
	 * so there its 0 is enough; on a later or unknown release both must be read
	 * as 0 for the flag to be clear.
	 *
	 * @param array<string, int> $flags
	 * @param ?string            $version Lustre release of the node
	 *
	 * @return self
	 */
	public static function fromLustre(array $flags, ?string $version): self {
		$create    = $flags['no_create'] ?? null;
		$precreate = $flags['no_precreate'] ?? null;
		$single    = $version !== null && version_compare($version, '2.15.50', '<');

		return new self(
			degraded: isset($flags['degraded']) ? $flags['degraded'] === 1 : null,
			noCreate: match (true) {
				$create === 1 || $precreate === 1                        => true,
				$precreate === 0 && ($create === 0 || $single)           => false,
				default                                                  => null,
			},
			readOnly: isset($flags['readonly']) ? $flags['readonly'] === 1 : null,
		);
	}

	/**
	 * Also set the flag for a state the source reported. For a source that
	 * reports states, not flags: a state it did not report stays unknown.
	 *
	 * @param Condition $condition
	 *
	 * @return self
	 */
	public function with(Condition $condition): self {
		return new self(
			degraded: $condition === Condition::Degraded ? true : $this->degraded,
			noCreate: $condition === Condition::NoCreate ? true : $this->noCreate,
			readOnly: $condition === Condition::ReadOnly ? true : $this->readOnly,
		);
	}

	/**
	 * Read the stored form. Null when nothing was stored, as in a row written
	 * before the column existed.
	 *
	 * @param string $stored
	 *
	 * @return ?self
	 */
	public static function parse(string $stored): ?self {
		$flags = [];

		foreach (explode(',', $stored) as $item) {
			if (preg_match('/^(degraded|no_create|readonly)=([01])$/', $item, $m) === 1) {
				$flags[$m[1]] = $m[2] === '1';
			}
		}

		return $flags === [] ? null : new self($flags['degraded'] ?? null, $flags['no_create'] ?? null, $flags['readonly'] ?? null);
	}

	/**
	 * The stored form: known flags only, so an empty string means none is known.
	 *
	 * @return string
	 */
	public function stored(): string {
		$items = [];

		foreach ($this->all() as $name => $value) {
			if ($value !== null) {
				$items[] = $name . '=' . ($value ? '1' : '0');
			}
		}

		return implode(',', $items);
	}

	/**
	 * Every flag by its published name.
	 *
	 * @return array{degraded: ?bool, no_create: ?bool, readonly: ?bool}
	 */
	public function all(): array {
		return ['degraded' => $this->degraded, 'no_create' => $this->noCreate, 'readonly' => $this->readOnly];
	}
}
