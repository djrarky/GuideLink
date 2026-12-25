# GuideLink Preview for m3u-editor 1.x

This is the first read-only migration of existing Sky UK assignments to API 2.1.
The standalone plugin ID is `guidelink-preview`. Keep the PHP plugin on the
production editor. Use a private, isolated copy of the upgraded database that
preserves the original playlist, EPG and feed IDs.

The host needs [plugin API 2.1](https://github.com/m3ue/m3u-editor/pull/1972).
The preview reads the imported guide through `ctx.epgs.channels`, checks playlist
activity and preferences with `ctx.playlists.get`, and requests live channels with
health and ordered failovers through `ctx.channels.list`.
The only action is a manual dry run. API 2.1 requires `queue_jobs` to run that
action. The plugin can read scoped records and its own files. It has no database
or file write permission, network permission, hooks, schedules or native job
dispatch permissions. The editor records the action result in its normal history.

## What the comparison means

1. `SkySource.channelsForRegion` reads an existing parsed TV Channel Lists cache.
   It checks the region and numbered guide, aligns paired UHD slots to the imported
   labels and uses service IDs from validated Sky logo paths. No logo is fetched.
2. Check eligible live feeds against the current lineup, imported guide, managed
   labels and the last successful service bindings. Both the provider fingerprint and the
   digest of the original labels must agree. A channel number alone is insufficient.
3. Keep held feeds out and check the original regional labels. Prefer a verified
   local feed over an unqualified generic one. Keep alternate regional slots separate.
4. Project one unweighted playlist using saved health, catch-up preferences and
   measured pixel count. Preserve the active chain on equal scores. Report cross-service
   links separately, including those owned by disabled backups.
5. Reread the inputs before returning the report. A busy host, malformed guide
   or changing input stops the comparison. This check cannot provide a transaction
   across host calls.

The preview checks continuity. It does not discover new matches, apply aliases,
advance service identities, accept rebrands, change quarantine, refresh the cache
or replace a playlist. A changed binding is reported for review. In particular,
a generic stream in quarantine cannot be recovered by this build. The host API
does not expose effective URL equality or the entire weighted configuration.
A projected order is insufficient authorization for a live sync.

## Run in an isolated editor

Use Node 22.18 or newer. Run these commands from `api2/`.

```sh
npm ci --ignore-scripts
npm test
```

The build produces `dist/guidelink-preview/` with the API 2.1 manifest, JavaScript
bundle and licenses. Install only this folder in the test editor.
The repository root still contains the PHP manifest. The bundle contains no
playlist data, credentials or regional captures.

Use the CLI-only `export-baseline.php` from the PHP editor root with the playlist
ID, guide ID, region number and absolute path of the corresponding parsed cache.
It reads the configured profile and prior successful service evidence inside a
read-only PostgreSQL transaction. Run it while imports and scans are idle.
For example, using shell variables for your own installation, run

```sh
umask 077
php "$EXPORT_SCRIPT" "$PLAYLIST_ID" "$EPG_ID" "$REGION" "$CACHE_PATH" > "$PRIVATE_DIR/sky-$REGION-$PLAYLIST_ID-$EPG_ID.json"
```

Export a fresh version 2 baseline before upgrading the PHP editor. The exporter
checks each saved UUID-based provider key against its original feed before computing
the numeric-ID fingerprint used by API 2.1. Missing or changed feeds remain
unverified. Version 1 files cannot establish this correspondence.

Check for a successful exit before using the file. Place it in the test editor's
local storage under `plugin-data/guidelink-preview/` with that filename. Keep the
export private. It contains service names, feed IDs and opaque identity evidence.
Run **Preview existing assignments** for those same three IDs. Inspect the
`changes`, `review` and `cross_links` fields as well as the counts. Export a
new baseline after changing the profile or running a later PHP sync.

## Repeat an offline comparison

The comparison tool consumes a separate private test capture. Keep it outside
the repository. It expects the following fields.

| Field | Contents |
| --- | --- |
| `input.pack` | The JSON from the baseline exporter. |
| `input.playlist` | The result of `ctx.playlists.get`, including `auto_merge` and activity flags. |
| `input.inventory`, `input.guide` | The target ID and combined ascending `channels` pages from API 2.1. Include health and failovers for live rows and the guide metadata. |
| `php.original` | Saved slot numbers mapped to arrays of primary ID followed by ordered backup IDs. |
| `php.ranked` | The PHP dry-run groups ranked with the editor's native selector and stored measurements, in the same format. |
| `php.totals.matched`, `php.links` | Confirmed count and all stored live links from the same read transaction. |
| `php.at`, `php.version` | Capture timestamp and reference version. |

Use `npm run compare -- /private/capture.json /private/host-result.json`.
The second file is optional and contains the Rust plugin run's JSON result.
Only the input data reaches the plugin. The comparison checks the reference
separately and reports saved-order differences even when both previews agree.
