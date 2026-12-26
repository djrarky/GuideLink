import filters from '../../src/Sources/Countries/UK/filters.json'
import { sha256 } from '@noble/hashes/sha2.js'
import { bytesToHex } from '@noble/hashes/utils.js'
import type { Feed, Group, GuideRow, Profile, SyncBaseline } from './contracts.ts'
import { confirmed, type Match } from './catalogue.ts'
import { matcher } from './matcher.ts'
import { streamId, title } from './names.ts'
import { SkySource, type Service } from './sky.ts'

export const groupKey = (s: string) => s.replace(/\s+/g, ' ').trim().toLowerCase()
const patterns = (values: string[]) => values.filter(Boolean).map(pattern => new RegExp(pattern, 'iu'))
const nonLinearGroups = patterns(filters.non_linear_group_regex)
const nonLinearTitles = patterns(filters.non_linear_title_regex)

export function preservedGroup(profile: Profile) {
  const regex = patterns(profile.preserve_group_name_regex)
  return (name: string) => profile.preserve_groups.includes(name) || regex.some(r => r.test(name))
}

function scope(profile: Profile, lineup: Map<number, Service>, groups: Group[]) {
  const names = new Map(groups.map(g => [g.id, g.name]))
  const managed = new Set([...lineup.values()].map(s => groupKey(s.category)).filter(Boolean))
  const preserveGroup = preservedGroup(profile)
  const preserveTitle = patterns(profile.preserve_channel_title_regex)
  const excluded = patterns(profile.exclude_group_regex)
  const prefixes = profile.include_group_prefixes.filter(Boolean)
  return (feed: Feed) => {
    const group = names.get(feed.group_id ?? 0) || (feed.group_internal ?? feed.group ?? '')
    const label = title(feed)
    if (preserveGroup(group)) return 'group_preserved'
    if (preserveTitle.some(r => r.test(label))) return 'title_preserved'
    if (prefixes.length && !prefixes.some(p => group.startsWith(p)) &&
        !(profile.include_managed_groups && managed.has(groupKey(group)))) return 'group_prefix'
    if (excluded.some(r => r.test(group))) return 'group_excluded'
    if (/^\s*([#*=~_-])\1+\s*.+?\s*\1{2,}\s*$/u.test(label)) return 'provider_heading'
    if (nonLinearGroups.some(r => r.test(group))) return 'non_linear_group'
    if (nonLinearTitles.some(r => r.test(label))) return 'non_linear_title'
    return ''
  }
}

const uncertain = (m: Match) => m.reason === 'fingerprint_unverified' || m.reason === 'alias_unverified'
const preserved = (m: Match) => uncertain(m) || m.reason === 'group_preserved' || m.reason === 'title_preserved'

function quarantine(feed: Feed, m: Match, held: boolean, enabled: boolean, linked: boolean) {
  if (m.reason === 'merge_disabled') return ''
  const waiting = held && uncertain(m)
  if (preserved(m) && !waiting) return ''
  if (enabled && (waiting || !confirmed(m))) {
    if (held && !feed.enabled && !feed.can_merge && !linked) return ''
    return 'quarantine'
  }
  return held && (!enabled || confirmed(m)) ? 'release' : ''
}

export interface DecisionRow {
  id: number
  decision: Match['decision']
  number: number | ''
  name: string
  on: string
  reason: string
  deferred: boolean
  score: Match['score']
  tier: Match['tier']
  action: 'quarantine' | 'release' | ''
  recover: boolean
  desiredMerge: boolean | null
}

// Compare every stream offline without saving thousands of feed records in
// the editor's run history. Hash a fixed column order, including no-ops.
export function decisionDigest(rows: DecisionRow[]) {
  return digest(rows.map(r => [
    r.id, r.decision, r.number, r.name, r.on, r.reason, r.deferred, r.score, r.tier, r.action, r.recover, r.desiredMerge,
  ]))
}

export function digest(value: unknown) {
  const text = JSON.stringify(value).replace(/[^\x00-\x7f]/g, c => '\\u' + c.charCodeAt(0).toString(16).padStart(4, '0'))
  return bytesToHex(sha256(Uint8Array.from(text, c => c.charCodeAt(0))))
}

export function nativeHolds(feeds: Feed[]) {
  // Only the editor can grant recovery. The PHP baseline is historical
  // evidence and must never recreate a hold the user has taken back.
  const owned: SyncBaseline['held'] = {}
  for (const f of feeds) {
    if (typeof f.held_by_this_plugin !== 'boolean' ||
        (f.held_by_this_plugin && (f.can_merge !== false || f.enabled !== false)))
      throw new Error('Missing or inconsistent live hold ownership')
    if (f.held_by_this_plugin) owned[f.id] = true
  }
  return owned
}

export function matchPlaylist(pack: SyncBaseline, guide: GuideRow[], feeds: Feed[], groups: Group[]) {
  const lineup = new SkySource(pack.source).channelsForRegion(pack.region, guide, pack.profile)
  const exclude = scope(pack.profile, lineup, groups)
  const match = matcher(lineup, pack)
  const local = new Set<number>()
  const linked = new Set<number>()
  const deferred = new Set<string>()
  const results: Match[] = []
  const regional = new Map<Match, { local: boolean, fallback: boolean }>()
  for (const feed of feeds) {
    if (feed.failover_ids.length) linked.add(feed.id)
    for (const id of feed.failover_ids) linked.add(id)
    // A disabled feed without our native hold cannot be reclaimed, even
    // with an exact match. Keep it out of the regional fallback decision.
    const reason = feed.held_by_this_plugin === false && feed.can_merge !== true
      ? 'merge_disabled' : exclude(feed)
    if (reason) {
      results.push({ decision: 'excluded', on: '', reason, score: '', tier: '' })
      continue
    }
    const candidate = match(feed)
    results.push(candidate.result)
    if (candidate.regional) {
      regional.set(candidate.result, candidate.regional)
      if (candidate.regional.local && feed.health.live !== false) local.add(candidate.result.source!.number)
    }
  }

  // The complete playlist decides whether a generic regional fallback can
  // be admitted. An unresolved linked member defers its whole service.
  for (const [i, m] of results.entries()) {
    const feed = feeds[i]!
    const area = regional.get(m)
    if (area && !area.local && (!area.fallback || local.has(m.source!.number))) {
      m.decision = 'needs_review'
      m.reason = 'region_unverified'
    }
    if (preserved(m) && !Object.hasOwn(pack.held, feed.id) && linked.has(feed.id) &&
        m.source?.stream && streamId(feed) === m.source.stream)
      deferred.add(m.source.stream)
  }

  return { lineup, results, linked, deferred }
}

export function decide(pack: SyncBaseline, guide: GuideRow[], feeds: Feed[], groups: Group[]) {
  const { lineup, results, linked, deferred } = matchPlaylist(pack, guide, feeds, groups)
  const rows = results.map((m, i): DecisionRow => {
    const f = feeds[i]!
    const held = Object.hasOwn(pack.held, f.id)
    const action = quarantine(f, m, held, pack.profile.disable_other_groups, linked.has(f.id))
    const wait = confirmed(m) && deferred.has(m.source!.stream)
    return {
      id: f.id, decision: m.decision, number: m.source?.number ?? '', name: m.source?.name ?? '',
      on: m.on, reason: m.reason, deferred: wait, score: m.score, tier: m.tier, action,
      recover: confirmed(m) && !wait,
      desiredMerge: action === 'quarantine' ? false : action === 'release' ? !!(f.can_merge || pack.held[f.id]) : f.can_merge,
    }
  })
  return { lineup, rows }
}

export function summarize(rows: DecisionRow[], feeds: Feed[]) {
  const totals = { in_scope: 0, matched: 0, needs_review: 0, unmatched: 0, excluded: 0 }
  const quarantine = { planned: 0, quarantine: 0, release: 0, to_disable: 0, failover_links_to_remove: 0 }
  const recovery = { candidates: 0, deferred: 0 }
  const held = new Set<number>()
  for (const [i, row] of rows.entries()) {
    if (row.decision !== 'excluded') totals.in_scope++
    if (row.decision === 'auto_apply' || row.decision === 'fingerprint') totals.matched++
    else totals[row.decision]++
    if (row.recover) recovery.candidates++
    if (row.deferred) recovery.deferred++
    if (row.action) {
      quarantine.planned++
      quarantine[row.action]++
      if (row.action === 'quarantine') {
        held.add(row.id)
        if (feeds[i]!.enabled) quarantine.to_disable++
      }
    }
  }
  for (const feed of feeds) {
    for (const id of feed.failover_ids) {
      if (held.has(id) || held.has(feed.id)) quarantine.failover_links_to_remove++
    }
  }
  return { totals, quarantine, recovery, digest: decisionDigest(rows) }
}
