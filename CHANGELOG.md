# Changelog

All notable changes are recorded here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html). The version in `INFO` is the version of the next release; a release is a signed tag of that version (see [docs/release.md](docs/release.md)).

## [0.1.0] - Unreleased

Phase 1, Lustre observation. Not released: pilots on real filesystems, the external security review, and live scale measurements are still open.

### Added

- The main server can [request inventory and health from one collector](docs/collector-reports.md) with `php plugins/pfs/cli/pfs.php collector --poller=2`. The command reports stale data when it cannot verify the response or reader time.

- Parallel Filesystem Operator realm and Operations page with current observations and personal acknowledgments. Existing administrators inherit Operator access; operators inherit monitoring access without configuration rights.

- Plugin install, upgrade, and uninstall through Cacti's plugin API, with a refusal on PHP below 8.2 that leaves Cacti working (milestone 2).
- Registry of filesystems, nodes, and the networks each poller may reach; a background reader per poller that reads Lustre servers over SSH through a fixed forced-command script, `node/pfs-read.sh` (milestone 2).
- A cache of target inventory, condition, capacity, and counters with their freshness, and a health page (milestone 2).
- One Cacti device per filesystem with OST and MDT script server data queries, device, data, and graph templates, five overview graphs, and per-target graphs on demand; counters as DERIVE data sources that read unknown across a reset (milestone 3).
- A per-filesystem summary data source for Thold: fill and imbalance, target counts, capacity totals, filesystem throughput and metadata counters, and data age (milestones 3 and 4).
- Summary rate gauges, `read_bytes_rate`, `write_bytes_rate`, and `md_ops_rate`, computed by the reader so Thold can alert on rates without a counter data source ([ADR 0012 amendment](docs/decisions/0012-thold-rate-alerts-high-thresholds-only.md#amendment-2026-11-15)).
- An uninstall setting, off by default, that deletes the devices the plugin created, with their graphs and data sources, through Cacti's device delete; mapped existing devices always stay. The devices the plugin created are recorded one row each in `plugin_pfs_created_devices`, which outlives an uninstall that drops the other tables while it lists a device still in Cacti (REQ-LIFE-005, [#31](https://github.com/somethingwithproof/plugin_pfs/issues/31)).
- Device permissions on every page and admin action, and a `graph_buttons` link from a device's graphs to its filesystem view (milestone 3).
- End-to-end tests with unchanged Thold and Maint releases, target churn and reindex, backup and restore, failure scenarios, and a scale harness (milestone 4).
- Operator guide, alerting guide, release process, security self-review, and pilot plan (milestone 4).

### Changed

- An absent counter line counts as zero in the filesystem sums for a target that is present, in service, and reported its other values in the same read; the per-target value stays unknown ([ADR 0013](docs/decisions/0013-absent-counter-lines-count-as-zero-in-sums.md)).

### Fixed

- Synchronizing a remote data collector now creates the tables its reader writes, and adds the columns of later versions without losing readings. Before, only the settings tables were created, so a new collector's reader could not store anything (REQ-REMOTE-004, [#58](https://github.com/somethingwithproof/plugin_pfs/issues/58)).
- A target with several status flags set, for example degraded and not accepting new objects, shows all of them on the targets page and in the `status_flags` of the most imbalanced targets. Before, only the worst was shown. The page names Lustre flags the node did not report as unknown, and `unknown_flags` lists them. The page also shows targets with no free space or inodes. This adds a column to `plugin_pfs_target` (schema version 5) (REQ-CAP-005, [#44](https://github.com/somethingwithproof/plugin_pfs/issues/44)).
- `node/pfs-read-gpfs.sh` marks `mmdf` output as cut when it passes the size limit and one filesystem also failed. Before, a half-read last row could be stored as a capacity. Copy the new script to each Storage Scale node.
- A deadlock or a lost connection no longer leaves part of a collection run stored on MariaDB 10.6, and no longer loses the next write.
- The reader stores its results on MySQL. It asked the server a question only MariaDB answers, took the refusal for a lost transaction, and discarded every filesystem's results. Cacti 1.2.31 cannot commit a transaction on MySQL, so MySQL needs a later Cacti release.
- A failed `mmdf`, `mmpmon` or `mmlsfs` command now makes the Storage Scale read partial. Before, the answer looked complete and empty, so known targets were marked missing. Copy the new `node/pfs-read-gpfs.sh` to each Storage Scale node.
- A filesystem now holds at most 10,000 targets, and one node supplies at most 5,000 of them. When a node reports more new targets than fit, none of them is added, its known targets still update, and the health page says why. At a limit, a node's new targets replace its own missing targets that nobody reviewed, and those of other nodes after a week, or at once when that node was deleted, disabled, or moved. The list of targets awaiting review now has pages.
- Cacti's `remote_agent` hook now returns JSON for `pfs_inventory` and `pfs_health` on the local collector. Online collectors now read their local PFS tables even when Cacti defaults to the main database.
- Health reports and Doctor now warn when missing target readings leave capacity unknown on an active filesystem. Unknown capacity does not count as measured imbalance.
- The Throughput and Metadata Operations graphs now show a gap when any contributing counter is overdue, even if another node reported fresh capacity.
- After a collector clock correction, the reader retries nodes whose last attempt is more than one polling interval in the future.
- The Fill graph now includes current inode use even when a target cannot report byte capacity. Inode-only reads report missing byte capacity and preserve the age of the last byte reading.
- The imbalance report no longer flags exhausted space or inodes just because fill rounded up to 100%. A present target can also report an explicit out-of-space condition.
- The summary keeps reporting the age of the last capacity observation when every target disappears, so an outage can still trigger the age threshold.
- Upgrade instructions now call out recreating the Throughput and Metadata graphs to add the rate gauges, and preserving any needed history first.
- A rate gauge was served from a counter read that was no longer current while the capacity read the summary time comes from still was; each rate now also needs its own counter read to be current.
- Uninstall now clears mappings for remotely soft-deleted devices before it forgets their ownership, and stops if mapping reads or writes fail.
- A target that a complete read left out serves unknown on its per-target data source at once, instead of its last value until that value went stale.
- The Fill graph did not draw `age`, so Cacti stored no value for it and Thold could not threshold it.

### Known issues

- Thold 1.8.2 thresholds on counter data sources (`read_bytes`, `write_bytes`, `md_ops`) are not supported: an unknown counter interval makes Thold's poller hook fail and Cacti disables Thold. Threshold the rate gauges instead ([docs/alerting.md](docs/alerting.md#counters-and-thold-182)).
