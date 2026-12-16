# Check one remote collector

Run this command from the Cacti root on the main server. Replace 2 with the ID of an enabled remote collector.

```sh
php plugins/pfs/cli/pfs.php collector --poller=2
```

Install the same plugin version on both servers and replicate the filesystem registry first. Cacti's `remote_agent` authorizes callers by address. Require HTTPS and a restricted network between pollers. Enable Force HTTPS in Cacti. The command accepts a collector ID from 2 through 65535 and uses Cacti's registered destination and relative paths for `pfs_inventory` and `pfs_health`.

## Read the result

The command reads existing PFS data. It does not run the reader or change assignments.

| Exit | Result | Operator action |
|---|---|---|
| 0 | JSON with `retrieval` set to `received` | Check each filesystem's `severity` for imbalance and `nodes_failed` for node failures. A delivered report can include critical readings. |
| 1 | JSON with `retrieval` set to `stale` and an empty filesystem list | Check connectivity, collector status, clocks, plugin versions, registry replication and reader logs. Treat the result as unknown. |
| 2 | Usage on standard error | Supply exactly one `--poller=ID` argument. |

The command checks both lists against the main server's assignments. A missing, duplicate or unexpected filesystem invalidates the pair. An older collector that omits `last_completed` also gives a stale result.

`checked_at` is the report time in UTC. `last_completed` is the Unix timestamp when the most recent reader run that finished its node list started. For each enabled filesystem the main server compares those times with its clock using the expected interval. Reader age through 1.5 intervals is current and through three intervals is delayed. A missing run, an older reading or a clock more than one interval ahead makes the result stale.

## Verify in staging

1. Assign a test filesystem to the collector. After replication and a completed reader cycle, check its ID and `reader_freshness` in the output.
2. Repeat before the next reader cycle. The report time should advance while the reader time stays the same.
3. With the staging collector offline, rerun the command and check for exit 1 and an empty list. Restore the collector and check again after the next reader cycle.
