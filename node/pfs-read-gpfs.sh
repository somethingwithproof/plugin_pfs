#!/bin/sh
# SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
# SPDX-License-Identifier: GPL-2.0-or-later
#
# This file is part of plugin_pfs, a plugin for Cacti.
# https://github.com/somethingwithproof/plugin_pfs
#
# This program is free software; you can redistribute it and/or modify it
# under the terms of the GNU General Public License as published by the Free
# Software Foundation; either version 2 of the License, or (at your option)
# any later version.
#
# This program is distributed in the hope that it will be useful, but WITHOUT
# ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
# FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
# more details.
#
# Fixed, argument-free node read wrapper for IBM Storage Scale (GPFS), run as
# the forced command of the reader's SSH key:
#
#   restrict,command="/usr/local/libexec/pfs-read-gpfs.sh" ssh-ed25519 AAAA... cacti-pfs
#
# Emits protocol 1 (#pfs-gpfs 1 ... #pfs-gpfs end) parsed by lib/GpfsBackend.php.
# Takes no arguments, ignores SSH_ORIGINAL_COMMAND, executes only read-only
# commands (mmpmon fs_io_s/io_s, never reset or vio_s_reset; optional mmdf on
# a single designated node; optional mmdiag --version), and bounds output size.

MMPMON_BIN=/usr/lpp/mmfs/bin/mmpmon
MMDF_BIN=/usr/lpp/mmfs/bin/mmdf
MMDIAG_BIN=/usr/lpp/mmfs/bin/mmdiag
MMLSFS_BIN=/usr/lpp/mmfs/bin/mmlsfs
# Optional space-separated allowlist of GPFS filesystem names (1-8 chars).
# When empty, filesystems are discovered read-only via mmlsfs all -Y.
GPFS_FILESYSTEMS=""
# Set COLLECT_MMDF=0 on nodes other than the single designated capacity node.
COLLECT_MMDF=1
MAX_SECTION=65536
MAX_TOTAL=4194304

[ "$#" -eq 0 ] || { echo "pfs-read-gpfs: no arguments accepted" >&2; exit 64; }

PATH=/usr/lpp/mmfs/bin:/usr/bin:/bin
export PATH
LC_ALL=C
export LC_ALL
umask 077

total=0
limit_hit=0

valid_fs() {
	case $1 in
		'' | -* | *[!A-Za-z0-9_-]*) return 1 ;;
	esac
	[ "${#1}" -le 8 ]
}

