import type { Feed, SyncBaseline, Target } from './contracts.ts'
import { targetOf, validate } from './baseline.ts'
import { matchPlaylist, nativeHolds } from './decisions.ts'
import { snapshot } from './plugin.ts'
import { openTarget, type StorageContext } from './storage.ts'
import { availability, sourceCoverage, type Attachments, type Coverage } from './availability.ts'
import { failovers, type Issue } from './failovers.ts'

interface CheckContext extends StorageContext {
  channels: StorageContext['channels'] & {
    get(id: number, options: { with: ['health'] }): Feed | null
  }
}

function number(value: unknown, min: number, max: number) {
  const n = typeof value === 'string' && /^\d+$/.test(value) ? Number(value) : value
  if (typeof n !== 'number' || !Number.isSafeInteger(n) || n < min || n > max)
    throw new Error('Invalid measurement age or Sky number')
  return n
}

type History = 'included' | 'disabled' | 'unavailable'

function inventory(ctx: CheckContext, pack: SyncBaseline, mode: History | 'auto') {
  let history: History = mode === 'auto' ? 'included' : mode
  const input = snapshot(ctx, pack, filter => {
    if (history !== 'included') return ctx.channels.list(filter)
    // Only the initial page may negotiate support. A failed or incomplete
    // recheck must never turn an existing failure into a clean result.
    let page: Feed[]
    try {
      page = ctx.channels.list({ ...filter, with: ['health', 'failovers', 'holds', 'scrubber_history'] })
    } catch (error) {
      if (mode !== 'auto' || filter.after_id !== 0 || !(error instanceof Error) ||
          error.message !== `Channels can't be read with "scrubber_history".`) throw error
      history = 'unavailable'
      return ctx.channels.list(filter)
    }
    if (page.some(f => typeof f.failed_in_retained_logs !== 'boolean'))
      throw new Error('Incomplete scrubber history')
    return page
  })
  // The editor also allows a backup from another playlist owned by this
  // user. Only request linked IDs absent from the selected playlist.
  const known = new Set(input.feeds.map(f => f.id))
  const external: Feed[] = []
  for (const feed of input.feeds) {
    for (const id of feed.failover_ids) {
      if (!Number.isSafeInteger(id) || id < 1) throw new Error('Invalid backup ID')
      if (known.has(id)) continue
      known.add(id)
      const backup = ctx.channels.get(id, { with: ['health'] })
      if (!backup || backup.is_vod) continue
      if (backup.id !== id || backup.is_vod !== false || typeof backup.enabled !== 'boolean' ||
          ![true, false, null].includes(backup.health?.live))
        throw new Error('Unexpected linked channel')
      external.push(backup)
    }
  }
  return { ...input, external, history }
}

function attachments(feeds: Feed[], external: Feed[]): Attachments {
  const byId = new Map([...feeds, ...external].map(feed => [feed.id, feed]))
  return new Map(feeds.map(feed => {
    const backups: Feed[] = []
    for (const id of new Set(feed.failover_ids)) {
      const backup = byId.get(id)
      if (id !== feed.id && backup) backups.push(backup)
    }
    return [feed.id, backups]
  }))
}

// The host saves the result twice (run and log). Keep totals complete,
// bound every list and never emit provider labels, URLs or fingerprints.
function sample<T>(items: T[], limit = 120) {
  return { total: items.length, items: items.slice(0, limit) }
}

function candidates(row: Coverage) {
  return Object.entries(row.review).flatMap(([reason, ids]) => ids.map(id => ({ number: row.number, id, reason })))
}

function findings(issue: Issue) {
  const { failed_backups, unchecked_backups, stale_measurements, missing_measurements, ...rest } = issue
  return {
    ...rest,
    failed_backups: failed_backups && sample(failed_backups),
    unchecked_backups: unchecked_backups && sample(unchecked_backups),
    stale_measurements: stale_measurements && sample(stale_measurements),
    missing_measurements: missing_measurements && sample(missing_measurements),
  }
}

