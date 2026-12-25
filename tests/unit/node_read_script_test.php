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

use Somethingwithproof\Pfs\BeegfsBackend;
use Somethingwithproof\Pfs\GpfsBackend;
use Somethingwithproof\Pfs\LustreBackend;
use Somethingwithproof\Pfs\ProcRunner;
use Somethingwithproof\Pfs\Tests\Scratch;

require_once dirname(__DIR__) . '/support/Scratch.php';

/*
 * Runs the shipped node/pfs-read.sh against a fixture tree, with only its
 * three root paths rewritten, and parses the answer with the real backend.
 * No Lustre is needed.
 */

beforeEach(function () {
	$this->scratch = new Scratch();
	$this->sys     = $this->scratch->dir . '/sys';
	$this->proc    = $this->scratch->dir . '/proc';
	$this->debug   = $this->scratch->dir . '/debug';

	$s = $this->scratch;
	$s->file('sys/version', "2.17.0\n");
	$s->file('sys/osd-ldiskfs/scratch-OST0000/kbytestotal', "1000000\n");
	$s->file('sys/osd-ldiskfs/scratch-OST0000/kbytesfree', "400000\n");
	$s->file('sys/obdfilter/scratch-OST0000/degraded', "0\n");
	$s->file('sys/obdfilter/scratch-OST0000/readonly', "0\n");
	$s->file('debug/obdfilter/scratch-OST0000/stats', "snapshot_time 1731600000.000000001 secs.nsecs\nstart_time 1731000000.000000001 secs.nsecs\nread_bytes 3 samples [bytes] 1 4096 9000\n");
	$s->file('debug/obdfilter/scratch-OST0000/recovery_status', "status: COMPLETE\n");
	$s->file('proc/mdt/scratch-MDT0000/md_stats', str_repeat('x', 200000));
	$s->file('sys/obdfilter/scratch-OST0000/evict_client', "do-not-read\n");
	$s->file('outside', "secret\n");
	symlink($this->scratch->dir . '/outside', $this->sys . '/osd-ldiskfs/scratch-OST0000/kbytesavail');
	$s->file('sys/osd-ldiskfs/scratch-OST0000/filesfree', "no newline");

	$script = (string) file_get_contents(dirname(__DIR__, 2) . '/node/pfs-read.sh');
	$script = (string) preg_replace(['/^SYS_ROOT=.*$/m', '/^PROC_ROOT=.*$/m', '/^DEBUG_ROOT=.*$/m'], ['SYS_ROOT=' . $this->sys, 'PROC_ROOT=' . $this->proc, 'DEBUG_ROOT=' . $this->debug], $script);

	$this->script = $s->file('pfs-read.sh', $script, 0700);
});

afterEach(function () {
	$this->scratch->remove();
});

function pfs_run_script(string $script, array $args = [], array $env = ['PATH' => '/usr/bin:/bin']): \Somethingwithproof\Pfs\ProcessResult {
	return (new ProcRunner($env))->runAll([1 => array_merge(['/bin/sh', $script], $args)], 1, 60.0, 16 * 1024 * 1024, microtime(true) + 120)[1];
}

it('prints only allowlisted regular files, framed for the parser', function () {
	$run = pfs_run_script($this->script);

	expect($run->exitCode)->toBe(0)
		->and($run->stdout)->toStartWith("#pfs-read 1\n")
		->and($run->stdout)->toEndWith("#pfs-read end\n")
		->and($run->stdout)->not->toContain('secret')
		->and($run->stdout)->not->toContain('do-not-read')
		->and($run->stdout)->not->toContain('evict_client');

	$report = (new LustreBackend())->parse($run->stdout);
	$ost    = $report->targets['scratch-OST0000'];

	expect($report->usable())->toBeTrue()
		->and($report->unexpectedSections)->toBe(0)
		->and($report->version)->toBe('2.17.0')
		->and($ost->values['kbytes_total'])->toBe(1000000.0)
		->and($ost->values['kbytes_avail'])->toBeNull()
		->and($ost->values['read_bytes'])->toBe(9000.0)
		->and($ost->values['files_free'])->toBeNull()
		->and($ost->recovery)->toBe('COMPLETE');
});

it('marks an oversized file truncated so its values stay unknown', function () {
	$run = pfs_run_script($this->script);

	expect(substr_count($run->stdout, '== mdt/scratch-MDT0000/md_stats'))->toBe(1)
		->and($run->stdout)->toContain(str_repeat('x', 65536) . "\n!! truncated\n")
		->and($run->stdout)->not->toContain(str_repeat('x', 65537));

	$report = (new LustreBackend())->parse($run->stdout);

	expect($report->partial)->toBeTrue()
		->and($report->targets['scratch-MDT0000']->values['md_open'])->toBeNull();
});