emit_bounded() {
	sec_name=$1
	sec_rc=$2
	sec_data=$3
	cut=${4:-0}

	if [ "$limit_hit" -ne 0 ]; then
		return 0
	fi

	if [ "$total" -ge "$MAX_TOTAL" ]; then
		printf '!! total-limit\n'
		limit_hit=1
		return 0
	fi

	if [ "${#sec_data}" -gt "$MAX_SECTION" ]; then
		sec_data=$(printf '%s' "$sec_data" | head -c "$MAX_SECTION"; printf x)
		sec_data=${sec_data%x}
		cut=1
	fi

	printf '== %s\n' "$sec_name"
	printf '%s' "$sec_data"
	case $sec_data in
		'' | *'
') ;;
		*) printf '\n' ;;
	esac
	[ "$sec_rc" -eq 0 ] || printf '!! read-failed\n'
	[ "$cut" -eq 0 ] || printf '!! truncated\n'
	printf '\n'

	total=$((total + ${#sec_data} + ${#sec_name} + 8))
}

# A pipeline exposes only its last command's exit status, so a failed GPFS
# command is carried in its output, as in pfs-read-beegfs.sh. Without the
# marker its answer reads as complete and empty, and known targets turn missing.
run() {
	"$@" 2>/dev/null || printf '\n!! read-failed\n'
}

collect_mmdf() {
	fs_list=$GPFS_FILESYSTEMS
	if [ -z "$fs_list" ] && [ -x "$MMLSFS_BIN" ]; then
		fs_list=$(run "$MMLSFS_BIN" all -Y | awk -F: '
			$0 == "!! read-failed" { print "!mmlsfs"; next }
			$1 == "mmlsfs" && $3 != "HEADER" && $7 != "" {
				fs = $7
				sub(/^\/dev\//, "", fs)
				if (!seen[fs]++) print fs
			}
		')
	fi

	for fs in $fs_list; do
		if [ "$fs" = '!mmlsfs' ]; then
			printf '!! read-failed\n'
			continue
		fi
		valid_fs "$fs" || continue
		run "$MMDF_BIN" "$fs" -Y | awk -F: -v fs="$fs" '
			BEGIN { ost_idx = 0; mdt_idx = 0; files_total = ""; files_free = ""; rows = "" }
			# A failed command may have stopped in the middle of a number.
			$0 == "!! read-failed" { failed = 1; next }
			$0 ~ /^pool / { rows = rows $0 "\n"; next }
			$1 == "mmdf" && $2 == "inode" && $3 == "HEADER" {
				for (i = 1; i <= NF; i++) ino_col[$i] = i
				next
			}
			$1 == "mmdf" && $2 == "inode" && $3 != "HEADER" {
				if (ino_col["maxInodes"] > 0) files_total = $(ino_col["maxInodes"])
				if (ino_col["freeInodes"] > 0) files_free = $(ino_col["freeInodes"])
				next
			}
			$1 == "mmdf" && $2 == "poolTotal" && $3 == "HEADER" {
				for (i = 1; i <= NF; i++) pool_col[$i] = i
				next
			}
			$1 == "mmdf" && $2 == "poolTotal" && $3 != "HEADER" {
				pname = (pool_col["poolName"] > 0) ? $(pool_col["poolName"]) : ""
				kb_tot = (pool_col["poolSize"] > 0) ? $(pool_col["poolSize"]) : ""
				kb_free = (pool_col["freeBlocks"] > 0) ? $(pool_col["freeBlocks"]) : ""
				if (kb_tot !~ /^[0-9]+$/ || kb_free !~ /^[0-9]+$/) next
				ptype = (tolower(pname) == "system") ? "mdt" : "ost"
				idx = (ptype == "mdt") ? mdt_idx++ : ost_idx++
				line = "pool fs=" fs " type=" ptype " index=" idx " kbytes_total=" kb_tot " kbytes_free=" kb_free " kbytes_avail=" kb_free
				if (ptype == "mdt" && files_total ~ /^[0-9]+$/ && files_free ~ /^[0-9]+$/) {
					line = line " files_total=" files_total " files_free=" files_free
				}
				rows = rows line " state=up\n"
			}
			END {
				if (failed) print "!! read-failed"
				else printf "%s", rows
			}
		'
	done
}

printf '#pfs-gpfs 1\n'

if [ -x "$MMDIAG_BIN" ]; then
	raw=$(
		"$MMDIAG_BIN" --version 2>/dev/null | awk '
			/^[0-9][0-9A-Za-z._-]*$/ { print "scale: " $1; exit }
			{
				for (i = 1; i <= NF; i++) {
					if ($i ~ /^[0-9]+\.[0-9][0-9A-Za-z._-]*$/) {
						print "scale: " $i
						exit
					}
				}
			}
		' | head -c "$((MAX_SECTION + 1))"
		printf 'x%s' "$?"
	)
	rc=${raw##*x}
	body=${raw%x*}
	if [ -n "$body" ] || [ "$rc" -ne 0 ]; then
		emit_bounded version "$rc" "$body"
	fi
fi

if [ -x "$MMPMON_BIN" ]; then
	raw=$(
		printf 'fs_io_s\n' | run "$MMPMON_BIN" -p -s | head -c "$((MAX_SECTION + 1))"
		printf 'x%s' "$?"
	)
	rc=${raw##*x}
	body=${raw%x*}
	if [ -n "$body" ] || [ "$rc" -ne 0 ]; then
		emit_bounded mmpmon_fs_io_s "$rc" "$body"
	fi

	raw=$(
		printf 'io_s\n' | run "$MMPMON_BIN" -p -s | head -c "$((MAX_SECTION + 1))"
		printf 'x%s' "$?"
	)
	rc=${raw##*x}
	body=${raw%x*}
	if [ -n "$body" ] || [ "$rc" -ne 0 ]; then
		emit_bounded mmpmon_io_s "$rc" "$body"
	fi
fi

if [ "$COLLECT_MMDF" = "1" ] && [ -x "$MMDF_BIN" ]; then
	raw=$(
		collect_mmdf | head -c "$((MAX_SECTION + 1))"
		printf 'x%s' "$?"
	)
	rc=${raw##*x}
	body=${raw%x*}
	if [ -n "$body" ] || [ "$rc" -ne 0 ]; then
		# The parser drops a whole section that holds the marker, and all
		# filesystems share this one: report the failure beside it.
		case $body in
			*'!! read-failed'*)
				# Without the marker a body that was cut fits the limit.
				[ "${#body}" -gt "$MAX_SECTION" ] && was_cut=1 || was_cut=0
				emit_bounded mmdf "$rc" "$(printf '%s\n' "$body" | grep -v '^!! read-failed$')" "$was_cut"
				emit_bounded mmdf_status 1 ''
				;;
			*) emit_bounded mmdf "$rc" "$body" ;;
		esac
	fi
fi

printf '#pfs-gpfs end\n'
