import type { Context, Feed, LivePlan, Selection, ServicePlan, Target } from './contracts.ts'
import { digest } from './decisions.ts'
import { fromFile, targetOf } from './baseline.ts'
import { checkChannels } from './check.ts'
import { plannedChains } from './failover-history.ts'
import { nextHistory, validHistory } from './history.ts'
import { openTarget } from './storage.ts'
import { profileAction } from './profile.ts'
import { loadRegions, refresh, type RefreshContext } from './refresh.ts'
import { planMetadata, type MetadataFeed, type GuardedPatch } from './metadata.ts'
import { scheduled } from './schedule.ts'
import { checkGeneration, prepare, readGroups, readGuide } from './plugin.ts'

interface SyncContext extends RefreshContext {
  trigger: string
  channels: Context['channels'] & {
    get(id: number, options: { with: ['health'] }): Feed | null
    get(id: number, options: { with: ['holds', 'revision'] }): MetadataFeed | null
    updateMany(rows: GuardedPatch[]): { updated: number, dry_run: boolean }
    applyLive(selection: Selection, revision: string): LivePlan
  }
}

function update(ctx: SyncContext, patches: GuardedPatch[]) {
  const result = ctx.channels.updateMany(patches)
  if (result.dry_run !== ctx.dryRun || result.updated !== (ctx.dryRun ? 0 : patches.length))
    throw new Error('Unconfirmed metadata batch')
}

function count(n: number, noun: string) {
  return n + ' ' + noun + (n === 1 ? '' : 's')
}

function checked(selection: Selection, plan: LivePlan) {
  if (!plan || !Array.isArray(plan.failovers)) throw new Error('Invalid native service plan')
  const members = [...selection.candidates, ...selection.hold]
  const order = [plan.primary, ...plan.failovers]
  if (plan.applied !== false || typeof plan.links_changed !== 'boolean' ||
      typeof plan.revision !== 'string' || !/^[0-9a-f]{64}$/.test(plan.revision) ||
      !Array.isArray(plan.changed) || plan.changed.some(id => !members.includes(id)) ||
      new Set(plan.changed).size !== plan.changed.length ||
      order.length !== selection.candidates.length || new Set(order).size !== order.length ||
      order.some(id => !selection.candidates.includes(id)))
    throw new Error('Invalid native service plan')
  return { selection, plan }
}

interface Commit {
  guard(): void
  metadata(): number
  finish(): void
}

const historyNotice = '. Incomplete Sky identities. Service and failover history unchanged'

function apply(ctx: SyncContext, pending: ServicePlan[], commit: Commit, overview: { history_deferred?: boolean }) {
  const applied: number[] = []
  let rows = 0
  for (const { selection, plan } of pending) {
    const slot = selection.channel
    try {
      ctx.heartbeat(85 + Math.floor(14 * applied.length / pending.length), 'Applying live channel ' + slot)
      commit.guard()
      const result = ctx.channels.applyLive(selection, plan.revision)
      if (result.applied !== true || result.revision !== plan.revision ||
          result.primary !== plan.primary || result.links_changed !== plan.links_changed ||
          JSON.stringify(result.failovers) !== JSON.stringify(plan.failovers) ||
          JSON.stringify(result.changed) !== JSON.stringify(plan.changed))
        throw new Error('Unexpected apply response')
      applied.push(slot)
      rows += result.changed.length
    } catch {
      // The host commits one service per call. Never reuse the remaining
      // revisions after a refusal or an uncertain write.
      return ctx.failure('Stopped on ' + slot + ' after ' + count(applied.length, 'confirmed service') +
        '. Inspect that service and preview again.', { applied, stopped: slot })
    }
  }
  let updated = 0
  try {
    ctx.heartbeat(99, 'Checking metadata and service history')
    updated = commit.metadata()
  } catch {
    return ctx.failure('Channel metadata was not confirmed. Inspect the applied services and preview again.', { applied, rows })
  }
  try {
    commit.guard()
    commit.finish()
  } catch {
    return ctx.failure('Live selections completed but service history was not confirmed. Preview again.', { applied, rows })
  }
  return ctx.success(count(applied.length, 'service') + ' applied, ' + count(rows, 'channel record') + ' updated' +
    (updated ? ', metadata updated on ' + count(updated, 'stream') : '') + (overview.history_deferred ? historyNotice : ''),
    { ...overview, applied, rows, ...(updated && { metadata_updates: updated }), link_updates: pending.filter(p => p.plan.links_changed).length })
}

type Mode = 'preview' | 'apply' | 'refresh' | 'import_baseline'

export function runAction(action: string, payload: Target & Record<string, unknown> & { approval?: string }, ctx: SyncContext) {
  if (action === 'scheduled_sync')
    return scheduled(ctx, payload, (target, mode) => execute(ctx, target, mode, true))

  if (ctx.trigger === 'manual') {
    if (action === 'check_channels' && ctx.dryRun === true) return checkChannels(ctx, payload)
    if (action === 'load_regions' && ctx.dryRun === false) return loadRegions(ctx)
    if ((action === 'create_profile' || action === 'view_profile' || action === 'edit_profile') &&
        ctx.dryRun === (action === 'view_profile')) return profileAction(ctx, action, payload)
  }
  if (ctx.trigger !== 'manual' ||
      (action !== 'preview' && action !== 'sync' && action !== 'refresh' && action !== 'import_baseline') ||
      ctx.dryRun !== (action === 'preview'))
    return ctx.failure('Use a manual import, refresh, preview or sync action')
  if (action === 'sync' && (typeof payload.approval !== 'string' || !/^[0-9a-f]{64}$/.test(payload.approval)))
    return ctx.failure('Supply the approval code from a fresh preview')
  return execute(ctx, targetOf(payload), action === 'sync' ? 'apply' : action, false, payload.approval)
}

