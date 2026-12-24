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

use Somethingwithproof\Pfs\AdminState;
use Somethingwithproof\Pfs\Condition;
use Somethingwithproof\Pfs\Continuity;
use Somethingwithproof\Pfs\Filesystem;
use Somethingwithproof\Pfs\FixedClock;
use Somethingwithproof\Pfs\Freshness;
use Somethingwithproof\Pfs\FreshnessEvaluator;
use Somethingwithproof\Pfs\InventoryPlan;
use Somethingwithproof\Pfs\InventoryReconciler;
use Somethingwithproof\Pfs\NodeReport;
use Somethingwithproof\Pfs\Observation;
use Somethingwithproof\Pfs\Presence;
use Somethingwithproof\Pfs\ResetDetector;
use Somethingwithproof\Pfs\Review;
use Somethingwithproof\Pfs\Target;
use Somethingwithproof\Pfs\TargetId;
use Somethingwithproof\Pfs\TargetReport;
use Somethingwithproof\Pfs\ValueKind;

function pfs_fs(): Filesystem {
	return new Filesystem(1, 'scratch', 'lustre', 1, 300, AdminState::Enabled);
}

/**
 * @param list<string> $names
 */
function pfs_report(array $names, float $free = 5.0): NodeReport {
	$targets = [];

	foreach ($names as $name) {
		$id             = TargetId::parse($name) ?? throw new LogicException($name);
		$targets[$name] = new TargetReport($id, ['kbytes_free' => $free], null, Condition::InService, null);
	}

	return new NodeReport(true, true, false, null, $targets, 0, 0);
}

function pfs_target(string $name, int $source, Presence $presence = Presence::Present): Target {
	$id = TargetId::parse($name) ?? throw new LogicException($name);

	return new Target(7, 1, $id, Review::Accepted, $presence, Condition::InService, null, $source, 100, 200);
}

describe('freshness', function () {
	it('grades age against the expected interval', function (int $age, Freshness $expected) {
		$clock = new FixedClock(10000);

		expect((new FreshnessEvaluator($clock))->evaluate(10000 - $age, 300))->toBe($expected);
	})->with([
		'just read'          => [0, Freshness::Current],
		'one and a half'     => [450, Freshness::Current],
		'just over'          => [451, Freshness::Delayed],
		'three intervals'    => [900, Freshness::Delayed],
		'past three'         => [901, Freshness::Stale],
		'clock skew, small'  => [-300, Freshness::Current],
		'clock skew, large'  => [-301, Freshness::Stale],
	]);

	it('says never for a value that was never observed', function () {
		expect((new FreshnessEvaluator(new FixedClock(10000)))->evaluate(0, 300))->toBe(Freshness::Never);
	});
});

