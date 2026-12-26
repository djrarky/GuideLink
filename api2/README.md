# GuideLink for m3u-editor 1.x

This branch provides read-only Sky UK previews for [plugin API 2.1](https://github.com/m3ue/m3u-editor/pull/1972)
and a separate [sync package](#run-an-isolated-sync) for an editor with live selection and API 2.2 channel revisions.
On an isolated Rust editor, [create a native profile](#create-a-native-profile)
without PHP, or migrate an existing one with matching playlist, guide and
feed IDs. The production PHP plugin stays at the repository root.

## Run a file-based comparison

Build from `api2/` with Node 22.18 or newer.

```sh
npm ci --ignore-scripts
npm test
```

The validation workflow runs these commands on Node 24 for pushes and pull
requests. The tests use synthetic inputs and need no editor or API token.

For read-only comparisons, install **one** of the two preview folders. Both contain the same plugin ID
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

For the two comparison packages, place the file in local storage under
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

The preview uses the existing source cache and imported guide. It does not
refresh sources, persist identities, change quarantine, edit channels or
apply a selection. The local projection cannot verify effective URL equality
or weighted and multi-playlist policies.

## Run an isolated sync

Use `dist/sync/guidelink/` only on an isolated editor with both
[live selection and hold safeguards](https://github.com/m3ue/m3u-editor/pull/1964)
and [API 2.2 channel revisions](https://github.com/m3ue/m3u-editor/pull/1976).
The sync manifest requires 2.2 so an older host cannot accept unguarded writes.
This is a development build with the installation ID `guidelink`. It adds
`db_write`, `plugin_state`, `network_egress` and `scheduled_runs` to the native preview
permissions. Review the permission change when upgrading. **Load Sky regions**
and **Refresh TV Channel Lists** share a single download path. The
[schedule](#schedule-an-isolated-sync) starts disabled. There are no hooks.
Keep production on the PHP plugin.

### Create a native profile

1. Register, trust and enable the sync package on the isolated editor.
   As the playlist owner, check the live playlist and imported Sky guide are
   idle. Choose the [download method](#refresh-tv-channel-lists).
2. Run **Load Sky regions**. The run result lists each number, name and
   country from TV Channel Lists. The editor currently supports static
   select options, so enter the listed number in the region field. Loading
   regions uses one request on a cache miss and leaves existing profiles alone.
3. Run **Create profile** with the playlist, guide and region. Optionally
   enter a name, group rules, matching thresholds or custom aliases.
   Bundled Sky UK aliases and managed groups default to Yes. Quarantine
   defaults to No. Check the regional assignments and channel count in
   the result. A duplicate playlist, guide and region cannot replace a profile.
4. Continue with [review and apply](#review-and-apply). Until the first
   reviewed sync succeeds, the profile has no confirmed service bindings.
   Existing values that happen to match grant no ownership. Manually
   disabled merging stays protected. For a PHP upgrade that needs existing
   ownership, use the migration path below before creating a profile.

### Edit a profile

Use **View profile** with the current playlist, guide and region. Its run
result shows the settings, aliases, region and current revision. Use that
revision in **Edit profile**. If another write has advanced it, view the
profile again. Unchanged saves keep the revision. A changed profile cancels
old approvals and pauses scheduled writes until **Apply reviewed sync**
succeeds. Scheduled previews can still run.

* Blank fields keep their values. Each supplied list replaces that list.
  Enter one item per line or a single `-` to clear it. Regular expressions
  use JavaScript syntax, without delimiters, and ignore case.
* Custom aliases use the guide's exact XMLTV ID. Repeat the ID for multiple
  names. For example, `306.uk = Lantern Feature` accepts a provider label for
  that service. Check the current guide first. Conflicting names, duplicate
  normalized aliases, unknown targets and time-shift mismatches stop the save.
  The editor records action inputs in run history. Keep credentials out.
* To switch regions, supply the current region and **New Sky region number**.
  The profile moves in one state update and keeps its settings and history.
  An occupied destination is refused. Review the new mapping and update the
  scheduled region separately. To keep two profiles, use **Create profile**
  for the second region instead.
* Creating or moving a profile requires a fresh shared catalogue. Run
  **Load Sky regions** again if it expired. Ordinary edits use the saved
  regional lineup. Profile saves never download listings or change channels.

### Migrate an existing PHP profile

1. Take a copy with matching channel, owner, playlist and installation IDs.
   Stop imports and other writers on the copy. Register and trust the sync
   package. Leave it disabled during the [hold transfer](migration/README.md).
   Only native holds owned by this installation and user permit recovery.
2. Put the [version 3 export](#export-the-private-baseline) in local storage at
   `plugin-data/guidelink/sky-<region>-<playlist>-<guide>.json`. Enable the
   package. As the playlist owner, run **Import PHP baseline once** with the
   same three IDs. Check the returned revision, identity and alias counts.
   This action saves plugin data only. It refuses to overwrite a target.
3. Move the private file out of the editor and restart the test worker.

### Review and apply

1. Run **Preview sync** with the same IDs. Compare the saved chains, hold
   owners and state revision before and after this read.
2. Review the proposed numbers in `services`, `channel_updates`, `holds`,
   `releases`, the ordered `changes`, [metadata](#review-channel-metadata)
   and the native planner report. A metadata-only batch can have zero
   native services to apply.
   `deferred` counts hold actions outside complete, writable services.
   An incomplete service keeps its saved chain. A service without a viable
   primary or a standalone hold waits for review. An ordering disagreement
   or cross-service link prevents issuing an approval code.
3. Run **Apply reviewed sync** with the same IDs and the approval code in
   the preview summary. The plugin repeats matching and planning, reads
   inputs twice and compares the decisions and service revisions to the
   preview. A change to the user, target or state revision also invalidates
   the code. The editor controls access.
4. Compare channel IDs, primary IDs, ordered backups, inactive links and
   hold owners with the original copy. Expect eligible legacy link ownership
   to be recorded on the first sync. Preview again and use the new code to
   check that an unchanged sync applies zero services.

Only changed, complete selections go through `applyLive`. Each service has
its own editor transaction. If a revision becomes stale, the sync stops.
Check the reported service and any earlier committed services, then generate
a fresh preview. Restore the isolated copy to undo a rehearsal. The plugin
never retries writes automatically.

### Schedule an isolated sync

Use the sync package on a copy of the editor. The administrator who trusts
the plugin owns its scheduled runs. Create or import the profile as that user and check
a manual preview first. The two preview-only packages have no schedule.

1. Choose one playlist, imported Sky guide and region in the scheduled sync
   settings. They must match a saved profile owned by the run user.
2. Keep **Preview only**, choose the cron expression and enable scheduled
   sync. The default `45 5 * * *` runs daily at 05:45 in the editor timezone.
   The editor's scheduler and queue worker must be running.
3. Review the scheduled summary in plugin run history. The host queues
   schedules with writes enabled, so scheduled preview only computes the
   plan. It never submits a metadata batch or issues an approval code.
   Manual Preview sync still validates pending edits with the host's dry run.
4. To authorize recurring writes on the copy, select **Apply changes**.
   Each tick plans against the current inventory, guide, ownership and
   saved source. Manual apply still needs a fresh manual approval. Disable
   the toggle to stop future ticks. A queued job rechecks the setting on
   startup. Cancel an already running job separately.

Scheduled runs use native storage and never fetch TV Channel Lists or
consume Scrape.do credits. Run **Refresh TV Channel Lists** separately
when you want a new source. Only the editor scheduler can invoke the
scheduled action, even if the editor lists it among manual actions.

The editor suppresses another pending or running scheduled action. A
per-user writer lock also covers manual apply, import and source refresh.
A busy writer, playlist import, scrubber or guide import at startup skips
the tick without retrying. Check `skipped` for the reason. A changed input
during planning invalidates the plan. The plugin checks the lock, playlist
and guide again at write boundaries and reads the affected streams just
before the metadata transaction. If a run stops after a service commits,
inspect the result and run a fresh preview. The editor releases the lock
when the run ends.

### Review channel metadata

The sync package checks only candidates in complete, approved services.
`metadata.checked` counts streams, including backups. The report gives
correct, proposed, preserved and unavailable counts for each field.
`slots` lists affected channel numbers and `preserved_slots` identifies
manual or unowned differences. `updates` counts sparse channel patches.
The report omits provider labels, per-stream patches and credentials.

| Field | How GuideLink checks it |
| --- | --- |
| Name and title | Use the full TV Channel Lists name after regional and UHD alignment. Guide-only matches cannot supply a source label or category. |
| Group | Resolve one enabled, unmerged, top-level custom group for the category. Preserve protected groups. A new feed may leave its unchanged original provider group. |
| Channel order | The native live selection sets the primary to the whole channel number and every backup to the same number plus 0.0001. Playback order lives in the failover chain. A custom sort or conflicting XMLTV override protects the entire service. |
| EPG | Resolve the exact XMLTV string in the selected imported guide to one numeric row ID. Duplicate or absent IDs cannot produce a write. |

Group positions follow first appearance in the source. Check
`metadata.group_order.review` for missing, ambiguous, inactive, protected or
out-of-order groups. API 2.1 exposes group reads and channel moves. Group
creation, activation and reordering remain editor tasks.

On a first match GuideLink may fill blank fields. For an existing binding it
only changes a field it previously wrote, when its value, provider fingerprint,
Sky service ID and XMLTV identity still agree. An existing manual override or
clear survives. A matching value alone grants no ownership.

Manual preview validates the proposed changes using a guarded dry run.
After live selection, GuideLink checks the guide, groups, channel placement,
eligibility and original values again. It takes each `if_revision` from the
same channel read that passed those checks. The editor locks the rows and
rejects the entire metadata batch if any revision has changed, even if a
manual edit arrives between the final read and the write.

GuideLink verifies the saved values before recording ownership. A conflict
leaves history untouched and stops the run without retrying. Earlier live
selections commit separately. Review those changes and preview again.

### What persists after setup

* `storage.ts` keeps settings, selected aliases and confirmed Sky identities
  in `ctx.state` for each playlist, guide and region. The editor scopes the
  document to the installation and user. A writer lock and revision check
  protect the whole document, including other targets. The limit is 4 MiB.
* The parsed TV Channel Lists lineup lives separately in `ctx.store` under
  its content digest. Identical lineups share one entry, up to 256 KiB each.
  An absent or changed entry stops the run. Only the explicit import action
  reads the PHP file. Preview and sync use native storage even after a restart.
* The editor supplies live feeds and current hold ownership on every run.
  A historical quarantine list in an export never authorizes recovery.
* `history.ts` prepares observations for reviewed selections. The plugin
  saves changed evidence only after all selected services and metadata
  checks succeed. Blocked services retain their previous evidence. If a Sky
  identity is missing or ambiguous, the last verified identities and failover
  baseline stay intact. Runs on a reviewed profile with no metadata changes
  report `history_deferred: true`. New or edited profiles, metadata updates
  and switching away from another guide or region with a saved baseline
  require a verified guide before approval. Interrupted writes never
  publish new evidence.

Keep a private backup of the profile state and cache together. A failed
state write during import may leave an unreferenced cache entry. Retrying
the same import reuses it. If a sync reports a failed history write, inspect
the committed services and preview again.

## Check Channels

Run **Check Channels** in the sync package with the saved playlist, guide
and Sky region. A newly created profile works before the first sync.
The action reads the last good lineup, the guide and the saved live links.
It checks the inputs twice and stops if they change or an import or scrubber
is active. It never refreshes the source, requests a stream, queues a probe,
plans a merge, changes a hold or advances a baseline.

* **Availability** counts all live feeds. Disabled feeds with an enabled
  fallback have their own count. Attached backups and current GuideLink
  holds are excluded from the unexplained count. A manual disable can
  still appear there. Review it before making any change.
* **Source coverage** uses the same scope, aliases and regional matching as
  sync. One covered Sky number counts once, however many feeds match.
  Source gaps distinguish missing matches, review candidates and services
  with only disabled feeds.
* **Failover** counts hidden backups in playback order, counts shared
  streams once for health and distinguishes failed, unchecked, stale and
  missing measurements. The age defaults to 30 days. Enter 0 to skip age
  checks while still reporting missing measurements.
* **Include retained scrubber failures** defaults to Yes. The editor returns
  one flag per feed for failures still in this playlist's logs. A later
  successful check can coexist with a historical failure. The flag does
  not establish why someone disabled a feed. Enabled feeds and enabled
  fallbacks take precedence. Otherwise a flagged disabled feed counts as
  `scrubber_disabled_no_fallback` in availability. Only confirmed matches
  count toward this category in source coverage. Selecting **No** skips the lookup and
  leaves both counters at zero. An older editor that rejects the option
  reports `scrubber_history: unavailable` and omits both counters.
* Enter an optional **Sky number** to see the matching feed IDs, saved
  primary and ordered backup IDs, health findings and candidate reasons.
  Totals cover the whole playlist. Each list shows its total and up to 120
  items, with up to five chains for a single number. The editor saves run
  results in its log, so the report omits provider labels and URLs.

A successful applied sync records compact service and membership evidence
in the same state update as identity history. Check Channels compares up
to two consecutive observations for the same playlist, guide and region.
Identical observations collapse to one. The reference is a plugin state
revision because the editor does not expose the run ID to the plugin.
A promoted backup can still identify its former service. A changed Sky
service ID or XMLTV ID breaks that comparison. The first report distinguishes
a missing baseline from an observed loss.

## Refresh TV Channel Lists

After creating or importing the profile, run **Refresh TV Channel Lists** for the existing
playlist, guide and Sky region. Then run **Preview sync**. Refresh never
applies live selections. A changed lineup advances the state revision and
invalidates previous approvals. An identical lineup keeps its revision.
Refresh and region selection evaluate dated name reversions using the
current London day, even when reusing a cached download. This does not
extend the cache lifetime or renew a credit reservation. Preview, sync,
scheduled runs and Check Channels use the last published regional lineup
until you refresh it, even if the download cache expires.

The default method is direct HTTPS. If the provider blocks the editor, the
run reports the failure. To use Scrape.do, place the token alone in the
editor's private local storage at `plugin-data/guidelink/scrape-do.token`,
readable by the editor worker. Select **Scrape.do (standard request)** in
the plugin settings. Keep the token out of the manifest, action payload,
export and repository. The plugin never switches methods automatically.

| Setting | Default | Effect |
| --- | ---: | --- |
| Reuse TV Channel Lists | 2 days | Share one parsed Sky Q download across the user's playlists and regions for 1–365 days. |
| Minimum lineup size | 100 | Reject a regional lineup with fewer channels. |
| Maximum lineup reduction | 20% | Check both total listings and overlap with numbered guide slots against the saved lineup. |

A PHP import supplies a regional lineup only. The first refresh needs a
download unless the shared catalogue is already cached. One MediaWiki query gets Sky Q, region
mappings, the name templates and SkyEPGChanges. Scrape.do uses the standard
GB request with rendering and Super mode off. Check `requests`, `http_status`,
`credits_used` and `credits_remaining` in the action result. A missing receipt
leaves the cost unknown. A cache hit reports zero requests and zero credits.

* A writer lock serializes refreshes with imports and reviewed syncs. Before
  issuing a request, the plugin saves and verifies a 24-hour reservation per
  download method, installation and user. A timeout, failed parse, cancelled
  worker or another playlist cannot immediately retry the same method.
* The shared cache contains only parsed Sky Q fields. It has a checksum and
  an expiry. The verified regional lineup has no expiry. Missing source
  pages, broken tables, lost regional fields, a changing guide or excessive
  losses leave the previous lineup available. Check the failed run before
  trying another refresh.
* A refresh checks a new regional entry before changing its reference.
  It removes the previous entry after publication if no target still needs
  it. The cache never grants ownership of a feed or a quarantine hold.

The parser lives under `src/tvcl/`. `wiki.ts` defines the request and reads
the revisions, `tables.ts` expands the cells, and `source.ts` combines the
region and change rules. `refresh.ts` handles validation and storage.
The sync package supports [channel labels and guide mapping](#review-channel-metadata)
and [scheduled syncs](#schedule-an-isolated-sync). The plugin leaves VOD
settings untouched.

## Repeat an offline comparison

Keep both captures outside Git. Run
`npm run compare -- /private/capture.json /private/host-result.json`.
The optional second file is the editor's preview result from any of the three
packages. Keep approval codes private. The first file contains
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

## Verify a native merge on a copy

Stage 3D checks whether the editor's own live merge preserves an already
reviewed lineup. The verifier runs outside the plugin and needs no extra
plugin permissions. Use an isolated, single-playlist rehearsal with other
writers stopped. Start after the first sync has adopted eligible links.
Take two identical copies at that point.

For each copy, set `PGDATABASE` to its local test database and `PLAYLIST_ID`
to the copied playlist ID. Use a different private directory per copy.
Run the following commands from `api2/`, pausing at each comment.

```sh
umask 077
snapshot() {
    psql -XqAt -d "${PGDATABASE:?}" -v playlist_id="${PLAYLIST_ID:?}" -f verification/snapshot.sql > "${PRIVATE_DIR:?}/$1.json"
}
snapshot before
# Run the editor's live auto-merge here. Wait until it finishes.
snapshot native
# Review the GuideLink preview, then apply the approved sync on the copy.
snapshot synced
node verify-merge.mjs "$PRIVATE_DIR/before.json" "$PRIVATE_DIR/native.json" "$PRIVATE_DIR/synced.json"
```

Use all eligible live channels in both runs. Turn **Force complete re-merge**
off for the first copy and on for the second. Leave health, catch-up,
resolution and VOD settings alone. Use the playlist's automatic merge path
so the editor knows which links belong to this playlist.

Both checkpoints are compared with the same starting state. A later repair
cannot mask a native change. The command exits unsuccessfully on differences,
invalid holds or cross-service links. It distinguishes primary, membership
and ordering changes from replaced link IDs and changed owners, including
links on inactive channels. It compares stored values. Check the run records
or database audit separately to detect writes that leave values unchanged.

Snapshots contain internal IDs and settings. Keep them outside Git. The
read-only query omits stream URLs, credentials, titles and programme data.
