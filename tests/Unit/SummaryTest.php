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
 * The values Cacti polls in milestone 3: used percentages, number output,
 * the per-filesystem summary the reader computes, and the summary input's
 * answer.
 */

use Somethingwithproof\Pfs\AdminState;
use Somethingwithproof\Pfs\CacheRepository;
use Somethingwithproof\Pfs\Condition;
use Somethingwithproof\Pfs\Continuity;
use Somethingwithproof\Pfs\Filesystem;
use Somethingwithproof\Pfs\FixedClock;
use Somethingwithproof\Pfs\Number;
use Somethingwithproof\Pfs\Observation;
use Somethingwithproof\Pfs\Presence;
use Somethingwithproof\Pfs\Review;
use Somethingwithproof\Pfs\Summary;
use Somethingwithproof\Pfs\SummaryCalculator;
use Somethingwithproof\Pfs\SummaryRepository;
use Somethingwithproof\Pfs\SummaryScript;
use Somethingwithproof\Pfs\SummaryTarget;
use Somethingwithproof\Pfs\TargetId;
use Somethingwithproof\Pfs\UsedPercent;

const SUM_T = 1800000000;

/**
 * @param array<string, float|null> $values metric => value, observed at $at
 */
function sum_target(string $name, array $values, int $at = SUM_T, Presence $presence = Presence::Present, Condition $condition = Condition::InService, array $reset = [], Review $review = Review::Accepted): SummaryTarget {
	$observations = [];

	foreach ($values as $metric => $value) {
		$observations[$metric] = new Observation(1, $metric, $value, $at, $at, 1, 300, in_array($metric, $reset, true) ? Continuity::Reset : Continuity::Continuous);
	}

	return new SummaryTarget(TargetId::parse($name), $review, $presence, $condition, $observations);
}

/**
 * The target with $metric recorded as a counter line Lustre left out of a
 * stats section in the same read as its other values.
 */
function sum_absent(SummaryTarget $target, string $metric): SummaryTarget {
	$at     = max(array_map(static fn (Observation $o): int => $o->observedAt, $target->values));
	$values = $target->values;

	$values[$metric] = new Observation(1, $metric, null, $at, $at, 1, 300, Continuity::Absent);

	return new SummaryTarget($target->id, $target->review, $target->presence, $target->condition, $values);
}

function sum_ost(string $name, float $used, float $read = 1000.0, float $write = 500.0, array $extra = []): array {
	return ['kbytes_total' => 1000.0, 'kbytes_free' => 1000.0 - $used, 'kbytes_avail' => 1000.0 - $used, 'files_total' => 100.0, 'files_free' => 90.0, 'read_bytes' => $read, 'write_bytes' => $write] + $extra;
}

function sum_round_trip(Summary $s, bool $reverse = false): Summary {
	$fs = new Filesystem(1, 'scratch', 'lustre', 1, 300, AdminState::Enabled);

	try {
		$GLOBALS['__pfs_db_rows'] = ['FROM plugin_pfs_reader' => [[1]]];
		$GLOBALS['__pfs_db_exec'] = [];
		expect((new CacheRepository(false))->apply(1, 'holder', $s->computedAt, $fs, [], [], $s))->toBeTrue();

		$rows = [];

		foreach ($GLOBALS['__pfs_db_exec'] as $statement) {
			if (str_contains($statement['sql'], 'INSERT INTO plugin_pfs_summary')) {
				$rows[] = array_combine(['filesystem_id', 'metric', 'value', 'value_kib', 'members', 'observed_at', 'computed_at'], $statement['params']);
			}
		}

		$GLOBALS['__pfs_db_rows'] = ['FROM plugin_pfs_summary' => $reverse ? array_reverse($rows) : $rows];

		return (new SummaryRepository(false))->find(1) ?? throw new RuntimeException('Summary was not stored');
	} finally {
		$GLOBALS['__pfs_db_rows'] = [];
		$GLOBALS['__pfs_db_exec'] = [];
	}
}

