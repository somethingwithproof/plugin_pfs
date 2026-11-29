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
# Fixed, argument-free node read wrapper for BeeGFS (7.4 and 8.x), run as the
# forced command of the reader's SSH key:
#
#   restrict,command="/usr/local/libexec/pfs-read-beegfs.sh" ssh-ed25519 AAAA... cacti-pfs
#
# Emits protocol 1 (#pfs-beegfs 1 ... #pfs-beegfs end) parsed by
# lib/BeegfsBackend.php. Takes no arguments, ignores SSH_ORIGINAL_COMMAND,
# runs only read-only target/version queries (or reads a root-owned local
# snapshot file), and bounds output size.

BEEGFS_BIN=/usr/bin/beegfs
BEEGFS_CTL_BIN=/usr/bin/beegfs-ctl
BEEGFS_CFG_FILE=/etc/beegfs/beegfs-client.conf
# Registered plugin_pfs filesystem name (1-8 chars: [A-Za-z0-9_-]).
BEEGFS_FS_NAME=beegfs
# Optional root-owned pre-framed snapshot file (regular file, never symlink).
SNAPSHOT_FILE=""
MAX_SECTION=65536
MAX_TOTAL=4194304

[ "$#" -eq 0 ] || { echo "pfs-read-beegfs: no arguments accepted" >&2; exit 64; }

PATH=/usr/bin:/bin
export PATH
LC_ALL=C
export LC_ALL
umask 077

case $BEEGFS_FS_NAME in
	'' | -* | *[!A-Za-z0-9_-]*)
		echo "pfs-read-beegfs: invalid BEEGFS_FS_NAME" >&2
		exit 64
		;;
esac
[ "${#BEEGFS_FS_NAME}" -le 8 ] || { echo "pfs-read-beegfs: invalid BEEGFS_FS_NAME" >&2; exit 64; }

total=0
limit_hit=0

emit_bounded() {
	sec_name=$1
	sec_rc=$2
	sec_data=$3

	if [ "$limit_hit" -ne 0 ]; then
		return 0
	fi

	if [ "$total" -ge "$MAX_TOTAL" ]; then
		printf '!! total-limit\n'
		limit_hit=1
		return 0
	fi

	cut=0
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

normalize_targets() {
	awk -v fs="$BEEGFS_FS_NAME" '
		$0 ~ /^target / { print $0; next }
		/^[[:space:]]*[0-9]+[[:space:]]+/ {
			id = $1
			reach = ""
			cons = ""
			tot = ""
			free = ""
			itot = ""
			ifree = ""
			for (i = 2; i <= NF; i++) {
				tok = $i
				ltok = tolower(tok)
				utok = toupper(tok)
				if (ltok == "online" || ltok == "probably-offline" || ltok == "offline") reach = ltok
				else if (utok == "GOOD" || utok == "NEEDS_RESYNC" || utok == "BAD") cons = utok
				else if (tok ~ /^disk_space_total=[0-9]+$/) tot = substr(tok, 18)
				else if (tok ~ /^disk_space_free=[0-9]+$/) free = substr(tok, 17)
				else if (tok ~ /^inodes_total=[0-9]+$/) itot = substr(tok, 14)
				else if (tok ~ /^inodes_free=[0-9]+$/) ifree = substr(tok, 13)
			}
			line = "target fs=" fs " id=" id
			if (reach != "") line = line " reachability=" reach
			if (cons != "") line = line " consistency=" cons
			if (tot != "") line = line " disk_space_total=" tot
			if (free != "") line = line " disk_space_free=" free
			if (itot != "") line = line " inodes_total=" itot
			if (ifree != "") line = line " inodes_free=" ifree
			print line
		}
	'
}

if [ -n "$SNAPSHOT_FILE" ]; then
	if [ -f "$SNAPSHOT_FILE" ] && [ ! -L "$SNAPSHOT_FILE" ]; then
		head -c "$MAX_TOTAL" "$SNAPSHOT_FILE" 2>/dev/null
		exit 0
	fi
	printf '#pfs-beegfs 1\n!! read-failed\n#pfs-beegfs end\n'
	exit 0
fi

printf '#pfs-beegfs 1\n'

if [ -x "$BEEGFS_BIN" ]; then
	raw=$(
		"$BEEGFS_BIN" --version 2>/dev/null | awk '
			{
				for (i = 1; i <= NF; i++) {
					if ($i ~ /^[0-9]+\.[0-9][0-9A-Za-z._-]*$/) {
						print "beegfs: " $i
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

	raw=$(
		"$BEEGFS_BIN" target list --node-type=storage --state --capacity 2>/dev/null | normalize_targets | head -c "$((MAX_SECTION + 1))"
		printf 'x%s' "$?"
	)
	rc=${raw##*x}
	body=${raw%x*}
	if [ -n "$body" ] || [ "$rc" -ne 0 ]; then
		emit_bounded storage_targets "$rc" "$body"
	fi

	raw=$(
		"$BEEGFS_BIN" target list --node-type=meta --state --capacity 2>/dev/null | normalize_targets | head -c "$((MAX_SECTION + 1))"
		printf 'x%s' "$?"
	)
	rc=${raw##*x}
	body=${raw%x*}
	if [ -n "$body" ] || [ "$rc" -ne 0 ]; then
		emit_bounded meta_targets "$rc" "$body"
	fi
elif [ -x "$BEEGFS_CTL_BIN" ]; then
	raw=$(
		"$BEEGFS_CTL_BIN" --version 2>/dev/null | awk '
			{
				for (i = 1; i <= NF; i++) {
					if ($i ~ /^[0-9]+\.[0-9][0-9A-Za-z._-]*$/) {
						print "beegfs: " $i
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

	raw=$(
		"$BEEGFS_CTL_BIN" --cfgFile="$BEEGFS_CFG_FILE" --listtargets --nodetype=storage --spaceinfo --state 2>/dev/null | normalize_targets | head -c "$((MAX_SECTION + 1))"
		printf 'x%s' "$?"
	)
	rc=${raw##*x}
	body=${raw%x*}
	if [ -n "$body" ] || [ "$rc" -ne 0 ]; then
		emit_bounded storage_targets "$rc" "$body"
	fi

	raw=$(
		"$BEEGFS_CTL_BIN" --cfgFile="$BEEGFS_CFG_FILE" --listtargets --nodetype=meta --spaceinfo --state 2>/dev/null | normalize_targets | head -c "$((MAX_SECTION + 1))"
		printf 'x%s' "$?"
	)
	rc=${raw##*x}
	body=${raw%x*}
	if [ -n "$body" ] || [ "$rc" -ne 0 ]; then
		emit_bounded meta_targets "$rc" "$body"
	fi
fi

printf '#pfs-beegfs end\n'