it('stops at the total limit and says so', function () {
	for ($i = 1; $i <= 70; $i++) {
		$this->scratch->file(sprintf('debug/obdfilter/scratch-OST%04x/stats', $i), str_repeat('y', 65536));
	}

	$run = pfs_run_script($this->script);

	expect($run->stdout)->toContain("!! total-limit\n#pfs-read end\n")
		->and(strlen($run->stdout))->toBeLessThan(4194304 + 70000)
		->and((new LustreBackend())->parse($run->stdout)->partial)->toBeTrue();
});

it('refuses arguments and ignores the command the client asked for', function () {
	$refused = pfs_run_script($this->script, ['cat', '/etc/shadow']);
	$asked   = pfs_run_script($this->script, [], ['PATH' => '/usr/bin:/bin', 'SSH_ORIGINAL_COMMAND' => 'cat /etc/passwd']);

	expect($refused->exitCode)->toBe(64)
		->and($refused->stdout)->toBe('')
		->and($asked->exitCode)->toBe(0)
		->and($asked->stdout)->not->toContain('root:')
		->and($asked->stdout)->toStartWith("#pfs-read 1\n");
});

it('ships the script with the same allowlist roots the documentation names', function () {
	$script = (string) file_get_contents(dirname(__DIR__, 2) . '/node/pfs-read.sh');

	expect($script)->toContain("SYS_ROOT=/sys/fs/lustre\n")
		->and($script)->toContain("PROC_ROOT=/proc/fs/lustre\n")
		->and($script)->toContain("DEBUG_ROOT=/sys/kernel/debug/lustre\n")
		->and($script)->not->toContain('SSH_ORIGINAL_COMMAND"')
		->and($script)->not->toMatch('/\beval\b/');
});