describe('used percentage', function () {
	it('follows lfs df: used over used plus available, rounded up', function () {
		// 1000 total, 400 free, 380 available: used 600, 600 / 980 = 61.2 %.
		expect(UsedPercent::space(1000.0, 400.0, 380.0))->toBe(62.0)
			->and(UsedPercent::space(1000.0, 0.0, 0.0))->toBe(100.0)
			->and(UsedPercent::space(1000.0, 1000.0, 1000.0))->toBe(0.0)
			->and(UsedPercent::inodes(65536000.0, 60000000.0))->toBe(9.0);
	});

	it('is unknown for missing or inconsistent values', function () {
		expect(UsedPercent::space(null, 1.0, 1.0))->toBeNull()
			->and(UsedPercent::space(100.0, 200.0, 100.0))->toBeNull()
			->and(UsedPercent::space(100.0, -1.0, 100.0))->toBeNull()
			->and(UsedPercent::inodes(100.0, null))->toBeNull();
	});
});

describe('number output', function () {
	it('prints plain decimals and U for anything else', function () {
		expect(Number::format(1234567890123.0))->toBe('1234567890123')
			->and(Number::format(1.5))->toBe('1.5')
			->and(Number::format(0.0))->toBe('0')
			->and(Number::format(null))->toBe('U')
			->and(Number::format(-1.0))->toBe('U')
			->and(Number::format(INF))->toBe('U')
			->and(Number::format(NAN))->toBe('U')
			->and(Number::format(1e20))->not->toContain('E')
			->and(Number::format(1e20))->not->toContain('e');
	});
});