export function checkChannels(ctx: CheckContext, payload: Target & Record<string, unknown>) {
  const target = targetOf(payload)
  const days = number(payload.max_age_days ?? 30, 0, 365)
  const slot = payload.channel_number == null || payload.channel_number === '' ? null
    : number(payload.channel_number, 1, 99999)
  const state = openTarget(ctx, target, false)
  const pack = validate(state.load(), target)
  if (pack.version !== 3) throw new Error('Check Channels needs a native profile')
  ctx.heartbeat(10, 'Reading saved channels and backup links')
  const logs = payload.include_scrubber_logs ?? 'yes'
  if (logs !== 'yes' && logs !== 'no') throw new Error('Invalid scrubber history option')
  const input = inventory(ctx, pack, logs === 'yes' ? 'auto' : 'disabled')
  const { feeds, guide, groups, external } = input
  ctx.heartbeat(35, 'Checking availability against the cached Sky lineup')
  const matches = matchPlaylist({ ...pack, held: nativeHolds(feeds) }, guide, feeds, groups)
  const attached = attachments(feeds, external)
  const flagged = new Set(input.history === 'included' ? feeds.filter(f => f.failed_in_retained_logs).map(f => f.id) : [])
  const coverage = sourceCoverage(feeds, attached, matches, flagged)
  const report = failovers(feeds, attached, coverage.reviews, guide, state.observations, days, Date.now())
  const live = availability(feeds, attached, report.backups, flagged)

  ctx.heartbeat(80, 'Checking for concurrent changes')
  if (JSON.stringify(input) !== JSON.stringify(inventory(ctx, pack, input.history)) ||
      JSON.stringify(pack) !== JSON.stringify(state.load()))
    throw new Error('Inputs changed during Check Channels. Retry when idle.')

  const known = input.history !== 'unavailable'
  function totals<T extends { scrubber_disabled_no_fallback: number }>(summary: T) {
    const { scrubber_disabled_no_fallback, ...rest } = summary
    return known ? summary : rest
  }
  const gaps = [...coverage.sources.values()].filter(row => row.status !== 'enabled_coverage')
    .sort((a, b) => a.number - b.number)
  const reasons = new Map<string, (number | null)[]>()
  const details = []
  for (const feed of feeds) {
    const issue = report.issues.get(feed.id)
    if (issue) {
      const numbers = reasons.get(issue.recommendation) ?? []
      numbers.push(feed.channel)
      reasons.set(issue.recommendation, numbers)
    }
    if (slot && feed.enabled && feed.channel === slot) {
      details.push({
        primary: feed.id, backups: sample(attached.get(feed.id)!.map(b => b.id)),
        ...(issue && findings(issue)),
      })
    }
  }
  const source = slot && coverage.sources.get(slot)
  const f = report.summary
  const history = input.history === 'included'
    ? live.summary.scrubber_disabled_no_fallback + ' disabled with a recorded scrubber failure and no enabled fallback. '
    : 'Scrubber history ' + input.history + '. '
  const baseline = f.baseline_revisions.length ? f.lost_last_backup + ' lost their last backup.' : 'No sync baseline yet.'
  const failed = f.failed_backups + (f.failed_backups === 1 ? ' failed backup' : ' failed backups')
  return ctx.success(live.summary.enabled + ' enabled, ' + live.summary.disabled + ' disabled. ' +
    history + coverage.summary.enabled_coverage + '/' + coverage.summary.source_total + ' Sky slots covered. ' +
    f.without_backup + ' without backups, ' + failed + ', ' + f.stale_measurements + ' stale and ' +
    f.missing_measurements + ' missing measurements. ' + baseline, {
    ...target, availability: totals(live.summary), source_coverage: totals(coverage.summary), failover: f,
    scrubber_history: input.history, unexplained: sample(live.unexplained),
    source_gaps: sample(gaps.map(({ number, status }) => ({ number, status }))),
    recommendations: Object.fromEntries([...reasons].map(([reason, numbers]) => [reason, sample(numbers)])),
    backup_candidates: sample([...report.uncovered].flatMap(candidates)),
    ...(slot && { channel: {
      number: slot, status: source ? source.status : 'outside_lineup', chains: sample(details, 5),
      ...(known && source && { scrubber_matches: source.scrubber_matches }),
      matches: sample(source ? source.confirmed.map(id => ({
        id, status: live.statuses.get(id), ...(known && { scrubber_flagged: flagged.has(id) }),
      })) : []),
      review: sample(source ? candidates(source) : []),
    } }),
  })
}
