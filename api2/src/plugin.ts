import type { Context, Feed, GuideRow, Target } from './contracts.ts'
import { preview } from './preview.ts'

function id(value: unknown) {
  const number = typeof value === 'string' && /^\d+$/.test(value) ? Number(value) : value
  if (typeof number !== 'number' || !Number.isSafeInteger(number) || number < 1)
    throw new Error('Choose a playlist, an imported guide and a positive Sky region number')
  return number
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
function snapshot(ctx: Context, { playlist_id, epg_id }: Target) {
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
  const feeds = readPages<Feed>(after_id => {
    const page = ctx.channels.list({ playlist_id, is_vod: false, with: ['health', 'failovers'], after_id, limit: 500 })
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
  return { guide, generation, playlist, feeds }
}

export function runAction(action: string, payload: Target, ctx: Context) {
  if (action !== 'preview' || ctx.dryRun !== true) return ctx.failure('Only the dry-run preview is supported')
  if (!ctx.epgs?.channels || !ctx.playlists?.get || !ctx.channels?.list || !ctx.files?.readJson)
    return ctx.failure('This preview needs imported-guide and live-inventory read access')
  const region = id(payload.region)
  const playlist_id = id(payload.playlist_id)
  const epg_id = id(payload.epg_id)
  const path = ['sky', region, playlist_id, epg_id].join('-') + '.json'
  const pack = ctx.files.readJson(path)
  if (pack && pack.version !== 2)
    return ctx.failure('Export a new version 2 baseline from the PHP editor for API 2.1')
  if (!pack || pack.region !== region || pack.playlist_id !== playlist_id ||
      pack.epg_id !== epg_id || !pack.history || !Object.keys(pack.history).length || !Array.isArray(pack.held))
    return ctx.failure('Missing or mismatched GuideLink baseline')

  ctx.heartbeat(10, 'Reading imported guide and live channels')
  const input = snapshot(ctx, pack)
  ctx.heartbeat(50, 'Checking existing assignments')
  const report = preview(pack, input.guide, input.feeds, input.playlist.auto_merge)
  ctx.heartbeat(80, 'Checking for concurrent changes')
  if (JSON.stringify(input) !== JSON.stringify(snapshot(ctx, pack)) ||
      JSON.stringify(pack) !== JSON.stringify(ctx.files.readJson(path)))
    return ctx.failure('Inputs changed during preview. Discard this comparison and retry when idle.')

  const summary = report.primaries + ' primaries, ' + report.failovers + ' active backups, ' +
    report.changes.length + ' changed ' + (report.changes.length === 1 ? 'chain' : 'chains') + ', ' +
    report.cross_links.length + (report.cross_links.length === 1 ? ' link' : ' links') + ' to inspect, ' +
    Object.values(report.review).reduce((sum, count) => sum + count, 0) + ' for review'
  return ctx.success(summary, report)
}