describe('summary', function () {
	it('summarises fill, capacity, and throughput over every OST', function () {
		$s = SummaryCalculator::calculate([
			sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0)),
			sum_target('scratch-OST0001', sum_ost('scratch-OST0001', 800.0, 3000.0, 1500.0)),
			sum_target('scratch-MDT0000', ['kbytes_total' => 100.0, 'kbytes_free' => 50.0, 'kbytes_avail' => 50.0, 'files_total' => 100.0, 'files_free' => 40.0, 'md_open' => 7.0, 'md_close' => 3.0]),
		], null, 300, SUM_T);

		expect($s->value('fill_max_pct'))->toBe(80.0)
			->and($s->value('fill_min_pct'))->toBe(20.0)
			->and($s->value('fill_mean_pct'))->toBe(50.0)
			->and($s->value('fill_spread_pct'))->toBe(60.0)
			->and($s->value('inode_max_pct'))->toBe(60.0)
			->and($s->value('kbytes_total'))->toBe(2000.0)
			->and($s->value('kbytes_avail'))->toBe(1000.0)
			->and($s->value('read_bytes'))->toBe(4000.0)
			->and($s->value('write_bytes'))->toBe(2000.0)
			->and($s->value('md_ops'))->toBe(10.0)
			->and($s->value('targets_total'))->toBe(3.0)
			->and($s->value('targets_missing'))->toBe(0.0)
			->and($s->value('targets_unhealthy'))->toBe(0.0)
			->and($s->value('ost_contributors'))->toBe(2.0)
			->and($s->value('mdt_contributors'))->toBe(1.0)
			->and($s->observedAt)->toBe(SUM_T);
	});

	it('leaves a missing or stale OST out of fill and makes sums that need it unknown', function () {
		$s = SummaryCalculator::calculate([
			sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0)),
			sum_target('scratch-OST0001', sum_ost('scratch-OST0001', 900.0), SUM_T, Presence::Missing),
			sum_target('scratch-OST0002', sum_ost('scratch-OST0002', 950.0), SUM_T - 600),
		], null, 300, SUM_T);

		expect($s->value('fill_max_pct'))->toBe(20.0)
			->and($s->value('targets_missing'))->toBe(2.0)
			->and($s->value('kbytes_total'))->toBeNull()
			->and($s->value('read_bytes'))->toBeNull()
			->and($s->value('targets_total'))->toBe(3.0);
	});

	it('reports inode exhaustion even when the MDT did not report free space', function () {
		$previous = SummaryCalculator::calculate([
			sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0), SUM_T - 300),
		], null, 300, SUM_T - 300);
		$s = SummaryCalculator::calculate([
			sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0, 1600.0)),
			sum_target('scratch-MDT0000', ['kbytes_total' => 100.0, 'kbytes_free' => null, 'kbytes_avail' => 50.0, 'files_total' => 100.0, 'files_free' => 0.0], SUM_T - 299),
		], $previous, 300, SUM_T);

		$answer = SummaryScript::format($s, 300, new FixedClock(SUM_T));

		expect($answer)->toContain('inode_max_pct:100')
			->and($answer)->toContain('fill_max_pct:20')
			->and($answer)->toContain('targets_missing:1')
			->and($answer)->toEndWith('age:299')
			->and(SummaryScript::format($s, 300, new FixedClock(SUM_T + 300)))->toContain('read_bytes_rate:2')
			->and(SummaryScript::format($s, 300, new FixedClock(SUM_T + 602)))->toContain('inode_max_pct:U', 'fill_max_pct:20');
	});

	it('serves an inode-only reading without making unrelated counters current', function () {
		$target = sum_target('scratch-OST0000', ['files_total' => 100.0, 'files_free' => 0.0, 'read_bytes' => 500.0]);
		$s      = SummaryCalculator::calculate([$target], null, 300, SUM_T);
		$answer = SummaryScript::format($s, 300, new FixedClock(SUM_T));

		expect($s->value('targets_missing'))->toBe(1.0)
			->and($answer)->toContain('targets_missing:1')
			->and($answer)->toContain('inode_max_pct:100')
			->and($answer)->toContain('fill_max_pct:U')
			->and($answer)->toContain('kbytes_total:U')
			->and($answer)->toContain('read_bytes:U')
			->and($answer)->toEndWith('age:0')
			->and(SummaryScript::format($s, 300, new FixedClock(SUM_T + 901)))->toContain('inode_max_pct:U', 'targets_missing:U');

		$empty = sum_round_trip(SummaryCalculator::calculate([], $s, 300, SUM_T + 300));
		expect(SummaryScript::format($empty, 300, new FixedClock(SUM_T + 300)))->toContain('inode_max_pct:U', 'targets_missing:U')->toEndWith('age:300');

		// Before the first byte reading, new inodes are the only clock.
		$next = sum_target('scratch-OST0000', ['files_total' => 100.0, 'files_free' => 50.0], SUM_T + 600);
		$last = sum_round_trip(SummaryCalculator::calculate([$next], $empty, 300, SUM_T + 600));
		expect(SummaryScript::format($last, 300, new FixedClock(SUM_T + 600)))->toContain('inode_max_pct:50')->toEndWith('age:0');
	});

	it('keeps the byte outage visible through inode-only polls until capacity returns', function () {
		// A legacy summary has one shared observation time.
		$last = sum_round_trip(new Summary(['targets_total' => 1.0, 'targets_missing' => 0.0, 'fill_max_pct' => 20.0, 'inode_max_pct' => 10.0], [], SUM_T, SUM_T));

		foreach ([300, 600, 900, 1200] as $elapsed) {
			$now    = SUM_T + $elapsed;
			$target = sum_target('scratch-OST0000', ['files_total' => 100.0, 'files_free' => 5.0, 'read_bytes' => 1000.0 + $elapsed], $now);
			$last   = sum_round_trip(SummaryCalculator::calculate([$target], $last, 300, $now));
			$answer = SummaryScript::format($last, 300, new FixedClock($now));

			expect($answer)->toEndWith('age:' . $elapsed)
				->and($answer)->toContain('targets_missing:1', 'inode_max_pct:95')
				->and($answer)->toContain('fill_max_pct:U', 'read_bytes:U', 'read_bytes_rate:U');
		}

		expect(SummaryScript::format($last, 300, new FixedClock($now + 900)))->toContain('targets_missing:1')
			->and(SummaryScript::format($last, 300, new FixedClock($now + 901)))->toContain('targets_missing:U', 'inode_max_pct:U')->toEndWith('age:2101');

		$now    = SUM_T + 2400;
		$target = sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 400.0), $now);
		$last   = sum_round_trip(SummaryCalculator::calculate([$target], $last, 300, $now));
		expect(SummaryScript::format($last, 300, new FixedClock($now)))->toContain('targets_missing:0', 'fill_max_pct:40', 'inode_max_pct:10')->toEndWith('age:0');
	});

	it('does not give an undated inode row the byte observation time', function () {
		$stored = sum_round_trip(new Summary(['fill_max_pct' => 20.0, 'inode_max_pct' => 99.0], [], SUM_T, SUM_T, [], 0));

		expect(SummaryScript::format($stored, 300, new FixedClock(SUM_T)))->toContain('inode_max_pct:U', 'fill_max_pct:20')->toEndWith('age:0');
	});

	it('round trips the inode and byte observation times independently', function (int $bytesAt, int $inodeAt) {
		$s = SummaryCalculator::calculate([
			sum_target('scratch-OST0000', ['kbytes_total' => 100.0, 'kbytes_free' => 60.0, 'kbytes_avail' => 60.0], $bytesAt),
			sum_target('scratch-MDT0000', ['files_total' => 100.0, 'files_free' => 0.0], $inodeAt),
		], null, 300, SUM_T);

		$stored = sum_round_trip($s);

		expect($stored->observedAt)->toBe(min($inodeAt, $bytesAt))
			->and($stored->capacityAt)->toBe($bytesAt)
			->and($stored->inodeAt)->toBe($inodeAt);

		$answer = SummaryScript::format($stored, 300, new FixedClock(SUM_T + 602));
		expect($answer)->toContain($bytesAt === SUM_T ? 'fill_max_pct:40' : 'fill_max_pct:U')
			->and($answer)->toContain($inodeAt === SUM_T ? 'inode_max_pct:100' : 'inode_max_pct:U');
	})->with([
		'older inodes' => [SUM_T, SUM_T - 299],
		'older bytes'  => [SUM_T - 299, SUM_T],
		'shared time'  => [SUM_T, SUM_T],
	]);

	it('keeps byte fill when either inode reading is stale or missing', function (string $metric, ?float $value, int $at) {
		$ost             = sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0));
		$values          = $ost->values;
		$values[$metric] = new Observation(1, $metric, $value, $at, $at, 1, 300);
		$s               = SummaryCalculator::calculate([
			new SummaryTarget($ost->id, $ost->review, $ost->presence, $ost->condition, $values),
			sum_target('scratch-MDT0000', ['files_total' => 100.0, 'files_free' => 0.0], SUM_T, Presence::Missing),
		], null, 300, SUM_T);

		$answer = SummaryScript::format($s, 300, new FixedClock(SUM_T));

		expect($answer)->toContain('inode_max_pct:U')
			->and($answer)->toContain('fill_max_pct:20')
			->and($answer)->toContain('kbytes_avail:800')
			->and($answer)->toContain('targets_missing:1')
			->and($answer)->toEndWith('age:0');
	})->with([
		'old inode total' => ['files_total', 100.0, SUM_T - 300],
		'old inode free'  => ['files_free', 0.0, SUM_T - 300],
		'no inode free'   => ['files_free', null, SUM_T],
	]);

	it('publishes unknown for a counter sum when any member reset', function () {
		$s = SummaryCalculator::calculate([
			sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0)),
			sum_target('scratch-OST0001', sum_ost('scratch-OST0001', 300.0), SUM_T, Presence::Present, Condition::InService, ['read_bytes']),
		], null, 300, SUM_T);

		expect($s->value('read_bytes'))->toBeNull()
			->and($s->value('write_bytes'))->toBe(1000.0)
			->and($s->value('fill_max_pct'))->toBe(30.0);
	});

	it('keeps a counter with no observation or a rejected line unknown, so a sum that needs it is unknown', function () {
		$ost1 = sum_ost('scratch-OST0001', 300.0);
		unset($ost1['write_bytes']);
		$rejected = sum_ost('scratch-OST0001', 300.0, 1000.0, 0.0);
		$rejected['write_bytes'] = null;

		foreach ([$ost1, $rejected] as $values) {
			$s = SummaryCalculator::calculate([
				sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0)),
				sum_target('scratch-OST0001', $values),
			], null, 300, SUM_T);

			expect($s->value('write_bytes'))->toBeNull()
				->and($s->value('read_bytes'))->toBe(2000.0)
				->and($s->value('ost_contributors'))->toBe(1.0);
		}
	});

	it('counts an absent counter line as zero for a present, in-service OST that reported its other values', function () {
		$s = SummaryCalculator::calculate([
			sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0)),
			sum_absent(sum_target('scratch-OST0001', sum_ost('scratch-OST0001', 300.0)), 'write_bytes'),
		], null, 300, SUM_T);

		expect($s->value('write_bytes'))->toBe(500.0)
			->and($s->value('read_bytes'))->toBe(2000.0)
			->and($s->value('ost_contributors'))->toBe(2.0)
			->and($s->members['write_bytes'])->toBe(sha1("scratch-OST0000:write_bytes\nscratch-OST0001:write_bytes"));
	});

	it('keeps the sum unknown when the OST with an absent line is missing, unhealthy, stale, or reported nothing else', function () {
		$healthy = sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0));
		$cases   = [
			'missing'   => sum_absent(sum_target('scratch-OST0001', sum_ost('scratch-OST0001', 300.0), SUM_T, Presence::Missing), 'write_bytes'),
			'degraded'  => sum_absent(sum_target('scratch-OST0001', sum_ost('scratch-OST0001', 300.0), SUM_T, Presence::Present, Condition::Degraded), 'write_bytes'),
			'unknown'   => sum_absent(sum_target('scratch-OST0001', sum_ost('scratch-OST0001', 300.0), SUM_T, Presence::Present, Condition::Unknown), 'write_bytes'),
			'stale'     => sum_absent(sum_target('scratch-OST0001', sum_ost('scratch-OST0001', 300.0), SUM_T - 600), 'write_bytes'),
			'read lost' => sum_absent(sum_target('scratch-OST0001', array_map(static fn (): ?float => null, sum_ost('scratch-OST0001', 300.0))), 'write_bytes'),
		];

		foreach ($cases as $case => $target) {
			$s = SummaryCalculator::calculate([$healthy, $target], null, 300, SUM_T);

			expect($s->value('write_bytes'))->toBeNull($case);
		}
	});

	it('leaves an absent metadata operation out of md_ops instead of counting it, since an MDT is never in service', function () {
		$mdt = sum_absent(sum_target('scratch-MDT0000', ['kbytes_total' => 100.0, 'kbytes_free' => 50.0, 'kbytes_avail' => 50.0, 'md_open' => 7.0], SUM_T, Presence::Present, Condition::Unknown), 'md_close');
		$s   = SummaryCalculator::calculate([$mdt], null, 300, SUM_T);

		expect($s->value('md_ops'))->toBe(7.0)
			->and($s->members['md_ops'])->toBe(sha1('scratch-MDT0000:md_open'));
	});

	it('keeps the sum unknown when a counter with a value is cleared and goes absent', function () {
		// 1000 + 10000, then OST0001's stats are cleared: its write line is
		// gone under a new start time. Zero for it would publish 12000 after
		// 11000 and hide the clear, so the reset interval is unknown.
		$before  = SummaryCalculator::calculate([
			sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0, 1000.0, 1000.0)),
			sum_target('scratch-OST0001', sum_ost('scratch-OST0001', 300.0, 1000.0, 10000.0)),
		], null, 300, SUM_T);
		$cleared = sum_target('scratch-OST0001', array_merge(sum_ost('scratch-OST0001', 300.0, 1000.0), ['write_bytes' => null]), SUM_T + 300, Presence::Present, Condition::InService, ['write_bytes']);
		$after   = SummaryCalculator::calculate([sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0, 1000.0, 12000.0), SUM_T + 300), $cleared], $before, 300, SUM_T + 300);

		expect($before->value('write_bytes'))->toBe(11000.0)
			->and($cleared->value('write_bytes')?->continuity)->toBe(Continuity::Reset)
			->and($after->value('write_bytes'))->toBeNull();
	});

	it('publishes unknown once when the members of a counter sum change', function () {
		$two   = [sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0)), sum_target('scratch-OST0001', sum_ost('scratch-OST0001', 300.0))];
		$first = SummaryCalculator::calculate([$two[0]], null, 300, SUM_T);
		$grown = SummaryCalculator::calculate($two, $first, 300, SUM_T + 300);
		$next  = SummaryCalculator::calculate($two, $grown, 300, SUM_T + 600);

		expect($first->value('read_bytes'))->toBe(1000.0)
			->and($grown->value('read_bytes'))->toBeNull()
			->and($grown->value('fill_max_pct'))->toBe(30.0)
			->and($next->value('read_bytes'))->toBe(2000.0);
	});

	it('ignores ignored targets and counts unhealthy ones among those whose condition is known', function () {
		$s = SummaryCalculator::calculate([
			sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0)),
			sum_target('scratch-OST0001', sum_ost('scratch-OST0001', 990.0), SUM_T, Presence::Present, Condition::Degraded),
			sum_target('scratch-OST0002', sum_ost('scratch-OST0002', 999.0), SUM_T, Presence::Present, Condition::InService, [], Review::Ignored),
		], null, 300, SUM_T);

		expect($s->value('targets_total'))->toBe(2.0)
			->and($s->value('targets_unhealthy'))->toBe(1.0)
			->and($s->value('fill_max_pct'))->toBe(99.0);
	});

	it('has no values but the counts for a filesystem with no targets', function () {
		$s = SummaryCalculator::calculate([], null, 300, SUM_T);

		expect($s->value('fill_max_pct'))->toBeNull()
			->and($s->value('read_bytes'))->toBeNull()
			->and($s->value('targets_total'))->toBe(0.0);
	});
});

