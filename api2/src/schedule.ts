import { Busy } from './activity.ts'
import { targetOf } from './baseline.ts'
import type { Context, Target } from './contracts.ts'

type Host = Pick<Context, 'dryRun' | 'success' | 'failure'> & {
  trigger: string
  settings: Record<string, unknown>
}

// The editor queues {source: "schedule"} with dryRun=false even for a
// preview. Never accept a target, mode or approval from a queued payload.
export function scheduled(ctx: Host, payload: unknown,
                          execute: (target: Target, mode: 'preview' | 'apply') => unknown) {
  if (ctx.trigger !== 'schedule' || ctx.dryRun !== false || !payload || typeof payload !== 'object' ||
      !('source' in payload) || payload.source !== 'schedule' || Object.keys(payload).length !== 1)
    return ctx.failure('Only the editor scheduler can start this action')
  const s = ctx.settings
  if (s.schedule_enabled !== true)
    return ctx.success('Scheduled sync is disabled', { skipped: 'disabled' })
  if (s.schedule_mode !== 'preview' && s.schedule_mode !== 'apply')
    return ctx.failure('Choose Preview or Apply for scheduled sync')
  const target = targetOf({
    playlist_id: s.schedule_playlist_id, epg_id: s.schedule_epg_id, region: s.schedule_region,
  })
  try {
    return execute(target, s.schedule_mode)
  } catch (error) {
    if (!(error instanceof Busy)) throw error
    return ctx.success('Scheduled sync skipped. ' + error.message, { ...target, skipped: error.reason })
  }
}
