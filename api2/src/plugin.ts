import type { Baseline, Context, Feed, Group, GuideRow, SyncBaseline, Target } from './contracts.ts'
import { fromFile, targetOf, validate } from './baseline.ts'
import { Busy } from './activity.ts'
import { preview } from './preview.ts'

// The local comparator imports the same engine as the editor.
export { decide, decisionDigest } from './decisions.ts'
declare const NATIVE_PLAN: boolean

// A short page can be followed by another page. Only an empty page is final.
function readPages<T extends { id: number }>(read: (cursor: number) => T[]) {
  const rows: T[] = []
  let after = 0
  while (true) {
    const page = read(after)
    if (!Array.isArray(page)) throw new Error('Invalid host page')
    if (page.length === 0) return rows
    for (const row of page) {
      if (!Number.isSafeInteger(row.id) || row.id <= after) throw new Error('Invalid host cursor')
      rows.push(row)
      after = row.id
      if (rows.length > 25000) throw new Error('Preview limit exceeded')
    }
  }
}

export function idlePlaylist(ctx: Context, id: number) {
  const playlist = ctx.playlists.get(id)
  if (!playlist || playlist.id !== id || !playlist.auto_merge) throw new Error('Playlist unavailable')
  if (playlist.syncing !== false || playlist.scrubbing !== false || playlist.status === 'processing')
    throw new Busy('playlist', 'Playlist import or scrubber active')
  return playlist
}

// Guide pages carry their generation. API 2.1 returns live rows separately
// from playlist status, so check the playlist on both sides of the read.
function guidePage(ctx: Context, epg_id: number, after_id: number, limit: number) {
  const { channels, ...meta } = ctx.epgs.channels(epg_id, { after_id, limit })
  if (meta.id !== epg_id) throw new Error('Guide changed during pagination')
  if (meta.processing !== false || meta.status === 'processing') throw new Busy('guide', 'Guide import active')
  return { channels, stamp: JSON.stringify(meta) }
}

export function readGuide(ctx: Context, epg_id: number) {
  let generation: string | undefined
  const guide = readPages<GuideRow>(after_id => {
    const { channels, stamp } = guidePage(ctx, epg_id, after_id, 500)
    if (generation && generation !== stamp) throw new Error('Guide changed during pagination')
    generation = stamp
    return channels
  })
  return { guide, generation }
}

export function readGroups(ctx: Context, playlist_id: number) {
  return readPages<Group>(after_id => {
    const page = ctx.groups.list({ playlist_id, is_vod: false, after_id, limit: 500 })
    if (page.some(g => g.playlist_id !== playlist_id || g.is_vod !== false || typeof g.name !== 'string'))
      throw new Error('Unexpected live group')
    return page
  })
}

export function snapshot(ctx: Context, { playlist_id, epg_id, version }: Baseline | SyncBaseline,
  list: Context['channels']['list'] = filter => ctx.channels.list(filter)) {
  const playlist = idlePlaylist(ctx, playlist_id)
  const { guide, generation } = readGuide(ctx, epg_id)
  const groups = version === 3 ? readGroups(ctx, playlist_id) : []
  const feeds = readPages<Feed>(after_id => {
    const page = list({
      playlist_id, is_vod: false, after_id, limit: 500,
      with: NATIVE_PLAN && version === 3 ? ['health', 'failovers', 'holds'] : ['health', 'failovers'],
    })
    for (const feed of page) {
      if (feed.playlist_id !== playlist_id || feed.is_vod !== false ||
          !feed.health || ![true, false, null].includes(feed.health.live) || !Array.isArray(feed.failover_ids))
        throw new Error('Unexpected or incomplete live channel')
    }
    return page
  })
  if (!feeds.length) throw new Error('Empty live inventory')
  if (JSON.stringify(playlist) !== JSON.stringify(idlePlaylist(ctx, playlist_id)))
    throw new Error('Playlist changed during pagination')
  return { guide, generation, playlist, feeds, groups }
}

// A service transaction protects its own live rows. Also check the playlist
// and imported guide before each service and before publishing history.
export function checkGeneration(ctx: Context, input: ReturnType<typeof snapshot>, epg_id: number) {
  if (JSON.stringify(idlePlaylist(ctx, input.playlist.id)) !== JSON.stringify(input.playlist) ||
      guidePage(ctx, epg_id, 0, 1).stamp !== input.generation)
    throw new Error('Playlist or guide changed during sync')
}

// Both actions take the same complete, double-checked snapshot. The sync
// adapter collects native revisions privately while the report is built.
export function prepare(target: Target, ctx: Context, read: () => Baseline | SyncBaseline | null,
                        planner = ctx.channels?.planLive) {
  if (!ctx.epgs?.channels || !ctx.playlists?.get || !ctx.channels?.list)
    throw new Error('This preview needs imported-guide and live-inventory read access')
  const pack = validate(read(), target)

  if (pack.version === 3 && !ctx.groups?.list) throw new Error('Missing live group read access')
  const native = NATIVE_PLAN && pack.version === 3
  if (native && !planner) throw new Error('The native preview needs the live selection API')
  ctx.heartbeat(10, 'Reading imported guide and live channels')
  const input = snapshot(ctx, pack)
  ctx.heartbeat(35, pack.version === 3 ? 'Matching all live streams' : 'Checking existing assignments')
  const { lineup, ...report } = preview(pack, input.guide, input.feeds, input.playlist.auto_merge,
    input.groups, native ? planner : undefined)
  ctx.heartbeat(80, 'Checking for concurrent changes')
  if (JSON.stringify(input) !== JSON.stringify(snapshot(ctx, pack)) ||
      JSON.stringify(pack) !== JSON.stringify(read()))
    throw new Error('Inputs changed during preview. Discard this comparison and retry when idle.')

  const nativeSummary = report.native ? ', ' + report.native.protected + ' protected, ' +
    report.native.blocked.length + ' blocked native plans, ' +
    report.native.differences.length + ' native order differences' : ''
  const summary = report.primaries + ' primaries, ' + report.failovers + ' active backups, ' +
    report.changes.length + ' changed ' + (report.changes.length === 1 ? 'chain' : 'chains') + ', ' +
    report.cross_links.length + (report.cross_links.length === 1 ? ' link' : ' links') + ' to inspect, ' +
    Object.values(report.review).reduce((sum, count) => sum + count, 0) + ' for review' + nativeSummary
  const owned = new Set(input.feeds.filter(f => f.held_by_this_plugin).map(f => f.id))
  return { summary, report, lineup, generation: input.generation, owned, pack, input }
}

export function runAction(action: string, payload: Target, ctx: Context) {
  if (action !== 'preview' || ctx.dryRun !== true) return ctx.failure('Only the dry-run preview is supported')
  const target = targetOf(payload)
  const { summary, report } = prepare(target, ctx, fromFile(ctx, target))
  return ctx.success(summary, report)
}