it('runs the GPFS node wrapper against mock read-only binaries and parses with GpfsBackend', function () {
	$s = $this->scratch;
	$mmdiag = $s->file('bin/mmdiag', "#!/bin/sh\necho 'GPFS version 5.2.1.0'\n", 0755);
	$mmpmon = $s->file('bin/mmpmon', "#!/bin/sh\nread -r cmd\nif [ \"\$cmd\" = 'fs_io_s' ]; then\n  echo '_fs_io_s_ _n_ 10.20.0.10 _nn_ nsd01 _rc_ 0 _t_ 1760000000 _tu_ 1 _cl_ prod _fs_ gpfs01 _d_ 4 _br_ 4096 _bw_ 2048 _oc_ 10 _cc_ 9 _rdc_ 4 _wc_ 2 _dir_ 1 _iu_ 3'\nelif [ \"\$cmd\" = 'io_s' ]; then\n  echo '_io_s_ _n_ 10.20.0.10 _nn_ nsd01 _rc_ 0 _t_ 1760000000 _tu_ 2 _br_ 8192 _bw_ 4096 _oc_ 20 _cc_ 18 _rdc_ 8 _wc_ 4 _dir_ 2 _iu_ 6'\nfi\n", 0755);
	$mmdf   = $s->file('bin/mmdf', "#!/bin/sh\necho 'mmdf:inode:HEADER:version:reserved:reserved:usedInodes:freeInodes:allocatedInodes:maxInodes'\necho 'mmdf:inode:0:1:::1000:9000:10000:10000'\necho 'mmdf:poolTotal:HEADER:version:reserved:reserved:poolName:poolSize:freeBlocks'\necho 'mmdf:poolTotal:0:1:::system:200000:120000'\necho 'mmdf:poolTotal:0:1:::data:1000000:250000'\n", 0755);

	$raw = (string) file_get_contents(dirname(__DIR__, 2) . '/node/pfs-read-gpfs.sh');
	$mod = (string) preg_replace(
		['/^MMPMON_BIN=.*$/m', '/^MMDF_BIN=.*$/m', '/^MMDIAG_BIN=.*$/m', '/^GPFS_FILESYSTEMS=.*$/m'],
		['MMPMON_BIN=' . $mmpmon, 'MMDF_BIN=' . $mmdf, 'MMDIAG_BIN=' . $mmdiag, 'GPFS_FILESYSTEMS="gpfs01"'],
		$raw,
	);
	$wrapper = $s->file('pfs-read-gpfs.sh', $mod, 0700);

	$run = pfs_run_script($wrapper);
	expect($run->exitCode)->toBe(0)
		->and($run->stdout)->toStartWith("#pfs-gpfs 1\n")
		->and($run->stdout)->toEndWith("#pfs-gpfs end\n");

	$report = (new GpfsBackend())->parse($run->stdout);
	expect($report->usable())->toBeTrue()
		->and($report->version)->toBe('5.2.1.0')
		->and($report->targets)->toHaveKeys(['gpfs01-MDT0000', 'gpfs01-OST0000'])
		->and($report->targets['gpfs01-OST0000']->values['kbytes_total'])->toBe(1000000.0)
		->and($report->targets['gpfs01-MDT0000']->values['files_total'])->toBe(10000.0)
		->and($report->nodeIo)->not->toBeNull()
		->and($report->nodeIo->forFilesystem('gpfs01')['read_bytes'])->toBe(4096.0)
		->and($report->nodeIo->nodeTotals['read_bytes'])->toBe(8192.0);

	// A failed command is a partial answer, never an empty complete one:
	// a complete answer without a known target marks it missing.
	$s->file('bin/broken', "#!/bin/sh\nexit 1\n", 0755);

	foreach (['MMDF_BIN' => $mmdf, 'MMPMON_BIN' => $mmpmon] as $name => $path) {
		$broken = $s->file('pfs-read-gpfs-broken.sh', str_replace("$name=$path", $name . '=' . dirname($path) . '/broken', $mod), 0700);
		$failed = (new GpfsBackend())->parse(pfs_run_script($broken)->stdout);
		expect($failed->usable())->toBeTrue()
			->and($failed->partial)->toBeTrue("a failed $name is reported as partial")
			->and(count($failed->targets))->toBe($name === 'MMDF_BIN' ? 0 : 2);
	}

	$listing = (string) preg_replace(['/^MMLSFS_BIN=.*$/m', '/^GPFS_FILESYSTEMS=.*$/m'], ['MMLSFS_BIN=' . dirname($mmdf) . '/broken', 'GPFS_FILESYSTEMS=""'], $mod);
	$failed  = (new GpfsBackend())->parse(pfs_run_script($s->file('pfs-read-gpfs-list.sh', $listing, 0700))->stdout);
	expect($report->partial)->toBeFalse()
		->and($failed->partial)->toBeTrue('a failed filesystem listing is reported as partial');

	// One filesystem's failure does not cost the others their capacity, and
	// what the failed command printed is not used.
	$s->file('bin/mmdf-one', "#!/bin/sh\n$mmdf \"\$@\" | sed \"s/gpfs01/\$1/g\"\n[ \"\$1\" != gpfs02 ]\n", 0755);
	$two  = str_replace(['MMDF_BIN=' . $mmdf, 'GPFS_FILESYSTEMS="gpfs01"'], ['MMDF_BIN=' . dirname($mmdf) . '/mmdf-one', 'GPFS_FILESYSTEMS="gpfs02 gpfs01"'], $mod);
	$some = (new GpfsBackend())->parse(pfs_run_script($s->file('pfs-read-gpfs-two.sh', $two, 0700))->stdout);
	expect($some->partial)->toBeTrue()
		->and(array_keys($some->targets))->toEqualCanonicalizing(['gpfs01-MDT0000', 'gpfs01-OST0000']);

	// Output cut at the limit is marked even when a failure's marker was in
	// it: its last row may hold half a number.
	$s->file('bin/mmdf-one', "#!/bin/sh\n[ \"\$1\" != gpfs02 ] || exit 1\n$mmdf \"\$@\"\ni=0\nwhile [ \$i -lt 1800 ]; do i=\$((i + 1)); echo \"mmdf:poolTotal:0:1:::pool\$i:900000000:100000000\"; done\n", 0755);
	$cut = pfs_run_script($s->file('pfs-read-gpfs-cut.sh', $two, 0700))->stdout;
	expect($cut)->toContain("\n!! truncated\n")
		->and((new GpfsBackend())->parse($cut)->partial)->toBeTrue()
		->and((new GpfsBackend())->parse($cut)->targets)->toBe([]);

	// Refuses arguments and ignores SSH_ORIGINAL_COMMAND.
	expect(pfs_run_script($wrapper, ['reset'])->exitCode)->toBe(64)
		->and(pfs_run_script($wrapper, [], ['PATH' => '/usr/bin:/bin', 'SSH_ORIGINAL_COMMAND' => 'id'])->stdout)->toStartWith("#pfs-gpfs 1\n")
		->and($raw)->not->toMatch('/\beval\b/');
});

