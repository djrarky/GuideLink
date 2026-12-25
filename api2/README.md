# GuideLink Preview for m3u-editor 1.x

Stage 3A is a manual, read-only Sky UK sync preview for [plugin API 2.1](https://github.com/m3ue/m3u-editor/pull/1972).
Use it on an isolated editor with the same playlist, guide and feed IDs as the
PHP installation. The production PHP plugin stays at the repository root.

## Run a preview

Build from `api2/` with Node 22.18 or newer.

```sh
npm ci --ignore-scripts
npm test
```

Install **one** of the two output folders. Both contain the same plugin ID
(`guidelink-preview`), matching rules and licenses.

| Folder | Test editor |
| --- | --- |
| `dist/guidelink-preview/` | API 2.1 with the local ranking projection. |
| `dist/native/guidelink-preview/` | API 2.1 with [live selection support](https://github.com/m3ue/m3u-editor/pull/1964). Also checks the projected chains against `ctx.channels.planLive`. |

The standard manifest requests `db_read`, `filesystem_read` and `queue_jobs`.
The host requires the latter to run a manual action. The native package adds
`live_policy` and stops if the planner is missing. Neither package requests
write or network access. There are no schedules or hooks. The editor keeps its
usual plugin run record.

### Export the private baseline

Use the CLI-only `export-baseline.php` from the PHP editor root while the editor
is idle. Supply the playlist ID, guide ID, Sky region number and absolute path
of the corresponding parsed TV Channel Lists cache. For example, with shell
variables set for your installation, run

```sh
umask 077
php "$EXPORT_SCRIPT" "$PLAYLIST_ID" "$EPG_ID" "$REGION" "$CACHE_PATH" > "$PRIVATE_DIR/sky-$REGION-$PLAYLIST_ID-$EPG_ID.json"
```

Check the exit status before using the export. It reads the trusted PHP plugin
in a read-only PostgreSQL transaction. Version 3 contains the parsed lineup,
scope and matching settings, selected custom aliases, previous quarantine
preferences and service evidence. The exporter verifies UUID-based bindings
before translating them to the numeric-ID fingerprint used by API 2.1.
The Sky UK rules and bundled aliases ship with the preview.

Place the file in the test editor's local storage under
`plugin-data/guidelink-preview/` with the same filename. Keep it private and
outside Git. Export again after changing the profile or syncing in PHP.
Version 2 files only check existing assignments. A full sync preview needs
version 3. Version 1 lacks verifiable identity evidence.

Select **Preview sync** with the same three IDs. An active import or scrubber,
invalid guide, or changed inputs stop the comparison. The plugin rereads the
baseline, groups, guide, live inventory and playlist settings before returning.
Host calls do not share a database transaction.

## What the report means

1. `sky.ts` builds the regional lineup from the parsed source and numbered
   guide. It resolves HD and UHD companions, checks alias ownership and reads
   Sky service IDs from validated logo paths without downloading images.
2. `decisions.ts` checks scope for every live stream. `matcher.ts` uses the
   catalogue, country rules and similarity scores to match existing and new
   feeds. A service ID can preserve a managed seasonal rebrand only with
   supporting provider evidence. It cannot release a held feed.
3. Regional protection considers all candidates before admitting a generic
   fallback. A held generic feed requires positive health. Uncertain linked
   identities defer recovery for the service. Preserved feeds stay untouched.
4. `sync.totals`, `review`, `sync.quarantine` and `sync.recovery` separate
   matching from planned holds, releases and recovery eligibility. The digest
   covers all decisions, including unchanged feeds. Individual provider labels
   and thousands of decision rows stay out of the action result.
5. `preview.ts` projects one unweighted playlist using health, catch-up,
   measured resolution and the active chain on ties. Inspect `changes` for
   differences in primaries, backup membership or order. `cross_links` also
   covers links owned by inactive feeds.
6. In the native package, inspect `native.blocked` and `native.differences`.
   The native build requests `with: ['holds']` on both inventory reads.
   Only `held_by_this_plugin` grants recovery eligibility. The standard build
   still uses PHP evidence for offline comparison. The native build ignores
   that historical grant, including after a user takes back a hold. Missing
   or contradictory ownership stops the preview.

   `native.protected` counts merge-disabled feeds without a current hold
   owned by this plugin. They stay outside recovery and quarantine plans.
   A protected member blocks its active chain, preserving the saved order.
   `native.link_updates` counts services where
   the host would update link records, including ownership adoption when
   playback order is unchanged.

Use **Disable Merge** on the selected live channels to keep merging off,
including for a channel already held by a plugin. An unrelated edit leaves
the hold intact. A preview installation cannot see the production plugin's
holds. To compare a complete native recovery plan against PHP, use an
isolated fixture with the equivalent holds assigned to the test plugin.
The separate [Stage 3B administrator tool](migration/README.md) exports
legacy hold evidence and verifies a one-time transfer on an upgraded
database. The preview plugin cannot receive a production transfer.

This build uses the existing source cache and imported guide. It does not
refresh sources, persist identities, change quarantine, edit channels or
apply a selection. The local projection cannot verify effective URL equality
or weighted and multi-playlist policies.

## Repeat an offline comparison

Keep both captures outside Git. Run
`npm run compare -- /private/capture.json /private/host-result.json`.
The optional second file is the editor's plugin result. The first file contains
separate input and reference sections. Only the input reaches the plugin.

| Field | Contents |
| --- | --- |
| `input.pack`, `input.playlist` | Exported baseline and the result of `ctx.playlists.get` including `auto_merge`. |
| `input.inventory`, `input.guide` | Target ID and ascending `channels` pages, including health and ordered failovers for live rows and guide metadata for the EPG. |
| `input.groups` | Ascending live group rows for the playlist (version 3). |
| `php.decisions` | Per-ID tuples of decision, source number, source name, match method, exclusion reason, deferred flag, score and tier. Use empty strings for blank PHP report fields. |
| `php.holds`, `php.hold_details` | Action keyed by feed ID and planned tuples of ID, action, reason, current state, desired state and affected link count. |
| `php.totals`, `php.quarantine`, `php.recovery` | PHP preview totals, quarantine summary and matched recovery summary. |
| `php.original`, `php.ranked` | Saved and PHP-ranked slot maps with the primary ID followed by ordered backup IDs. |
| `php.links`, `php.at`, `php.version` | All stored live links from the same read transaction, capture time and reference version. |

The comparator checks every decision and link, then compares the editor result
and digest with the offline run. It separates changes from the saved playlist
from differences against PHP. Review both before drawing conclusions about
a changed lineup.
