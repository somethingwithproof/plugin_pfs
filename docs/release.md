# Release process

How a version of the plugin is cut. No release has been made; 0.1.0 is prepared but not tagged.

## Versioning

- [Semantic Versioning](https://semver.org/spec/v2.0.0.html). Phase 1 is 0.1.0. Until 1.0.0, a minor version may change the schema or templates; the upgrade path handles both.
- `INFO` carries the version of the next release. `plugin_pfs_version()` reads it, and Cacti shows it on the Plugins page.
- [CHANGELOG.md](../CHANGELOG.md) follows Keep a Changelog. Each release section is dated when it is tagged; until then it reads "Unreleased".

## Archive layout

The release archive unpacks to a directory named `pfs`, which is what Cacti expects under `plugins/`:

```
pfs/
  INFO  LICENSE  LICENSES/  README.md  CHANGELOG.md  SECURITY.md  CONTRIBUTING.md  CODE_OF_CONDUCT.md  REUSE.toml
  setup.php  index.php  pfs.php  pfs_admin.php  pfs_health.php  pfs_operator.php  poller_pfs.php
  cli/  include/  lib/  scripts/  resource/script_server/  schema/  templates/  locales/  node/  docs/
```

The archive excludes the test suite and CI workflows through `export-ignore` in `.gitattributes`. The translation checker ships in `locales/`.

## Steps

1. On a branch, set the version in `INFO`, date the CHANGELOG section, and regenerate `locales/po/cacti.pot` with `sh locales/build_gettext.sh`. Do this on every version change, not only when strings change: the template's `Project-Id-Version` header carries the version from `INFO`, so `sh locales/build_gettext.sh --check` in CI fails until it is regenerated.
2. Merge after CI passes on every matrix entry. CI's `end-to-end` job runs the device flow, target churn, backup and restore, the Thold and Maint replay, and failure qualification on Cacti 1.2.31 and the 1.2.x branch with PHP 8.2. Two runs stay manual: the RRD permission scenario of the failure run, which needs root (CI skips it), and the scale harness (`tests/bin/scale-replay.sh`), which takes several minutes at 2,000 targets. Run both in a disposable container and attach the output to the release pull request.
3. Tag the merge commit with a signed tag, `git tag -s v<version> -m "plugin_pfs <version>"`.
4. Build the archive from the tag. On the build host, check the extracted files with GNU gettext, Python 3.9 or later and REUSE. Set `version` to the tagged version without the `v` prefix.

   ```sh
   version=0.1.0
   git archive --format=tar.gz --prefix=pfs/ -o "pfs-$version.tar.gz" "v$version"
   stage=$(mktemp -d)
   tar -xzf "pfs-$version.tar.gz" -C "$stage"
   (cd "$stage/pfs" && test ! -e tests && sh locales/build_gettext.sh --check && reuse lint)
   ```

5. Publish the archive and its SHA-256 on the GitHub release for the tag, with the CHANGELOG section as the notes.

A GitHub source download unpacks as `plugin_pfs-<version>/` and must be renamed to `pfs`; the operator guide says so.

## Verify a clean install

Ask an operator who did not prepare the archive to follow the [install guide](operator-guide.md#install) on a disposable Cacti instance. Record the archive checksum, Cacti and PHP versions, and whether the node data came from fixtures or a live filesystem.

1. Check **Parallel Filesystem Health** for a recent successful read and any template or data query warnings. On the filesystem device, confirm both **Parallel Filesystem OSTs** and **Parallel Filesystem MDTs** are attached.
2. From the Cacti root, run these cache checks as the poller user. Replace `42` with the Cacti device ID.

   ```sh
   device_id=42
   php plugins/pfs/scripts/ss_pfs_targets.php "$device_id" ost index
   php plugins/pfs/scripts/ss_pfs_targets.php "$device_id" mdt index
   php plugins/pfs/scripts/ss_pfs_summary.php "$device_id"
   ```

3. Compare the returned names with the registry. Missing targets keep their indexes. Ignored targets drop out. With fresh Lustre readings, check `targets_total` against the combined index count and `age` against the seconds since the oldest contributing observation. If the scripts list a target that Cacti misses, check the [data query files](operator-guide.md#data-query-files).
4. Verify the five overview graphs for fill, imbalance, capacity, throughput and metadata operations. In **New Graphs**, select one indexed OST and create **Parallel Filesystem OST Throughput**. Compare two consecutive successful polls. A counter reset or a missed reading can produce a gap. See [graph and value rules](operator-guide.md#what-the-graphs-and-values-mean) before interpreting `U` as an outage.