it('runs the BeeGFS node wrapper against mock read-only binaries and parses with BeegfsBackend', function () {
	$s = $this->scratch;
	$beegfs = $s->file('bin/beegfs', "#!/bin/sh\nif [ \"\$1\" = '--version' ]; then\n  echo 'beegfs 8.1.0'\nelif [ \"\$3\" = '--node-type=storage' ]; then\n  echo 'target fs=beegfs1 id=101 reachability=online consistency=GOOD disk_space_total=104857600 disk_space_free=52428800 inodes_total=10000 inodes_free=8000'\nelif [ \"\$3\" = '--node-type=meta' ]; then\n  echo 'target fs=beegfs1 id=1 reachability=online consistency=GOOD disk_space_total=10485760 disk_space_free=5242880 inodes_total=50000 inodes_free=40000'\nfi\n", 0755);

	$raw = (string) file_get_contents(dirname(__DIR__, 2) . '/node/pfs-read-beegfs.sh');
	$mod = (string) preg_replace(
		['/^BEEGFS_BIN=.*$/m', '/^BEEGFS_FS_NAME=.*$/m'],
		['BEEGFS_BIN=' . $beegfs, 'BEEGFS_FS_NAME=beegfs1'],
		$raw,
	);
	$wrapper = $s->file('pfs-read-beegfs.sh', $mod, 0700);

	$run = pfs_run_script($wrapper);
	expect($run->exitCode)->toBe(0)
		->and($run->stdout)->toStartWith("#pfs-beegfs 1\n")
		->and($run->stdout)->toEndWith("#pfs-beegfs end\n");

	$report = (new BeegfsBackend())->parse($run->stdout);
	expect($report->usable())->toBeTrue()
		->and($report->version)->toBe('8.1.0')
		->and($report->targets)->toHaveKeys(['beegfs1-MDT0001', 'beegfs1-OST0065'])
		->and($report->targets['beegfs1-OST0065']->values['kbytes_total'])->toBe(102400.0);

	// Refuses arguments and ignores SSH_ORIGINAL_COMMAND.
	expect(pfs_run_script($wrapper, ['--delete'])->exitCode)->toBe(64)
		->and(pfs_run_script($wrapper, [], ['PATH' => '/usr/bin:/bin', 'SSH_ORIGINAL_COMMAND' => 'id'])->stdout)->toStartWith("#pfs-beegfs 1\n")
		->and($raw)->not->toMatch('/\beval\b/');
});

it('resolves relative input file paths from the caller working directory in cli/pfs.php', function () {
	$s    = $this->scratch;
	$root = $s->dir . '/cacti';
	$work = $s->dir . '/operator-cwd';
	mkdir($work, 0700, true);

	$s->file('cacti/include/cli_check.php', "<?php\n\$config = array('base_path' => " . var_export($root, true) . ");\n");
	$s->file('cacti/plugins/pfs/setup.php', "<?php\nrequire_once " . var_export(dirname(__DIR__) . '/bootstrap-unit.php', true) . ";\n");
	$s->file('cacti/plugins/pfs/cli/pfs.php', (string) file_get_contents(dirname(__DIR__, 2) . '/cli/pfs.php'), 0755);
	$s->file('operator-cwd/desired.yaml', "schema_version: 1\nplugin: pfs\nsettings:\n  pfs_concurrency: 8\nfilesystems: []\nnetworks: []\n");

	$cmd = [PHP_BINARY, $root . '/plugins/pfs/cli/pfs.php', 'validate', 'desired.yaml'];
	$spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
	$proc = proc_open($cmd, $spec, $pipes, $work);
	expect(is_resource($proc))->toBeTrue();
	fclose($pipes[0]);
	$stdout = (string) stream_get_contents($pipes[1]);
	$stderr = (string) stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$code = proc_close($proc);

	expect($code)->toBe(0, $stderr)
		->and(trim($stdout))->toBe('VALID');
});

it('marks a failed BeeGFS inventory query as partial instead of confirming an empty inventory', function (string $tool) {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/node/pfs-read-beegfs.sh');
	$missing = $this->scratch->dir . '/not-installed';
	$command = $this->scratch->file('beegfs-test', <<<'SH'
#!/bin/sh
case "$*" in
	--version) echo '8.1.0' ;;
	*storage*) echo 'target fs=beegfs id=1'; exit 2 ;;
esac
SH
	, 0700);
	$source = str_replace(
		['BEEGFS_BIN=/usr/bin/beegfs', 'BEEGFS_CTL_BIN=/usr/bin/beegfs-ctl'],
		['BEEGFS_BIN=' . ($tool === 'beegfs' ? $command : $missing), 'BEEGFS_CTL_BIN=' . ($tool === 'beegfs-ctl' ? $command : $missing)],
		$source
	);
	$script = $this->scratch->file('read-beegfs.sh', $source, 0700);
	$run = pfs_run_script($script);
	$report = (new \Somethingwithproof\Pfs\BeegfsBackend())->parse($run->stdout);

	expect($run->exitCode)->toBe(0)->and($report->partial)->toBeTrue()->and($report->targets)->toBe([]);
	unlink($command);
	expect(pfs_run_script($script)->exitCode)->not->toBe(0);
})->with(['beegfs', 'beegfs-ctl']);
