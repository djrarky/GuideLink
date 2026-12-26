// Separate entrypoint for the manually operated editor build. No hooks,
// schedule, generic channel updates or persistent copies of native plans.
import type { Context, LivePlan, Selection, Target } from './contracts.ts'
import { digest } from './decisions.ts'
import { fromFile, targetOf } from './baseline.ts'
import { nextHistory, validHistory } from './history.ts'
import { openTarget } from './storage.ts'
import { refresh, type RefreshContext } from './refresh.ts'
import { prepare } from './plugin.ts'

interface SyncContext extends RefreshContext {
  trigger: string
  channels: Context['channels'] & {
    applyLive(selection: Selection, revision: string): LivePlan
  }
}
interface ServicePlan {
  selection: Selection
  plan: LivePlan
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

function apply(ctx: SyncContext, pending: ServicePlan[], finish: () => void) {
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
  try {
    ctx.heartbeat(99, 'Checking service history')
    finish()
  } catch {
    return ctx.failure('Live selections completed but service history was not confirmed. Preview again.', { applied, rows })
  }
  return ctx.success(count(applied.length, 'service') + ' applied, ' + count(rows, 'channel record') + ' updated',
    { applied, rows, link_updates: pending.filter(p => p.plan.links_changed).length })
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
  const { report, summary, generation, owned, input, pack } = prepare(target, ctx, read, selection => {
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

  // Bind the review to all decisions and revisions, even unchanged services.
  // Native revisions cover channel inputs, holds, links, owner and ranking.
  const approval = digest([ctx.user!.id, target, state.revision, generation, report.sync.digest, report.native, plans])
  const pending = plans.filter(({ plan }) => plan.changed.length || plan.links_changed)
  if (preview) {
    const services = pending.map(p => p.selection.channel)
    const holds = pending.reduce((n, p) => n + p.selection.hold.length, 0)
    const releases = pending.reduce((n, p) => n + p.selection.candidates.filter(id => owned.has(id)).length, 0)
    // PHP can also quarantine standalone feeds. Never attach one to an
    // unrelated service just to satisfy the native API.
    const deferred = report.sync.quarantine.planned - holds - releases
    const channel_updates = pending.reduce((n, p) => n + p.plan.changed.length, 0)
    return ctx.success(summary + ', ' + count(pending.length, 'service') + ' to apply, ' +
      count(deferred, 'deferred hold action') + '. Approval ' + approval,
      { ...report, state_revision: state.revision, approval, services, channel_updates, holds, releases, deferred })
  }
  if (payload.approval !== approval)
    return ctx.failure('The approved plan changed. Preview again before syncing.')
  const history = report.native.blocked.length ? pack.history :
    nextHistory(pack, input.guide, input.feeds, report.names, plans.map(p => p.selection))
  state.unchanged()
  return apply(ctx, pending, state.prepareObservation(history))
}
