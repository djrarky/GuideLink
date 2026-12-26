import type { Feed, GuideRow } from './contracts.ts'
import type { Attachments, Coverage } from './availability.ts'
import { previousCoverage, type Observation } from './failover-history.ts'

interface Findings {
  last_coverage?: { revision: number, backup_count: number }
  source_number?: number
  primary_health?: 'failed' | 'unchecked'
  failed_backups?: number[]
  unchecked_backups?: number[]
  missing_measurements?: number[]
  stale_measurements?: number[]
}

export type Issue = Findings & { recommendation: string }

function recommendation(details: Findings, count: number) {
  if (details.last_coverage) return 'lost_last_backup'
  if (details.primary_health === 'failed') return 'primary_failed'
  if (!count) return details.source_number ? 'no_backup_review_candidates' : 'no_backup'
  if (details.failed_backups?.length === count) return 'all_backups_failed'
  if (details.failed_backups) return 'backup_failed'
  if (details.unchecked_backups) return 'backup_unchecked'
  if (details.primary_health) return 'primary_unchecked'
  if (details.stale_measurements || details.missing_measurements) return 'review_measurements'
}

function candidateCounts(uncovered: Set<Coverage>) {
  const counts: Record<string, number> = {}
  for (const source of uncovered) {
    for (const [reason, ids] of Object.entries(source.review)) {
      const key = ['region_unverified', 'missing_service_number', 'numbered_service_conflict'].includes(reason)
        ? reason : 'other'
      counts[key] = (counts[key] ?? 0) + ids.length
    }
  }
  return counts
}

export function failovers(feeds: Feed[], attached: Attachments, reviews: Map<number, Coverage>,
                          guide: GuideRow[], observations: Observation[], days: number, now: number) {
  const previous = previousCoverage(guide, observations)
  const summary = {
    baseline_revisions: observations.map(row => row.revision), max_age_days: days,
    primaries: 0, without_backup: 0, one_backup: 0, multiple_backups: 0,
    lost_last_backup: 0, uncompared_without_backup: 0, without_backup_with_candidates: 0,
    failed_primaries: 0, unchecked_primaries: 0, all_backups_failed: 0,
    attachments: 0, hidden_attachments: 0, stale_primaries: 0,
  }
  const issues = new Map<number, Issue>()
  const uncovered = new Set<Coverage>()
  const backups = new Set<number>(), streams = new Set<number>()
  const failed = new Set<number>(), unchecked = new Set<number>()
  const stale = new Set<number>(), missing = new Set<number>()
  const cutoff = Math.floor(now / 1000) * 1000 - days * 86400000
  for (const primary of feeds) {
    if (!primary.enabled) continue
    const id = primary.id
    const chain = attached.get(id)!
    const count = chain.length
    summary.primaries++
    summary.attachments += count
    summary[count === 0 ? 'without_backup' : count === 1 ? 'one_backup' : 'multiple_backups']++

    const details: Findings = {}
    if (!count) {
      const prior = previous(primary)
      if (!prior) summary.uncompared_without_backup++
      else if (prior.backup_count) {
        summary.lost_last_backup++
        details.last_coverage = prior
      }
      const source = reviews.get(id)
      if (source) {
        summary.without_backup_with_candidates++
        details.source_number = source.number
        uncovered.add(source)
      }
    }
    if (primary.health.live !== true) {
      details.primary_health = primary.health.live === false ? 'failed' : 'unchecked'
      if (details.primary_health === 'failed') summary.failed_primaries++
      else summary.unchecked_primaries++
    }
    for (const backup of chain) {
      backups.add(backup.id)
      if (!backup.enabled) summary.hidden_attachments++
      if (backup.health.live === false) {
        (details.failed_backups ??= []).push(backup.id)
        failed.add(backup.id)
      } else if (backup.health.live === null) {
        (details.unchecked_backups ??= []).push(backup.id)
        unchecked.add(backup.id)
      }
    }
    if (details.failed_backups?.length === count) summary.all_backups_failed++

    for (const stream of [primary, ...chain]) {
      streams.add(stream.id)
      const stamp = stream.health.probed_at
      if (stamp === null) {
        (details.missing_measurements ??= []).push(stream.id)
        missing.add(stream.id)
      } else {
        const time = Date.parse(stamp)
        if (!Number.isFinite(time)) throw new Error('Invalid stream measurement time')
        if (days && time < cutoff) {
          (details.stale_measurements ??= []).push(stream.id)
          stale.add(stream.id)
        }
      }
    }
    if (stale.has(id)) summary.stale_primaries++
    const reason = recommendation(details, count)
    if (reason) issues.set(id, { recommendation: reason, ...details })
  }

  // A shared backup can be attached several times but needs only one probe.
  return { issues, backups, uncovered, summary: {
    ...summary, backup_candidate_counts: candidateCounts(uncovered), distinct_backups: backups.size,
    failed_backups: failed.size, unchecked_backups: unchecked.size, distinct_streams: streams.size,
    missing_measurements: missing.size, stale_measurements: stale.size,
    stale_backups: [...stale].filter(id => backups.has(id)).length,
  } }
}
