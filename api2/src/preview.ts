import type { Baseline, Context, Feed, Group, Groups, GuideRow, Preferences, SyncBaseline, Topology } from './contracts.ts'
import { decide, summarize } from './decisions.ts'
import { verify } from './identity.ts'
import { regionalFeeds } from './regional.ts'
import { SkySource } from './sky.ts'

function pixels(feed: Feed) {
  return (feed.health.video?.width ?? 0) * (feed.health.video?.height ?? 0)
}

function catchup(feed: Feed) {
  return Number(Boolean(feed.catchup && feed.catchup !== '0'))
}

// A projection for the single-playlist, unweighted profile only. Never invoke
// the host's write policy or use its inactive historical links as tie-breaks.
export function project(feeds: Feed[], preferences: Preferences) {
  const current = feeds.find(feed => feed.enabled)
  const activeChain = current ? [current.id, ...current.failover_ids] : []
  const order = new Map(activeChain.map((id, i) => [id, i]))
  const position = (feed: Feed) => order.get(feed.id) ?? Infinity
  const ranked = feeds.slice().sort((a, b) =>
    Number(a.health.live === false) - Number(b.health.live === false) ||
    (preferences.prefer_catchup_as_primary ? catchup(b) - catchup(a) : 0) ||
    (preferences.check_resolution ? pixels(b) - pixels(a) : 0) ||
    position(a) - position(b) || a.id - b.id)
  if (!ranked.length || ranked[0]!.health.live === false) return []
  return ranked.map(feed => feed.id)
}

// Include links owned by inactive feeds. Both endpoints must be accounted
// for before a service can be submitted to the native planner.
function topology(feeds: Feed[], allowUnassigned: boolean) {
  const neighbours = new Map<number, Set<number>>()
  function connect(a: number, b: number) {
    if (!neighbours.has(a)) neighbours.set(a, new Set())
    neighbours.get(a)!.add(b)
  }
  const byId = new Map(feeds.map(feed => [feed.id, feed]))
  const saved: Topology = {}
  const crossLinks: { from: number, to: number, active: boolean }[] = []
  let linkCount = 0
  for (const feed of feeds) {
    const slot = feed.channel
    if (feed.enabled && (slot || !allowUnassigned)) {
      if (!slot || saved[slot]) throw new Error('Missing or duplicate active slot')
      saved[slot] = [feed.id, ...feed.failover_ids]
    }
    const seen = new Set<number>()
    for (const id of feed.failover_ids) {
      if (id === feed.id || seen.has(id)) throw new Error('Invalid failover chain')
      seen.add(id)
      linkCount++
      connect(feed.id, id)
      connect(id, feed.id)
      const backup = byId.get(id)
      if (!backup || slot !== backup.channel || feed.stream_id_custom !== backup.stream_id_custom)
        crossLinks.push({ from: feed.id, to: id, active: feed.enabled })
    }
  }
  return { saved, byId, linkCount, crossLinks, neighbours }
}

type Planner = NonNullable<Context['channels']['planLive']>

function nativeCheck(playlist: number, neighbours: Map<number, Set<number>>, plan: Planner) {
  const report = { planned: 0, link_updates: 0, blocked: [] as number[], differences: [] as number[] }
  function check(channel: number, stream: string, feeds: Feed[], expected: number[]) {
    // Legacy holds have no Rust ownership record. Never ask the host to
    // take over a disabled feed or plan only part of a linked service.
    const candidates = feeds.map(f => f.id)
    const members = new Set(candidates)
    const incomplete = feeds.some(f => f.can_merge !== true ||
      [...neighbours.get(f.id) ?? []].some(id => !members.has(id)))
    if (incomplete || candidates.length > 100) {
      report.blocked.push(channel)
      return
    }
    const result = plan({ playlist_id: playlist, channel, stream_id: stream, candidates, hold: [] })
    if (result.applied !== false || !Array.isArray(result.failovers) || typeof result.links_changed !== 'boolean')
      throw new Error('Invalid live preview response')
    report.planned++
    // Ownership adoption can update storage without changing playback.
    if (result.links_changed) report.link_updates++
    const ranked = [result.primary, ...result.failovers]
    if (ranked.length !== expected.length || ranked.some((id, i) => id !== expected[i])) report.differences.push(channel)
  }
  return { check, report }
}

