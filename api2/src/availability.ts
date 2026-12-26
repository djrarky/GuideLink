import type { Feed } from './contracts.ts'
import { confirmed } from './catalogue.ts'
import type { matchPlaylist } from './decisions.ts'

type Matches = ReturnType<typeof matchPlaylist>
export type Attachments = Map<number, Feed[]>

// Visibility only affects availability. Hidden backups still count for
// protection and their own outgoing links do not extend a primary's chain.
export function availability(feeds: Feed[], attached: Attachments, backups: Set<number>, flagged: Set<number>) {
  const summary = {
    total: feeds.length, enabled: 0, disabled: 0, primary_disabled_with_enabled_fallback: 0,
    scrubber_disabled_no_fallback: 0, disabled_no_fallback: 0, unexplained_disabled_no_fallback: 0,
  }
  const statuses = new Map<number, string>()
  const unexplained: number[] = []
  for (const feed of feeds) {
    const status = feed.enabled ? 'enabled' : attached.get(feed.id)!.some(b => b.enabled)
      ? 'primary_disabled_with_enabled_fallback'
      : flagged.has(feed.id) ? 'scrubber_disabled_no_fallback' : 'disabled_no_fallback'
    statuses.set(feed.id, status)
    summary[status]++
    if (!feed.enabled) summary.disabled++
    if (status === 'disabled_no_fallback' && !feed.held_by_this_plugin && !backups.has(feed.id)) {
      summary.unexplained_disabled_no_fallback++
      unexplained.push(feed.id)
    }
  }
  return { summary, statuses, unexplained }
}

export interface Coverage {
  number: number
  confirmed: number[]
  scrubber_matches: number
  review: Record<string, number[]>
  status: string
}

export function sourceCoverage(feeds: Feed[], attached: Attachments, { lineup, results }: Matches, flagged: Set<number>) {
  const sources = new Map<number, Coverage>()
  for (const number of lineup.keys()) sources.set(number, { number, confirmed: [], scrubber_matches: 0, review: {}, status: '' })
  const reviews = new Map<number, Coverage>()
  const byId = new Map(feeds.map(f => [f.id, f]))
  for (const [index, match] of results.entries()) {
    if (!match.source) continue
    const row = sources.get(match.source.number)!
    const id = feeds[index]!.id
    if (confirmed(match)) {
      row.confirmed.push(id)
      if (flagged.has(id)) row.scrubber_matches++
    } else {
      const reason = match.reason || match.conflict || 'other'
      const ids = row.review[reason] ??= []
      ids.push(id)
    }
  }

  const summary = {
    source_total: sources.size, enabled_coverage: 0, disabled_only_with_enabled_fallback: 0,
    scrubber_disabled_no_fallback: 0, disabled_only_no_fallback: 0, no_iptv_match: 0, needs_review: 0, coverage_percent: 0,
  }
  for (const row of sources.values()) {
    const review = Object.keys(row.review).length > 0
    if (review) for (const id of row.confirmed) reviews.set(id, row)
    const status = !row.confirmed.length ? (review ? 'needs_review' : 'no_iptv_match')
      : row.confirmed.some(id => byId.get(id)!.enabled) ? 'enabled_coverage'
      : row.confirmed.some(id => attached.get(id)!.some(b => b.enabled)) ? 'disabled_only_with_enabled_fallback'
      : row.scrubber_matches ? 'scrubber_disabled_no_fallback' : 'disabled_only_no_fallback'
    row.status = status
    summary[status]++
  }
  if (sources.size) summary.coverage_percent = Math.round(10000 * summary.enabled_coverage / sources.size) / 100
  return { summary, sources, reviews }
}