function execute(ctx: SyncContext, target: Target, mode: Mode, automatic: boolean, approved?: string) {
  if (!ctx.channels?.planLive || (mode === 'apply' && !ctx.channels.applyLive))
    return ctx.failure('The editor needs the native live selection API')
  const importing = mode === 'import_baseline'
  const state = openTarget(ctx, target, importing)
  if (mode === 'refresh') return refresh(ctx, target, state)
  if (automatic && mode === 'apply' && state.needsReview)
    return ctx.failure('Profile changed. Preview and apply a reviewed sync before scheduled writes.')
  const load = importing ? fromFile(ctx, target) : state.load
  const read = () => {
    const pack = load()
    if (importing && pack?.version === 3 && !validHistory(pack.history)) throw new Error('Invalid Sky identity history')
    return pack
  }
  const plans: ServicePlan[] = []
  const { report, summary, generation, owned, input, pack, lineup } = prepare(target, ctx, read, selection => {
    const plan = ctx.channels.planLive!(selection)
    plans.push(checked(selection, plan))
    return plan
  })
  if (pack.version !== 3 || !report.sync || !report.native) return ctx.failure('Sync requires a version 3 baseline')
  if (importing) {
    ctx.heartbeat(95, 'Importing profile, source cache and confirmed identities')
    const revision = state.install(pack)
    return ctx.success('Imported GuideLink baseline. Run a native preview to verify it.', {
      ...target, revision, identities: Object.keys(pack.history).length, aliases: pack.profile.aliases.length,
    })
  }
  if (!plans.length || report.native.differences.length || report.cross_links.length)
    return ctx.failure('Check missing services, native ordering and cross-service links before syncing', automatic ? target : report)

  const { patches, report: metadata, verify } = planMetadata(pack, lineup, input.feeds, input.groups, input.guide, plans)
  const readChannel = (id: number) => ctx.channels.get(id, { with: ['holds', 'revision'] })
  const observation = nextHistory(pack, input.guide, input.feeds, report.names, plans, patches)
  const deferredHistory = observation.status === 'deferred'
  if (deferredHistory && (patches.length || state.needsReview || state.switchingTarget))
    return ctx.failure('Cannot confirm metadata or profile changes. Check Sky identities and preview again.')

  // Bind the review to all decisions and revisions, even unchanged services.
  // Native revisions cover channel inputs, holds, links, owner and ranking.
  const approval = automatic ? undefined : digest([ctx.user!.id, target, state.revision, generation, report.sync.digest,
    report.native, plans, metadata, patches, input.groups, input.guide.map(g => [g.id, g.channel_id, g.icon])])
  const pending = plans.filter(({ plan }) => plan.changed.length || plan.links_changed)
  const overview = {
    ...(automatic && { ...target, mode, blocked: report.native.blocked.length,
      preserved_slots: metadata.preserved_slots.length, review: report.review }),
    ...(deferredHistory && { history_deferred: true }),
  }
  if (mode === 'preview') {
    const notice = deferredHistory ? historyNotice : ''
    if (automatic) {
      // The scheduler has no host dry-run flag. Planning only: even a
      // validation call to updateMany here would be a real database write.
      return ctx.success(summary + ', ' + count(pending.length, 'pending service') + ', ' +
        count(patches.length, 'metadata update') + ' (preview only)' + notice, {
        ...overview, services: pending.length, metadata_updates: patches.length,
      })
    }
    if (patches.length) update(ctx, verify(readChannel, 'review'))
    const services = pending.map(p => p.selection.channel)
    const holds = pending.reduce((n, p) => n + p.selection.hold.length, 0)
    const releases = pending.reduce((n, p) => n + p.selection.candidates.filter(id => owned.has(id)).length, 0)
    // PHP can also quarantine standalone feeds. Never attach one to an
    // unrelated service just to satisfy the native API.
    const deferred = report.sync.quarantine.planned - holds - releases
    const channel_updates = pending.reduce((n, p) => n + p.plan.changed.length, 0)
    return ctx.success(summary + ', ' + count(pending.length, 'service') + ' to apply, ' +
      count(patches.length, 'metadata update') + ', ' + count(deferred, 'deferred hold action') + notice + '. Approval ' + approval,
      { ...report, ...overview, metadata, state_revision: state.revision, approval, services, channel_updates, holds, releases, deferred })
  }
  if (!automatic && approved !== approval)
    return ctx.failure('The approved plan changed. Preview again before syncing.')
  state.unchanged()
  // A partial guide cannot replace the last verified failover baseline.
  const finish = observation.status === 'verified'
    ? state.prepareObservation(observation.history, plannedChains(input.guide, input.feeds, plans))
    : state.unchanged
  // Check revision support before committing a live selection. Applying
  // the selection can change these rows, so never reuse these revisions.
  if (pending.length && patches.length) verify(readChannel, 'review')
  function guard() {
    state.writer()
    checkGeneration(ctx, input, target.epg_id)
  }
  function check(phase: 'placed' | 'written') {
    state.unchanged()
    const current = readGuide(ctx, target.epg_id)
    if (current.generation !== generation || JSON.stringify(current.guide) !== JSON.stringify(input.guide) ||
        JSON.stringify(readGroups(ctx, target.playlist_id)) !== JSON.stringify(input.groups))
      throw new Error('Guide or groups changed')
    guard()
    // Read just the affected rows last, immediately before the single
    // transaction. Avoid scanning the rest of the playlist after reading them.
    return verify(readChannel, phase)
  }
  function metadataBatch() {
    if (!patches.length) return 0
    update(ctx, check('placed'))
    check('written')
    return patches.length
  }
  return apply(ctx, pending, { guard, metadata: metadataBatch, finish }, overview)
}
