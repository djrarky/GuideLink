import type { Context, Feed, GuideRow, Target } from './contracts.ts'
import { preview } from './preview.ts'

function id(value: unknown) {
  const number = typeof value === 'string' && /^\d+$/.test(value) ? Number(value) : value
  if (typeof number !== 'number' || !Number.isSafeInteger(number) || number < 1)
    throw new Error('Choose a playlist, an imported guide and a positive Sky region number')
  return number
}

// A cursor is not a snapshot. Require stable metadata within each read and
// compare two complete reads to catch changes that do not bump synced.
function readPages<T extends { id: number }, P extends { id: number, channels: T[] }>(
  target: number, read: (cursor: number) => P,
) {
  const rows: T[] = []
  let after = 0
  let generation: string | undefined
  while (true) {
    const { channels, ...meta } = read(after)
    const stamp = JSON.stringify(meta)
    if (meta.id !== target || (generation && generation !== stamp))
      throw new Error('Playlist or guide changed during pagination')
    generation = stamp
    for (const row of channels) {
      if (!Number.isSafeInteger(row.id) || row.id <= after) throw new Error('Invalid host cursor')
      rows.push(row)
      after = row.id
      if (rows.length > 25000) throw new Error('Preview limit exceeded')
    }
    if (channels.length === 0) return { rows, meta }
  }
}

function snapshot(ctx: Context, target: Target) {
  const { playlist_id, epg_id } = target
  const guide = readPages<GuideRow, ReturnType<Context['epg']['channels']>>(epg_id, after_id => {
    const page = ctx.epg.channels(epg_id, { after_id, limit: 500 })
    if (page.processing !== false || page.status === 'processing') throw new Error('Guide import active')
    return page
  })
  const playlist = readPages<Feed, ReturnType<Context['playlists']['liveChannels']>>(playlist_id, after_id => {
    const page = ctx.playlists.liveChannels(playlist_id, { after_id, limit: 500 })
    if (page.syncing !== false || page.scrubbing !== false || page.status === 'processing')
      throw new Error('Playlist import or scrubber active')
    return page
  })
  if (!playlist.rows.length) throw new Error('Empty live inventory')
  return { guide, playlist }
}

export function runAction(action: string, payload: Target, ctx: Context) {
  if (action !== 'preview' || ctx.dryRun !== true) return ctx.failure('Only the dry-run preview is supported')
  if (!ctx.epg?.channels || !ctx.playlists?.liveChannels || !ctx.files?.readJson)
    return ctx.failure('This preview needs imported-guide and live-inventory read access')
  const region = id(payload.region)
  const playlist_id = id(payload.playlist_id)
  const epg_id = id(payload.epg_id)
  const path = ['sky', region, playlist_id, epg_id].join('-') + '.json'
  const pack = ctx.files.readJson(path)
  if (!pack || pack.version !== 1 || pack.region !== region || pack.playlist_id !== playlist_id ||
      pack.epg_id !== epg_id || !pack.history || !Object.keys(pack.history).length || !Array.isArray(pack.held))
    return ctx.failure('Missing or mismatched GuideLink baseline')

  ctx.heartbeat(10, 'Reading imported guide and live channels')
  const input = snapshot(ctx, pack)
  ctx.heartbeat(50, 'Checking existing assignments')
  const report = preview(pack, input.guide.rows, input.playlist.rows, input.playlist.meta)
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