describe('rates', function () {
	/**
	 * Two OSTs and one MDT read at $at; $add is added to every counter.
	 *
	 * @return list<SummaryTarget>
	 */
	$fs = fn (int $at, float $add = 0.0, array $reset = []): array => [
		sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0, 1000.0 + $add, 500.0 + $add), $at, Presence::Present, Condition::InService, $reset),
		sum_target('scratch-OST0001', sum_ost('scratch-OST0001', 400.0, 1000.0 + $add, 500.0 + $add), $at),
		sum_target('scratch-MDT0000', ['kbytes_total' => 100.0, 'kbytes_free' => 50.0, 'kbytes_avail' => 50.0, 'md_open' => 7.0 + $add, 'md_close' => 3.0], $at),
	];

	it('are the change in each sum over the time between the two reads', function () use ($fs) {
		$first  = SummaryCalculator::calculate($fs(SUM_T), null, 300, SUM_T);
		$second = SummaryCalculator::calculate($fs(SUM_T + 300, 3000.0), $first, 300, SUM_T + 300);

		expect($first->value('read_bytes_rate'))->toBeNull()
			->and($first->counterAt)->toBe(['read_bytes' => SUM_T, 'write_bytes' => SUM_T, 'md_ops' => SUM_T])
			->and($second->value('read_bytes_rate'))->toBe(20.0)
			->and($second->value('write_bytes_rate'))->toBe(20.0)
			->and($second->value('md_ops_rate'))->toBe(10.0);
	});

	it('are unknown for the three runs a reset makes the sum unknown or unmatched, then resume', function () use ($fs) {
		// The reset run leaves the target out of the sum, the next run puts
		// it back (a member change), and the run after has no known previous
		// sum; the fourth has a rate again.
		$runs = [SummaryCalculator::calculate($fs(SUM_T), null, 300, SUM_T)];

		foreach ([1, 2, 3, 4] as $i) {
			$runs[] = SummaryCalculator::calculate($fs(SUM_T + 300 * $i, 3000.0 * $i, $i === 1 ? ['read_bytes'] : []), $runs[$i - 1], 300, SUM_T + 300 * $i);
		}

		expect(array_map(static fn (Summary $s): ?float => $s->value('read_bytes'), $runs))->toBe([2000.0, null, null, 20000.0, 26000.0])
			->and(array_map(static fn (Summary $s): ?float => $s->value('read_bytes_rate'), $runs))->toBe([null, null, null, null, 20.0])
			->and($runs[1]->value('write_bytes_rate'))->toBe(20.0);
	});

	it('are unknown for two runs when every summed target resets at once', function () {
		$osts = fn (int $i, bool $reset): array => [
			sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0, 1000.0 + 3000.0 * $i), SUM_T + 300 * $i, Presence::Present, Condition::InService, $reset ? ['read_bytes'] : []),
			sum_target('scratch-OST0001', sum_ost('scratch-OST0001', 400.0, 1000.0 + 3000.0 * $i), SUM_T + 300 * $i, Presence::Present, Condition::InService, $reset ? ['read_bytes'] : []),
		];
		$runs = [SummaryCalculator::calculate($osts(0, false), null, 300, SUM_T)];

		foreach ([1, 2, 3] as $i) {
			$runs[] = SummaryCalculator::calculate($osts($i, $i === 1), $runs[$i - 1], 300, SUM_T + 300 * $i);
		}

		expect(array_map(static fn (Summary $s): ?float => $s->value('read_bytes_rate'), $runs))->toBe([null, null, null, 20.0]);
	});

	it('are unknown when the member set changes, the previous read is too old, or the sum went down', function () use ($fs) {
		$first   = SummaryCalculator::calculate($fs(SUM_T), null, 300, SUM_T);
		$joined  = SummaryCalculator::calculate(array_merge($fs(SUM_T + 300, 3000.0), [sum_target('scratch-OST0002', sum_ost('scratch-OST0002', 100.0), SUM_T + 300)]), $first, 300, SUM_T + 300);
		$late    = SummaryCalculator::calculate($fs(SUM_T + 601, 3000.0), $first, 300, SUM_T + 601);
		$dropped = SummaryCalculator::calculate($fs(SUM_T + 300, -100.0), $first, 300, SUM_T + 300);

		expect($joined->value('read_bytes_rate'))->toBeNull()
			->and($late->value('read_bytes_rate'))->toBeNull()
			->and($late->value('md_ops_rate'))->toBeNull()
			->and($dropped->value('read_bytes_rate'))->toBeNull();
	});

	it('are unknown when the summed values were read at different times', function () {
		$first  = SummaryCalculator::calculate([
			sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0), SUM_T),
			sum_target('scratch-OST0001', sum_ost('scratch-OST0001', 400.0), SUM_T),
		], null, 300, SUM_T);
		$second = SummaryCalculator::calculate([
			sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0, 4000.0), SUM_T + 300),
			sum_target('scratch-OST0001', sum_ost('scratch-OST0001', 400.0, 4000.0), SUM_T + 200),
		], $first, 300, SUM_T + 300);

		expect($second->value('read_bytes'))->toBe(8000.0)
			->and($second->counterAt['read_bytes'])->toBe(0)
			->and($second->value('read_bytes_rate'))->toBeNull();
	});

	it('are served only while the summary is current', function () use ($fs) {
		$first  = SummaryCalculator::calculate($fs(SUM_T), null, 300, SUM_T);
		$second = SummaryCalculator::calculate($fs(SUM_T + 300, 3000.0), $first, 300, SUM_T + 300);

		expect(SummaryScript::format($second, 300, new FixedClock(SUM_T + 310)))->toContain('read_bytes_rate:20')->toContain('md_ops_rate:10')
			->and(SummaryScript::format($second, 300, new FixedClock(SUM_T + 900)))->toContain('read_bytes_rate:U')->toContain('fill_max_pct:40');
	});
});

