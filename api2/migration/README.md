# Stage 3B · Transfer PHP quarantine ownership

This is a one-time administrator tool for an **in-place PostgreSQL upgrade**.
It uses the original PHP tables to verify which live channels GuideLink may
eventually recover. It runs separately from the JavaScript plugin. Neither
preview package contains this tool or has write access.

**The preview plugin cannot receive holds.** The target must be the trusted
API 2.2 sync installation with ID `guidelink`, the same numeric
installation ID and the native holds table from
[editor PR #1964](https://github.com/m3ue/m3u-editor/pull/1964).
The [sync build](../README.md#run-an-isolated-sync) requires
[channel revision checks](https://github.com/m3ue/m3u-editor/pull/1976).
Keep transfers on an isolated rehearsal database until release.

The hold export and the [profile and service baseline](../README.md#export-the-private-baseline)
are separate. Capture both while PHP is idle. Transfer holds before enabling
the plugin, then import the baseline once as the playlist owner.

## Before upgrading

Rehearse against a restored copy. For the actual cutover, take a backup, stop
both schedulers and workers, and keep the editor offline throughout. Wait for
all imports, scrubbers and plugin runs to finish. Preserve the PHP GuideLink
tables during the upgrade. An uninstall with data deletion loses the evidence.

Run from the PHP editor root with a private output location outside the web
root and Git. Replace the example IDs with the playlist ID and Sky region.

```sh
umask 077
private=$(mktemp -d)
printf 'Private output directory %s\n' "$private"
php /path/to/api2/migration/export-holds.php 12 7 > "$private/holds.json"
```

The read-only export checks the installed PHP files against their trusted
hashes. It records the installation, user, playlist identity, linked profile,
region, guide, quarantine row IDs, original merge settings, eligibility and
fingerprints. Provider credentials, raw stream IDs and URLs stay behind.
The regular preview baseline lacks the quarantine evidence this tool requires.

## Dry run after upgrading

Leave the trusted production plugin disabled. Use PHP 8.2+ with PDO PostgreSQL
on the administrator machine. Set `PGHOST`, `PGUSER` and `PGDATABASE` for the
upgraded editor and use libpq authentication such as `PGPASSFILE`. Mount the
installed package read-only at its registered path so the tool can verify
its manifest, permissions, entrypoint and code. Transfer the export securely if changing hosts. Set
`private` to its directory. Keep the export and plan private with file mode 0600.

```sh
umask 077
: "${private:?Set private to the protected directory containing holds.json}"
cd /path/to/api2/migration
review="$private/plan.json"
php transfer-holds.php plan "$private/holds.json" > "$review"
```

This opens a repeatable-read, read-only transaction. Check the identity,
inventory, eligible count, selected channel IDs and every skipped reason.
The tool refuses a changed snapshot. Never edit the export to force a match.

* Only a legacy hold with `original_can_merge = true` on a still-disabled,
  merge-disabled feed can transfer. Its source ID must be unique in the live
  playlist. The fingerprint includes the stream ID even when empty.
* Missing or ambiguous identities, VOD, clones, integration-managed feeds,
  links in either direction and existing native ownership are excluded.
* A manual disable without a legacy row grants no ownership. A legacy row
  records the original setting. PHP cannot prove whether someone later
  chose to keep an already-disabled feed off. Exclude known manual decisions
  using **database channel IDs**, never guide numbers. For example, to
  exclude two rows and produce a replacement plan, run

```sh
review="$private/revised.json"
php transfer-holds.php plan "$private/holds.json" 45 67 > "$review"
```

## Apply once during the maintenance window

Only after reviewing the exact selected IDs, use that plan as the second
file. The plan carries any exclusions. A successful transfer is final for the
installation and playlist, including skipped rows.

```sh
php transfer-holds.php apply "$private/holds.json" "$review"
```

Apply needs permission to lock the relevant tables, insert native ownership
and create the receipt table. It briefly blocks writes across the editor's
affected tables. It refuses an active writer, checks the installed files and
all evidence again under lock, and compares the entire result with the
reviewed plan. It inserts only the approved ownership rows and a durable
`guidelink_hold_transfers` receipt in one transaction. A failure rolls both
back. The receipt survives a plugin state reset. Never delete it to retry
a transfer after a user revokes a hold.

Keep the approved plan as the private record of inserted IDs until sign-off.
Compare its count and digest with the receipt, verify the saved channel flags
and ordered failovers, and run a native preview before resuming automation.
If rollback is needed before any subsequent changes, restore the pre-transfer
backup while offline. After edits have resumed, reconcile current ownership
individually to preserve later user choices.

## Integration tests

Build the sync package from the repository root. With `PGHOST` and `PGUSER`
pointing at a disposable PostgreSQL server, use an empty database named
`guidelink_test`. The tests use a temporary copy of the built manifest and
entrypoint. They leave the synthetic tables in the database for inspection.

```sh
npm --prefix api2 ci --ignore-scripts
npm --prefix api2 test
PGDATABASE=guidelink_test php api2/tests/migration/run.php
```