describe('reset detection', function () {
	$previous = new Observation(1, 'read_bytes', 1000.0, 100, 100, 3, 300, Continuity::Continuous, '1731000000.000000001', 0);

	it('keeps a growing counter from the same source and start continuous', function () use ($previous) {
		expect(ResetDetector::continuity($previous, 1500.0, '1731000000.000000001', 3, ValueKind::Counter))->toBe(Continuity::Continuous);
	});

	it('marks a reset when the counter goes backwards, the start time changes, or the source moves', function (?float $value, ?string $start, int $source) use ($previous) {
		expect(ResetDetector::continuity($previous, $value, $start, $source, ValueKind::Counter))->toBe(Continuity::Reset);
	})->with([
		'decrease'      => [10.0, '1731000000.000000001', 3],
		'new start'     => [1500.0, '1731599000.000000001', 3],
		'failover'      => [1500.0, '1731000000.000000001', 4],
	]);

	it('marks a reset when the previous value was unknown', function () {
		$unknown = new Observation(1, 'read_bytes', null, 100, 100, 3, 300);

		expect(ResetDetector::continuity($unknown, 1500.0, null, 3, ValueKind::Counter))->toBe(Continuity::Reset);
	});

	it('does not publish a counter value across a reset', function () {
		$reset = new Observation(1, 'read_bytes', 10.0, 100, 100, 3, 300, Continuity::Reset);

		expect($reset->published())->toBeNull()
			->and((new Observation(1, 'read_bytes', 10.0, 100, 100, 3, 300))->published())->toBe(10.0);
	});

	it('continues from an absent counter line only with the same start time and source', function () {
		$absent = new Observation(1, 'write_bytes', null, 100, 100, 3, 300, Continuity::Absent, '1731000000.000000001', 0);

		expect(ResetDetector::continuity($absent, 4096.0, '1731000000.000000001', 3, ValueKind::Counter))->toBe(Continuity::Continuous)
			->and(ResetDetector::continuity($absent, 4096.0, '1731599000.000000001', 3, ValueKind::Counter))->toBe(Continuity::Reset)
			->and(ResetDetector::continuity($absent, 4096.0, '1731000000.000000001', 4, ValueKind::Counter))->toBe(Continuity::Reset)
			->and(ResetDetector::continuity($absent, 4096.0, null, 3, ValueKind::Counter))->toBe(Continuity::Reset);
	});

	it('treats a counter that goes absent after a value, or under a new start time or node, as a reset', function () {
		$start   = '1731000000.000000001';
		$cleared = '1731599000.000000001';
		$counted = new Observation(1, 'write_bytes', 10000.0, 100, 100, 3, 300, Continuity::Continuous, $start, 0);
		$absent  = new Observation(1, 'write_bytes', null, 100, 100, 3, 300, Continuity::Absent, $start, 0);

		// A stats clear: the counter had a value, now the line is gone and
		// the start time is new. Only from the next read on is it absent.
		$reset = new Observation(1, 'write_bytes', null, 400, 400, 3, 300, ResetDetector::absent($counted, $cleared, 3), $cleared, 1);

		expect($reset->continuity)->toBe(Continuity::Reset)
			->and(ResetDetector::absent($counted, $start, 3))->toBe(Continuity::Reset)
			->and(ResetDetector::absent($reset, $cleared, 3))->toBe(Continuity::Absent)
			->and(ResetDetector::absent($absent, $start, 3))->toBe(Continuity::Absent)
			->and(ResetDetector::absent($absent, $cleared, 3))->toBe(Continuity::Reset)
			->and(ResetDetector::absent($absent, $start, 4))->toBe(Continuity::Reset)
			->and(ResetDetector::absent($absent, null, 3))->toBe(Continuity::Reset)
			->and(ResetDetector::absent(null, $start, 3))->toBe(Continuity::Absent);
	});

	it('never treats a gauge as reset', function () use ($previous) {
		expect(ResetDetector::continuity($previous, 1.0, null, 9, ValueKind::Gauge))->toBe(Continuity::Continuous);
	});
});