describe('summary input', function () {
	$summary = fn (int $at): Summary => SummaryCalculator::calculate([sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0), $at)], null, 300, $at);

	it('serves every value as a name:value pair in one answer', function () use ($summary) {
		$answer = SummaryScript::format($summary(SUM_T), 300, new FixedClock(SUM_T + 10));
		$pairs  = [];

		foreach (explode(' ', $answer) as $pair) {
			[$name, $value] = explode(':', $pair);
			$pairs[$name]   = $value;
		}

		expect(array_keys($pairs))->toBe(array_merge(Summary::GAUGES, Summary::COUNTERS, Summary::RATES, [Summary::AGE]))
			->and($pairs['fill_max_pct'])->toBe('20')
			->and($pairs['read_bytes'])->toBe('1000')
			->and($pairs['age'])->toBe('10');
	});

	it('serves gauges but not counters while delayed, and nothing when stale or never computed', function () use ($summary) {
		$delayed = SummaryScript::format($summary(SUM_T), 300, new FixedClock(SUM_T + 600));
		$stale   = SummaryScript::format($summary(SUM_T), 300, new FixedClock(SUM_T + 1000));
		$never   = SummaryScript::format(null, 300, new FixedClock(SUM_T));

		expect($delayed)->toContain('fill_max_pct:20')->toContain('read_bytes:U')
			->and($stale)->toContain('fill_max_pct:U')->toContain('targets_total:U')
			->and($never)->toContain('fill_max_pct:U')->toContain('age:U');
	});

	it('keeps age increasing through empty capacity reads without serving other metrics', function () use ($summary) {
		$last = $summary(SUM_T);

		foreach ([300, 600, 1200] as $elapsed) {
			$now    = SUM_T + $elapsed;
			$target = sum_target('scratch-OST0000', ['read_bytes' => 900.0 + $elapsed], $now);
			$last   = SummaryCalculator::calculate([$target], $last, 300, $now);
			$answer = SummaryScript::format($last, 300, new FixedClock($now));

			expect($answer)->toEndWith('age:' . $elapsed)
				->and($answer)->toContain('fill_max_pct:U')
				->and($answer)->toContain('read_bytes:U')
				->and($answer)->toContain('read_bytes_rate:U');
		}
	});

	it('expires each aggregate at its oldest contribution even when capacity is newer', function (bool $reverse) {
		// A stats-only OSS failed on the next attempt. The other nodes
		// refreshed capacity and counters just inside the 300 s interval.
		$targets = [
			sum_target('scratch-OST0000', sum_ost('scratch-OST0000', 200.0), SUM_T + 270),
			sum_target('scratch-OST0001', ['read_bytes' => 300.0, 'write_bytes' => 40.0]),
			sum_target('scratch-MDT0000', ['md_open' => 50.0], SUM_T + 270),
			sum_target('scratch-MDT0001', ['md_open' => 70.0], SUM_T + 10),
		];
		$s = SummaryCalculator::calculate($reverse ? array_reverse($targets) : $targets, null, 300, SUM_T + 270);
		$stored = sum_round_trip($s, $reverse);

		expect($stored->capacityAt)->toBe(SUM_T + 270)
			->and(SummaryScript::format($stored, 300, new FixedClock(SUM_T + 450)))
			->toContain('read_bytes:1300', 'write_bytes:540', 'md_ops:120', 'read_bytes_rate:U', 'md_ops_rate:U')
			->and(SummaryScript::format($stored, 300, new FixedClock(SUM_T + 451)))
			->toContain('read_bytes:U', 'write_bytes:U', 'md_ops:120', 'fill_max_pct:20', 'age:181')
			->and(SummaryScript::format($stored, 300, new FixedClock(SUM_T + 461)))
			->toContain('md_ops:U', 'fill_max_pct:20', 'age:191');
	})->with([false, true]);

	it('uses the shared read time from older caches that stamped raw counters with capacity time', function () {
		try {
			$GLOBALS['__pfs_db_rows'] = ['FROM plugin_pfs_summary' => [
				['metric' => 'md_ops_rate', 'value' => '1', 'observed_at' => SUM_T],
				['metric' => 'fill_max_pct', 'value' => '20', 'observed_at' => SUM_T + 270],
				['metric' => 'md_ops', 'value' => '1000', 'observed_at' => SUM_T + 270],
			]];
			$stored = (new SummaryRepository(false))->find(1);

			expect(SummaryScript::format($stored, 300, new FixedClock(SUM_T + 450)))->toContain('md_ops:1000', 'md_ops_rate:1')
				->and(SummaryScript::format($stored, 300, new FixedClock(SUM_T + 451)))->toContain('md_ops:U', 'md_ops_rate:U', 'fill_max_pct:20');
		} finally {
			$GLOBALS['__pfs_db_rows'] = [];
		}
	});

	it('serves a rate only while the counter it comes from is current, even when capacity is', function () {
		$values = array_fill_keys(array_merge(Summary::GAUGES, Summary::COUNTERS, Summary::RATES), 1.0);
		$values['targets_missing'] = 0.0;
		$at     = ['read_bytes' => SUM_T, 'write_bytes' => SUM_T + 299, 'md_ops' => 0];
		$answer = SummaryScript::format(new Summary($values, [], SUM_T + 299, SUM_T + 299, $at), 300, new FixedClock(SUM_T + 460));

		// read_bytes was read 460 s ago, past 1.5 intervals, while the
		// capacity read the summary time comes from is 161 s old.
		expect($answer)->toContain('fill_max_pct:1')
			->and($answer)->toContain('read_bytes:U', 'write_bytes:1')
			->and($answer)->toContain('read_bytes_rate:U')
			->and($answer)->toContain('write_bytes_rate:1')
			->and($answer)->toContain('md_ops_rate:U');
	});

	it('keeps every summary name a valid RRD data source name', function () {
		foreach (Summary::names() as $name) {
			expect($name)->toMatch('/^[a-zA-Z0-9_]{1,19}$/');
		}
	});
});