export function preview(pack: Baseline | SyncBaseline, guide: GuideRow[], feeds: Feed[],
                        preferences: Preferences, hostGroups: Group[], planLive?: Context['channels']['planLive']) {
  if (typeof preferences.check_resolution !== 'boolean' ||
      typeof preferences.prefer_catchup_as_primary !== 'boolean' ||
      preferences.deactivate_failovers !== true)
    throw new Error('Missing or unsupported merge preferences')

  const sync = pack.version === 3 ? decide(pack, guide, feeds, hostGroups) : undefined
  const lineup = sync?.lineup ?? new SkySource(pack.source).channelsForRegion(pack.region, guide)
  const held = new Set(pack.version === 2 ? pack.held : Object.keys(pack.held).map(Number))
  const { saved, byId, linkCount, crossLinks, neighbours } = topology(feeds, !!sync)
  const native = planLive && nativeCheck(pack.playlist_id, neighbours, planLive)
  const deferred = new Set<number>()
  const groups: Groups = new Map()
  const projected: Topology = {}
  const review: Record<string, number> = {}
  let skipped = 0
  let confirmed = 0
  const flag = (reason: string) => { review[reason] = (review[reason] ?? 0) + 1 }

  for (const [i, feed] of feeds.entries()) {
    let slot = feed.channel
    const row = sync?.rows[i]
    if (row) {
      if (row.decision === 'needs_review') flag(row.reason || row.on.split(':')[0] || 'ambiguous')
      if (row.deferred && row.number) deferred.add(row.number)
      if (!row.recover || !row.number) {
        skipped++
        continue
      }
      if (!row.desiredMerge) {
        flag('merge_disabled')
        skipped++
        continue
      }
      slot = row.number
    } else {
      if (held.has(feed.id) || feed.can_merge !== true) {
        if (feed.enabled) flag('ineligible_primary')
        skipped++
        continue
      }
      if (!slot) { flag('unassigned'); continue }
      const reason = verify(feed, lineup.get(slot), pack.history[slot])
      if (reason) { flag(reason); continue }
    }
    const group = groups.get(slot) ?? []
    group.push(feed)
    groups.set(slot, group)
  }

  // A missing row must be visible even when it disappeared from the active
  // chain too. Historical membership never adds a feed to the new plan.
  for (const prior of Object.values(pack.history)) {
    for (const id of Object.keys(prior.confirmed)) {
      if (!byId.has(Number(id))) flag('missing_feed')
    }
  }

  const names: Record<number, string> = {}
  for (const number of deferred) {
    const chain = saved[number]
    if (!chain) continue
    projected[number] = chain
    confirmed += chain.length
    names[number] = lineup.get(number)!.name
  }
  for (const [number, group] of groups) {
    const slot = lineup.get(number)!
    const verified = sync ? group : regionalFeeds(slot, group, pack.source.metadata.region_fields)
    for (const feed of group) if (!verified.includes(feed)) flag('region')
    const ids = project(verified, preferences)
    if (!ids.length) { flag('no_eligible_primary'); continue }
    native?.check(number, slot.stream, verified, ids)
    projected[number] = ids
    confirmed += ids.length
    names[number] = slot.name
  }

  const slots = new Set([...Object.keys(saved), ...Object.keys(projected)].map(Number))
  const changes = [...slots].filter(n => String(saved[n]) !== String(projected[n])).map(n => ({
    number: n, before: saved[n] ?? [], after: projected[n] ?? [],
  }))
  const primaries = Object.keys(projected).length
  return {
    region: pack.region, primaries, failovers: confirmed - primaries, confirmed, skipped,
    inventory: feeds.length, stored_links: linkCount, held: held.size,
    ...(sync && { sync: summarize(sync.rows, feeds) }),
    ...(native && { native: native.report }),
    review, cross_links: crossLinks, changes, names, projected,
  }
}
