import type { Context, SyncBaseline, Target } from './contracts.ts'
import { Busy } from './activity.ts'
import { digest } from './decisions.ts'

export interface StorageContext extends Context {
  user: { id: number } | null
  locks: { acquire(name: string): boolean }
  state: {
    read(): { revision: number, value: Document | null }
    replace(revision: number, value: Document): { revision: number, dry_run: boolean }
  }
  store: {
    get<T>(key: string): T | null
    set(key: string, value: unknown, options?: { ttl: number }): { saved: number, dry_run: boolean }
    delete(key: string): unknown
  }
}

// The editor scopes both stores to the installation and run owner. Keep
// the parsed source separate from durable settings and identity evidence.
interface SavedTarget extends Target {
  profile: SyncBaseline['profile']
  history: SyncBaseline['history']
  sourceDigest: string
}
interface Document {
  version: 1
  targets: Record<string, SavedTarget>
}

function key(t: Target) {
  return ['sky', t.playlist_id, t.epg_id, t.region].join(':')
}

// PostgreSQL can change JSON object key order. Array order is significant.
export function canonical(value: unknown) {
  return JSON.stringify(value, (_, v) => !v || typeof v !== 'object' || Array.isArray(v)
    ? v : Object.fromEntries(Object.keys(v).sort().map(k => [k, v[k]])))
}

function sized(value: unknown, limit: number) {
  // Count UTF-8 bytes even in QuickJS, where TextEncoder is unavailable.
  let bytes = 0
  for (const char of JSON.stringify(value)) {
    const n = char.codePointAt(0)!
    bytes += n < 128 ? 1 : n < 2048 ? 2 : n < 65536 ? 3 : 4
    if (bytes > limit) throw new Error('GuideLink data exceeds the editor storage limit')
  }
}

function read(ctx: StorageContext) {
  const { revision, value } = ctx.state.read()
  if (revision === 0 && value === null) return { revision, targets: {} as Document['targets'] }
  if (!Number.isSafeInteger(revision) || revision < 1 || value?.version !== 1 ||
      !value.targets || typeof value.targets !== 'object' || Array.isArray(value.targets) ||
      Object.entries(value.targets).some(([id, t]) => !t || key(t) !== id || !t.history || !t.profile ||
        !/^[0-9a-f]{64}$/.test(t.sourceDigest)))
    throw new Error('Unknown or damaged GuideLink state')
  return { revision, targets: value.targets }
}

// Writers share a per-user lock because all targets use one state revision.
// The host releases it on completion, cancellation or failure.
export function openTarget(ctx: StorageContext, target: Target, importing: boolean) {
  if (!ctx.user?.id || !ctx.state?.read || !ctx.store?.get)
    throw new Error('Native plugin storage requires an editor user and plugin_state')
  const lock = 'guidelink:' + ctx.user.id
  function writer() {
    // The host grants an existing lock again only to its current run.
    if (!ctx.locks.acquire(lock)) throw new Busy('writer', 'Another GuideLink write is in progress')
  }
  if (!ctx.dryRun) writer()
  const { revision, targets } = read(ctx)
  const id = key(target)
  const saved = targets[id]
  if (importing && saved) throw new Error('This target has already been imported')
  if (!importing && !saved) throw new Error('Import this target before running a native preview')

  function unchanged() {
    if (read(ctx).revision !== revision) throw new Error('Native GuideLink state changed. Preview again.')
  }

  function load(): SyncBaseline {
    unchanged()
    if (!saved) throw new Error('Missing native target')
    const source = ctx.store.get<SyncBaseline['source']>('lineup:' + saved.sourceDigest)
    if (!source || digest(canonical(source)) !== saved.sourceDigest)
      throw new Error('Missing or mismatched native source cache')
    // No historical list of holds. The native inventory provides all grants.
    return { ...target, version: 3, profile: saved.profile, history: saved.history, source, held: {} }
  }

  // Check the entire user document before writing the cache or any live rows.
  function prepareSave(data: SavedTarget) {
    if (ctx.dryRun) throw new Error('Cannot change GuideLink state in preview')
    const next: Document = { version: 1, targets: { ...targets, [id]: data } }
    sized(next, 4 * 1024 * 1024)
    return () => {
      const result = ctx.state.replace(revision, next)
      if (result.dry_run !== false || result.revision !== revision + 1)
        throw new Error('Native state write was not confirmed')
      return result.revision
    }
  }

  function publish({ profile, history, source }: SyncBaseline) {
    unchanged()
    const sourceDigest = digest(canonical(source))
    if (saved?.sourceDigest === sourceDigest) return revision
    const cache = 'lineup:' + sourceDigest
    sized(source, 256 * 1024)
    const save = prepareSave({ ...target, profile, history, sourceDigest })
    // Publish the reference only after the immutable entry can be read back.
    // A refused compare-and-swap cannot corrupt another target's source.
    if (!ctx.store.get(cache)) {
      const result = ctx.store.set(cache, source)
      if (result.dry_run !== false || result.saved !== 1) throw new Error('Source cache write failed')
    }
    if (digest(canonical(ctx.store.get(cache))) !== sourceDigest) throw new Error('Source cache verification failed')
    const next = save()
    // Only reclaim a superseded entry after the new reference is durable.
    // Other playlists can still be using the old lineup.
    if (saved && !Object.values(targets).some(t => t !== saved && t.sourceDigest === saved.sourceDigest)) {
      try { ctx.store.delete('lineup:' + saved.sourceDigest) } catch { /* The new lineup is already committed. */ }
    }
    return next
  }

  function install(pack: SyncBaseline) {
    if (!importing || ctx.dryRun) throw new Error('Expected a one-time import')
    return publish(pack)
  }

  function replaceSource(source: SyncBaseline['source']) {
    if (importing || !saved || ctx.dryRun) throw new Error('Expected an existing target')
    return publish({ ...load(), source })
  }

  function prepareObservation(history: SyncBaseline['history']) {
    if (!saved) throw new Error('Missing native target')
    return canonical(history) === canonical(saved.history) ? unchanged : prepareSave({ ...saved, history })
  }
  return { load, install, replaceSource, prepareObservation, revision, unchanged, writer }
}
