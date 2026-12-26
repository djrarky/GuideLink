import type { GuideRow, SyncBaseline, Target } from './contracts.ts'
import { validate } from './baseline.ts'
import { digest } from './decisions.ts'
import { idlePlaylist, readGuide } from './plugin.ts'
import { numberedGuide, SkySource } from './sky.ts'
import { canonical, type openTarget, type StorageContext } from './storage.ts'
import { download, requestUrl, type Transport, type Usage } from './tvcl/download.ts'
import { parse, TvChannelLists, type Catalogue } from './tvcl/source.ts'

export interface RefreshContext extends StorageContext {
  settings: Record<string, unknown>
  http: Transport['http']
  files: StorageContext['files'] & Transport['files']
}

const day = 86400
const snapshotKey = 'tvcl:sky-q:v1'

interface Snapshot {
  fetched: number
  catalogue: Catalogue
  checksum: string
}

function option(value: unknown, fallback: number, min: number, max: number) {
  if (value == null) return fallback
  const n = typeof value === 'string' && /^\d+$/.test(value) ? Number(value) : value
  if (typeof n !== 'number' || !Number.isSafeInteger(n) || n < min || n > max)
    throw new Error('Invalid TV Channel Lists refresh settings')
  return n
}

function save(ctx: RefreshContext, key: string, value: unknown, ttl: number) {
  const result = ctx.store.set(key, value, { ttl })
  if (result.saved !== 1 || result.dry_run !== false || canonical(ctx.store.get(key)) !== canonical(value))
    throw new Error('Cache write was not confirmed')
}

function validatedLineup(snapshot: Snapshot, previous: SyncBaseline, guide: GuideRow[], min: number, drop: number) {
  const source = new TvChannelLists(snapshot.catalogue).channelsForRegion(previous.region, snapshot.fetched)
  const fields = source.metadata.region_fields
  const before = previous.source.metadata.region_fields
  for (const field of ['bbc_one', 'bbc_two', 'itv', 'itv_plus1', 'ch4', 'ch4_plus1']) {
    if (before[field] && !fields[field]) throw new Error('Lost a regional assignment')
  }
  const slots = numberedGuide(guide)
  const matches = (entries: typeof source.entries) => entries.filter(e => slots.has(e.number)).length
  const tooSmall = (count: number, old: number) => count * 100 < old * (100 - drop)
  if (source.entries.length < min || tooSmall(source.entries.length, previous.source.entries.length) ||
      tooSmall(matches(source.entries), matches(previous.source.entries)))
    throw new Error('Lineup reduction exceeds the configured threshold')
  new SkySource(source).channelsForRegion(previous.region, guide, previous.profile)
  return source
}

// Only the explicit refresh action reaches this module. The writer lock
// covers the user's entire source, regardless of region or playlist.
export function refresh(ctx: RefreshContext, target: Target, state: ReturnType<typeof openTarget>) {
  const settings = ctx.settings ?? {}
  const days = option(settings.source_cache_days, 2, 1, 365)
  const min = option(settings.min_channels, 100, 1, 999)
  const drop = option(settings.max_drop_percent, 20, 0, 100)
  const previous = state.load()
  validate(previous, target)
  const playlist = JSON.stringify(idlePlaylist(ctx, target.playlist_id))
  const guide = readGuide(ctx, target.epg_id)
  const before = JSON.stringify(guide)
  if (!numberedGuide(guide.guide).size) throw new Error('No numbered Sky channels in this guide')
  const now = Date.now()
  const usage: Usage = { requests: 0, credits_used: 0 }
  const failure = (reason: string) => ctx.failure('TV Channel Lists ' + reason +
    '. Keeping the last verified lineup. No automatic retry.', { ...usage, region: target.region, stale_fallback: true })
  let snapshot = ctx.store.get<Snapshot>(snapshotKey)
  if (snapshot !== null && (!snapshot?.catalogue || !Number.isSafeInteger(snapshot.fetched) || snapshot.fetched > now ||
      snapshot.checksum !== digest(canonical([snapshot.fetched, snapshot.catalogue])))) return failure('cache failed verification')
  if (snapshot && now - snapshot.fetched >= days * day * 1000) snapshot = null

  if (!snapshot) {
    // A blocked direct request never initiates a paid fallback. An operator
    // can still explicitly select Scrape.do without resetting its limit.
    const method = settings.transport ?? 'direct'
    const attemptKey = method === 'direct' ? 'tvcl:sky-q:direct' : 'tvcl:sky-q:attempt'
    if (ctx.store.get(attemptKey) !== null) return failure('download is limited to one attempt per 24 hours')
    const url = requestUrl(ctx, method)
    ctx.heartbeat(20, 'Requesting the Sky Q lineup and regional tables')
    // Reserve before sending. A timeout, killed worker or rejected response
    // must not trigger another billable request from the next run.
    save(ctx, attemptKey, now, day)
    let body: string
    try {
      body = download(ctx, url, usage)
    } catch {
      return failure(usage.http_status ? 'download failed (HTTP ' + usage.http_status + ')' : 'download failed')
    }
    ctx.heartbeat(50, 'Reading Sky Q tables and name changes')
    try {
      const catalogue = parse(body)
      snapshot = { fetched: now, catalogue, checksum: digest(canonical([now, catalogue])) }
    } catch {
      return failure('returned incomplete or unsupported Sky Q data')
    }
  }

  ctx.heartbeat(75, 'Validating the regional lineup')
  let source: typeof previous.source
  try {
    source = validatedLineup(snapshot, previous, guide.guide, min, drop)
  } catch {
    return failure('lineup failed regional, size or guide checks')
  }
  ctx.heartbeat(95, 'Saving the validated TV Channel Lists lineup')
  if (playlist !== JSON.stringify(idlePlaylist(ctx, target.playlist_id)) ||
      before !== JSON.stringify(readGuide(ctx, target.epg_id)))
    return failure('inputs changed during refresh')
  state.unchanged()
  let revision: number
  try {
    if (usage.requests) save(ctx, snapshotKey, snapshot, days * day)
    revision = state.replaceSource(source)
  } catch {
    return ctx.failure('TV Channel Lists storage write was not confirmed. Check the saved lineup with Preview sync.',
      { ...usage, region: target.region })
  }
  const count = source.entries.length
  const status = usage.requests ? 'Downloaded' : 'Reused cached'
  return ctx.success(status + ' Sky Q lineup for region ' + target.region + ' (' + count + ' channels).', {
    ...usage, region: target.region, channels: count, from_cache: !usage.requests, stale_fallback: false,
    fetched_at: new Date(snapshot.fetched).toISOString(), revision, changed: revision !== state.revision,
  })
}
