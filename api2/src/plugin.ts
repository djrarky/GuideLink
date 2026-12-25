import type { Baseline, Context, Feed, Group, GuideRow, SyncBaseline, Target } from './contracts.ts'
import { thresholdKeys } from './contracts.ts'
import { preview } from './preview.ts'

// The local comparator imports the same engine as the editor.
export { decide, decisionDigest } from './decisions.ts'
declare const NATIVE_PLAN: boolean

function id(value: unknown) {
  const number = typeof value === 'string' && /^\d+$/.test(value) ? Number(value) : value
  if (typeof number !== 'number' || !Number.isSafeInteger(number) || number < 1)
    throw new Error('Choose a playlist, an imported guide and a positive Sky region number')
  return number
}

// Missing quarantine settings must never look like a request to release
// existing holds. JSON from the previous editor has no runtime type checks.
function validBaseline(pack: Baseline | SyncBaseline) {
  if (!pack.history || !Object.keys(pack.history).length) return false
  if (pack.version === 2) return Array.isArray(pack.held)
  const { profile, held } = pack
  if (!held || typeof held !== 'object' || Array.isArray(held) ||
      Object.entries(held).some(([key, value]) => !/^[1-9]\d*$/.test(key) || typeof value !== 'boolean')) return false
  if (!profile?.thresholds || !thresholdKeys.every(key => Number.isFinite(profile.thresholds[key])) ||
      typeof profile.disable_other_groups !== 'boolean' || typeof profile.include_managed_groups !== 'boolean' ||
      typeof profile.bundled !== 'boolean' || !Array.isArray(profile.aliases)) return false
  const strings = (list: string[]) => Array.isArray(list) && list.every(item => typeof item === 'string')
  return [profile.include_group_prefixes, profile.exclude_group_regex, profile.preserve_groups,
    profile.preserve_group_name_regex, profile.preserve_channel_title_regex].every(strings) &&
    profile.aliases.every(row => typeof row?.target_stream_id === 'string' && strings(row.aliases))
}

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

function idlePlaylist(ctx: Context, id: number) {
  const playlist = ctx.playlists.get(id)
  if (!playlist || playlist.id !== id || !playlist.auto_merge) throw new Error('Playlist unavailable')
  if (playlist.syncing !== false || playlist.scrubbing !== false || playlist.status === 'processing')
    throw new Error('Playlist import or scrubber active')
  return playlist
}

// Guide pages carry their generation. API 2.1 returns live rows separately
// from playlist status, so check the playlist on both sides of the read.
function snapshot(ctx: Context, { playlist_id, epg_id, version }: Baseline | SyncBaseline) {
  const playlist = idlePlaylist(ctx, playlist_id)
  let generation: string | undefined
  const guide = readPages<GuideRow>(after_id => {
    const { channels, ...meta } = ctx.epgs.channels(epg_id, { after_id, limit: 500 })
    if (meta.processing !== false || meta.status === 'processing') throw new Error('Guide import active')
    const stamp = JSON.stringify(meta)
    if (meta.id !== epg_id || (generation && generation !== stamp))
      throw new Error('Guide changed during pagination')
    generation = stamp
    return channels
  })
  const groups = version === 3 ? readPages<Group>(after_id => {
    const page = ctx.groups.list({ playlist_id, is_vod: false, after_id, limit: 500 })
    if (page.some(g => g.playlist_id !== playlist_id || g.is_vod !== false || typeof g.name !== 'string'))
      throw new Error('Unexpected live group')
    return page
  }) : []
  const feeds = readPages<Feed>(after_id => {
    const page = ctx.channels.list({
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

// Both actions take the same complete, double-checked snapshot. The sync
// adapter collects native revisions privately while the report is built.
export function prepare(payload: Target, ctx: Context, planner = ctx.channels?.planLive) {
  if (!ctx.epgs?.channels || !ctx.playlists?.get || !ctx.channels?.list || !ctx.files?.readJson)
    throw new Error('This preview needs imported-guide and live-inventory read access')
  const region = id(payload.region)
  const playlist_id = id(payload.playlist_id)
  const epg_id = id(payload.epg_id)
  const path = ['sky', region, playlist_id, epg_id].join('-') + '.json'
  const pack = ctx.files.readJson(path)
  if (pack && pack.version !== 2 && pack.version !== 3)
    throw new Error('Export a version 3 baseline for sync or a version 2 baseline for assignment checks')
  if (!pack || pack.region !== region || pack.playlist_id !== playlist_id ||
      pack.epg_id !== epg_id || !validBaseline(pack))
    throw new Error('Missing or mismatched GuideLink baseline')

  if (pack.version === 3 && !ctx.groups?.list) throw new Error('Missing live group read access')
  const native = NATIVE_PLAN && pack.version === 3
  if (native && !planner) throw new Error('The native preview needs the live selection API')
  ctx.heartbeat(10, 'Reading imported guide and live channels')
  const input = snapshot(ctx, pack)
  ctx.heartbeat(35, pack.version === 3 ? 'Matching all live streams' : 'Checking existing assignments')
  const report = preview(pack, input.guide, input.feeds, input.playlist.auto_merge,
    input.groups, native ? planner : undefined)
  ctx.heartbeat(80, 'Checking for concurrent changes')
  if (JSON.stringify(input) !== JSON.stringify(snapshot(ctx, pack)) ||
      JSON.stringify(pack) !== JSON.stringify(ctx.files.readJson(path)))
    throw new Error('Inputs changed during preview. Discard this comparison and retry when idle.')

  const nativeSummary = report.native ? ', ' + report.native.protected + ' protected, ' +
    report.native.blocked.length + ' blocked native plans, ' +
    report.native.differences.length + ' native order differences' : ''
  const summary = report.primaries + ' primaries, ' + report.failovers + ' active backups, ' +
    report.changes.length + ' changed ' + (report.changes.length === 1 ? 'chain' : 'chains') + ', ' +
    report.cross_links.length + (report.cross_links.length === 1 ? ' link' : ' links') + ' to inspect, ' +
    Object.values(report.review).reduce((sum, count) => sum + count, 0) + ' for review' + nativeSummary
  const owned = new Set(input.feeds.filter(f => f.held_by_this_plugin).map(f => f.id))
  return { summary, report, generation: input.generation, owned }
}

export function runAction(action: string, payload: Target, ctx: Context) {
  if (action !== 'preview' || ctx.dryRun !== true) return ctx.failure('Only the dry-run preview is supported')
  const { summary, report } = prepare(payload, ctx)
  return ctx.success(summary, report)
}