describe('inventory', function () {
	it('stores none of a node\'s new targets when they do not fit, and keeps the other nodes working', function () {
		$many     = static fn (int $from, int $count): array => array_map(static fn (int $i): string => sprintf('scratch-OST%04x', $i), range($from, $from + $count - 1));
		$existing = ['scratch-OST0000' => pfs_target('scratch-OST0000', 3), 'scratch-OST0001' => pfs_target('scratch-OST0001', 4), 'scratch-OST0002' => pfs_target('scratch-OST0002', 3)];
		$flood    = pfs_report(array_merge(['scratch-OST0000'], $many(100, InventoryReconciler::MAX_NODE_TARGETS - 1)));
		$plan     = InventoryReconciler::reconcile(pfs_fs(), [3 => $flood, 4 => pfs_report(['scratch-OST0001', 'scratch-OST0003'])], $existing);

		// Node 3's known target updates; OST0002, which its full answer left
		// out, is missing. Node 4 can still add a target.
		expect($plan->refused)->toBe([3 => InventoryReconciler::MAX_NODE_TARGETS - 1])
			->and(array_keys($plan->updates))->toBe(['scratch-OST0000', 'scratch-OST0001', 'scratch-OST0002', 'scratch-OST0003'])
			->and($plan->updates['scratch-OST0002']->presence)->toBe(Presence::Missing);

		$fits = InventoryReconciler::reconcile(pfs_fs(), [3 => pfs_report(array_merge(array_keys($existing), $many(100, InventoryReconciler::MAX_NODE_TARGETS - 2)))], $existing);
		expect($fits->refused)->toBe([])
			->and(count($fits->updates))->toBe(InventoryReconciler::MAX_NODE_TARGETS + 1);
	});

	it('gives a node\'s new targets the place of its own missing ones, and of another node\'s only after a week', function () {
		$now  = 1_800_000_000;
		$make = static fn (int $i, int $node, Presence $presence = Presence::Present, int $seen = 1_800_000_000, Review $review = Review::Proposed): Target => new Target($i + 1, 1, TargetId::parse(sprintf('scratch-OST%04x', $i)) ?? throw new LogicException(), $review, $presence, Condition::InService, null, $node, 100, $seen);
		$full = [];

		// Nodes 3 and 4 fill the filesystem; node 5 comes later.
		for ($i = 0; $i < InventoryReconciler::MAX_TARGETS; $i++) {
			$target                = $make($i, $i < InventoryReconciler::MAX_NODE_TARGETS ? 3 : 4);
			$full[$target->name()] = $target;
		}

		$week                    = $now - InventoryReconciler::SPARE_AFTER;
		$full['scratch-OST0005'] = $make(5, 3, Presence::Missing, $now - 300);
		$full['scratch-OST0006'] = $make(6, 3, Presence::Missing, $now - 600);
		$full['scratch-OST0007'] = $make(7, 3, Presence::Missing, $week - 9, Review::Accepted);
		$full['scratch-OST0008'] = $make(8, 3, Presence::Missing, $week - 9);
		$run                     = static fn (int $node, array $names): InventoryPlan => InventoryReconciler::reconcile(pfs_fs(), [$node => pfs_report($names)], $full, $now);

		// OST0008 is reported again, so it stays; OST0007 was accepted.
		$own = $run(3, ['scratch-OST0008', 'scratch-MDT0000']);
		expect(array_keys($own->dropped))->toBe(['scratch-OST0006'])
			->and($own->refused)->toBe([])
			->and($run(3, ['scratch-OST0008', 'scratch-MDT0000', 'scratch-MDT0001', 'scratch-MDT0002'])->refused)->toBe([3 => 3]);

		// Of node 3's missing targets, node 5 may use only the old one.
		$other = $run(5, ['scratch-MDT0000']);
		expect(array_keys($other->dropped))->toBe(['scratch-OST0008'])
			->and($run(5, ['scratch-MDT0000', 'scratch-MDT0001'])->dropped)->toBe([])
			->and($run(5, ['scratch-MDT0000', 'scratch-MDT0001'])->refused)->toBe([5 => 2]);

		// Node 4 supplies as many as it may; node 3's space is not for it.
		expect($run(4, ['scratch-MDT0000'])->refused)->toBe([4 => 1]);

		// Node 4 was deleted or disabled: its targets nobody reviewed make
		// room at once, reviewed ones stay, and unknown nodes free nothing.
		$full['scratch-OST2000'] = $make(0x2000, 4, Presence::Present, $now - 300, Review::Accepted);
		$left                    = static fn (?array $active): InventoryPlan => InventoryReconciler::reconcile(pfs_fs(), [5 => pfs_report(['scratch-MDT0000', 'scratch-MDT0001', 'scratch-MDT0002'])], $full, $now, $active);
		$gone                    = $left([3, 5]);
		expect($gone->refused)->toBe([])
			->and(count($gone->dropped))->toBe(3)
			->and($gone->dropped)->not->toHaveKey('scratch-OST2000')
			->and($left([3, 4, 5])->refused)->toBe([5 => 3])
			->and($left(null)->refused)->toBe([5 => 3]);

		// Below both limits nothing is ever removed.
		unset($full['scratch-OST0009']);
		expect(InventoryReconciler::reconcile(pfs_fs(), [5 => pfs_report(['scratch-MDT0000'])], $full, $now)->dropped)->toBe([]);
	});

	it('recovers a node at its limit in two reads once it reports its real targets again', function () {
		$new  = static fn (string $name, Presence $presence): Target => new Target(7, 1, TargetId::parse($name) ?? throw new LogicException($name), Review::Proposed, $presence, Condition::InService, null, 3, 100, 200);
		$full = [];

		for ($i = 0; $i < InventoryReconciler::MAX_NODE_TARGETS; $i++) {
			$name        = sprintf('scratch-OST%04x', $i);
			$full[$name] = $new($name, Presence::Present);
		}

		$reads = [3 => pfs_report(['scratch-MDT0000', 'scratch-MDT0001'])];
		$first = InventoryReconciler::reconcile(pfs_fs(), $reads, $full);
		expect($first->refused)->toBe([3 => 2])
			->and($first->dropped)->toBe([])
			->and(count($first->updates))->toBe(InventoryReconciler::MAX_NODE_TARGETS);

		foreach ($first->updates as $name => $update) {
			$full[$name] = $new($name, $update->presence);
		}

		$second = InventoryReconciler::reconcile(pfs_fs(), $reads, $full);
		expect($second->refused)->toBe([])
			->and(count($second->dropped))->toBe(2)
			->and(array_keys($second->updates))->toBe(['scratch-MDT0000', 'scratch-MDT0001']);
	});

	it('counts new targets of every node in a run and stored targets that are missing', function () {
		$half  = InventoryReconciler::MAX_NODE_TARGETS;
		$names = static fn (int $from, int $count): array => array_map(static fn (int $i): string => sprintf('scratch-OST%04x', $i), range($from, $from + $count - 1));
		$plan  = InventoryReconciler::reconcile(pfs_fs(), [3 => pfs_report($names(0, $half)), 4 => pfs_report($names($half, $half)), 5 => pfs_report(['scratch-MDT0000'])], []);
		expect($plan->refused)->toBe([5 => 1])
			->and(count($plan->updates))->toBe(InventoryReconciler::MAX_TARGETS);

		// Other names on each read cannot grow the inventory past the limit,
		// and an accepted target never gives up its place.
		$stored = [];
		foreach ($names(0, InventoryReconciler::MAX_TARGETS) as $name) {
			$stored[$name] = pfs_target($name, 3, Presence::Missing);
		}
		$next = InventoryReconciler::reconcile(pfs_fs(), [3 => pfs_report(['scratch-OSTfff0'])], $stored, 1_800_000_000);
		expect($next->refused)->toBe([3 => 1])
			->and($next->updates)->toBe([]);
	});

	it('proposes new targets with the reporting node as source', function () {
		$plan = InventoryReconciler::reconcile(pfs_fs(), [3 => pfs_report(['scratch-OST0000', 'scratch-OST0001'])], []);

		expect(array_keys($plan->updates))->toBe(['scratch-OST0000', 'scratch-OST0001'])
			->and($plan->updates['scratch-OST0000']->existing)->toBeNull()
			->and($plan->updates['scratch-OST0000']->presence)->toBe(Presence::Present)
			->and($plan->updates['scratch-OST0000']->sourceNodeId)->toBe(3);
	});

	it('marks a target missing only when its last source was read and no longer reports it', function () {
		$existing = ['scratch-OST0001' => pfs_target('scratch-OST0001', 3)];

		$seen   = InventoryReconciler::reconcile(pfs_fs(), [3 => pfs_report(['scratch-OST0000'])], $existing);
		$failed = InventoryReconciler::reconcile(pfs_fs(), [3 => null], $existing);
		$other  = InventoryReconciler::reconcile(pfs_fs(), [4 => pfs_report(['scratch-OST0000'])], $existing);

		expect($seen->updates['scratch-OST0001']->presence)->toBe(Presence::Missing)
			->and($seen->updates['scratch-OST0001']->report)->toBeNull()
			->and($failed->updates)->toBe([])
			->and($other->updates)->not->toHaveKey('scratch-OST0001');
	});

	it('follows a target to the node that now reports it after failover', function () {
		$existing = ['scratch-OST0001' => pfs_target('scratch-OST0001', 3)];
		$plan     = InventoryReconciler::reconcile(pfs_fs(), [3 => null, 4 => pfs_report(['scratch-OST0001'])], $existing);
		$update   = $plan->updates['scratch-OST0001'];

		expect($update->presence)->toBe(Presence::Present)
			->and($update->sourceNodeId)->toBe(4)
			->and($update->existing?->id)->toBe(7);
	});

	it('uses neither value when two nodes report the same target in one run', function () {
		$plan   = InventoryReconciler::reconcile(pfs_fs(), [3 => pfs_report(['scratch-OST0001'], 5.0), 4 => pfs_report(['scratch-OST0001'], 9.0)], []);
		$update = $plan->updates['scratch-OST0001'];

		expect($update->presence)->toBe(Presence::Conflict)
			->and($update->report)->toBeNull()
			->and($update->sourceNodeId)->toBe(0);
	});

	it('ends a conflict as missing only when every node read answered without it', function () {
		// The stored source of a conflict is the last node that held it alone.
		$existing = ['scratch-OST0001' => pfs_target('scratch-OST0001', 4, Presence::Conflict)];

		$answered = InventoryReconciler::reconcile(pfs_fs(), [3 => pfs_report([]), 4 => pfs_report(['scratch-OST0000'])], $existing);
		$oneDown  = InventoryReconciler::reconcile(pfs_fs(), [3 => pfs_report([]), 4 => null], $existing);
		$ownerOk  = InventoryReconciler::reconcile(pfs_fs(), [3 => null, 4 => pfs_report([])], $existing);

		expect($answered->updates['scratch-OST0001']->presence)->toBe(Presence::Missing)
			->and($oneDown->updates)->not->toHaveKey('scratch-OST0001')
			->and($ownerOk->updates)->not->toHaveKey('scratch-OST0001');
	});

	it('treats a renamed target as a new target and the old name as missing', function () {
		$existing = ['scratch-OST0001' => pfs_target('scratch-OST0001', 3)];
		$plan     = InventoryReconciler::reconcile(pfs_fs(), [3 => pfs_report(['scratch-OST0002'])], $existing);

		expect($plan->updates['scratch-OST0001']->presence)->toBe(Presence::Missing)
			->and($plan->updates['scratch-OST0002']->existing)->toBeNull()
			->and($plan->updates['scratch-OST0002']->presence)->toBe(Presence::Present);
	});

	it('does not store targets named for another filesystem, and counts them', function () {
		$plan = InventoryReconciler::reconcile(pfs_fs(), [3 => pfs_report(['other-OST0000', 'scratch-OST0000'])], []);

		expect(array_keys($plan->updates))->toBe(['scratch-OST0000'])
			->and($plan->foreign)->toBe([3 => 1]);
	});

	it('leaves an already missing target alone', function () {
		$existing = ['scratch-OST0001' => pfs_target('scratch-OST0001', 3, Presence::Missing)];

		expect(InventoryReconciler::reconcile(pfs_fs(), [3 => pfs_report([])], $existing)->updates)->toBe([]);
	});
});

it('preserves an absent target when its last source provides only partial inventory', function () {
	$name = 'scratch-OST0001';
	$report = new NodeReport(true, true, true, null, [], 0, 0);
	foreach ([Presence::Present, Presence::Conflict] as $presence) {
		$existing = [$name => pfs_target($name, 1, $presence)];
		$plan = InventoryReconciler::reconcile(pfs_fs(), [1 => $report], $existing);
		expect($plan->updates)->not->toHaveKey($name);
	}
});
