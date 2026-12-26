// Separate entrypoint for the manually operated editor build. No hooks,
// schedule or persistent copies of native plans.
import type { Context, LivePlan, Selection, ServicePlan, Target } from './contracts.ts'
import { digest } from './decisions.ts'
import { fromFile, targetOf } from './baseline.ts'
import { nextHistory, validHistory } from './history.ts'
import { openTarget } from './storage.ts'
import { refresh, type RefreshContext } from './refresh.ts'
import { planMetadata, type Patch } from './metadata.ts'
import { prepare, snapshot } from './plugin.ts'

interface SyncContext extends RefreshContext {
  trigger: string
  channels: Context['channels'] & {
    updateMany(rows: Patch[]): { updated: number, dry_run: boolean }
    applyLive(selection: Selection, revision: string): LivePlan
  }
}

function update(ctx: SyncContext, patches: Patch[]) {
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

function apply(ctx: SyncContext, pending: ServicePlan[], metadata: () => number, finish: () => void) {
  const applied: number[] = []
  let rows = 0
  for (const { selection, plan } of pending) {
    const slot = selection.channel
    try {
      ctx.heartbeat(85 + Math.floor(14 * applied.length / pending.length), 'Applying live channel ' + slot)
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
    updated = metadata()
  } catch {
    return ctx.failure('Channel metadata was not confirmed. Inspect the applied services and preview again.', { applied, rows })
  }
  try {
    finish()
  } catch {
    return ctx.failure('Live selections completed but service history was not confirmed. Preview again.', { applied, rows })
  }
  return ctx.success(count(applied.length, 'service') + ' applied, ' + count(rows, 'channel record') + ' updated' +
    (updated ? ', metadata updated on ' + count(updated, 'stream') : ''),
    { applied, rows, ...(updated && { metadata_updates: updated }), link_updates: pending.filter(p => p.plan.links_changed).length })
}

export function runAction(action: string, payload: Target & { approval?: string }, ctx: SyncContext) {
  const preview = action === 'preview' && ctx.dryRun === true
  const sync = action === 'sync' && ctx.dryRun === false
  const refreshing = action === 'refresh' && ctx.dryRun === false
  const importing = action === 'import_baseline' && ctx.dryRun === false
  if (ctx.trigger !== 'manual' || (!preview && !sync && !importing && !refreshing)) return ctx.failure('Use a manual import, refresh, preview or sync action')
  if (!ctx.channels?.planLive || (sync && !ctx.channels.applyLive))
    return ctx.failure('The editor needs the native live selection API')
  if (sync && (typeof payload.approval !== 'string' || !/^[0-9a-f]{64}$/.test(payload.approval)))
    return ctx.failure('Supply the approval code from a fresh preview')

  const target = targetOf(payload)
  const state = openTarget(ctx, target, importing)
  if (refreshing) return refresh(ctx, target, state)
  const load = importing ? fromFile(ctx, target) : state.load
  const read = () => {
    const pack = load()
    if (pack?.version === 3 && !validHistory(pack.history)) throw new Error('Invalid Sky identity history')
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
    return ctx.failure('Check missing services, native ordering and cross-service links before syncing', report)

  const { patches, report: metadata, verify } = planMetadata(pack, lineup, input.feeds, input.groups, input.guide, plans)
  const history = nextHistory(pack, input.guide, input.feeds, report.names, plans, patches)
  if (patches.length && history === pack.history)
    return ctx.failure('Cannot verify metadata ownership with the current guide. Preview again after checking identities.')

  // Bind the review to all decisions and revisions, even unchanged services.
  // Native revisions cover channel inputs, holds, links, owner and ranking.
  const approval = digest([ctx.user!.id, target, state.revision, generation, report.sync.digest,
    report.native, plans, metadata, patches, input.groups, input.guide.map(g => [g.id, g.channel_id, g.icon])])
  const pending = plans.filter(({ plan }) => plan.changed.length || plan.links_changed)
  if (preview) {
    if (patches.length) update(ctx, patches) // The editor validates foreign keys in dry-run mode.
    const services = pending.map(p => p.selection.channel)
    const holds = pending.reduce((n, p) => n + p.selection.hold.length, 0)
    const releases = pending.reduce((n, p) => n + p.selection.candidates.filter(id => owned.has(id)).length, 0)
    // PHP can also quarantine standalone feeds. Never attach one to an
    // unrelated service just to satisfy the native API.
    const deferred = report.sync.quarantine.planned - holds - releases
    const channel_updates = pending.reduce((n, p) => n + p.plan.changed.length, 0)
    return ctx.success(summary + ', ' + count(pending.length, 'service') + ' to apply, ' +
      count(patches.length, 'metadata update') + ', ' + count(deferred, 'deferred hold action') + '. Approval ' + approval,
      { ...report, metadata, state_revision: state.revision, approval, services, channel_updates, holds, releases, deferred })
  }
  if (payload.approval !== approval)
    return ctx.failure('The approved plan changed. Preview again before syncing.')
  state.unchanged()
  const finish = state.prepareObservation(history)
  // updateMany has no revision argument. Recheck after live selections and
  // verify the sparse batch before publishing any new ownership evidence.
  function check(written: boolean) {
    const current = snapshot(ctx, pack)
    if (current.generation !== generation || JSON.stringify(current.guide) !== JSON.stringify(input.guide) ||
        JSON.stringify(current.groups) !== JSON.stringify(input.groups))
      throw new Error('Guide or groups changed')
    verify(current.feeds, written)
    state.unchanged()
  }
  return apply(ctx, pending, () => {
    if (!patches.length) return 0
    check(false)
    update(ctx, patches)
    check(true)
    return patches.length
  }, finish)
}
