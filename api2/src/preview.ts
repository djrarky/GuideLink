import type { Baseline, Feed, Groups, GuideRow, Preferences, Topology } from './contracts.ts'
import { verify } from './identity.ts'
import { regionalFeeds } from './regional.ts'
import { SkySource } from './sky.ts'

function pixels(feed: Feed) {
  return (feed.video?.width ?? 0) * (feed.video?.height ?? 0)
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
    Number(a.last_scrubber_live === false) - Number(b.last_scrubber_live === false) ||
    (preferences.prefer_catchup_as_primary ? catchup(b) - catchup(a) : 0) ||
    (preferences.check_resolution ? pixels(b) - pixels(a) : 0) ||
    position(a) - position(b) || a.id - b.id)
  if (!ranked.length || ranked[0]!.last_scrubber_live === false) return []
  return ranked.map(feed => feed.id)
}

export function preview(pack: Baseline, guide: GuideRow[], feeds: Feed[], preferences: Preferences) {
  if (typeof preferences.check_resolution !== 'boolean' ||
      typeof preferences.prefer_catchup_as_primary !== 'boolean' ||
      preferences.deactivate_failovers !== true)
    throw new Error('Missing or unsupported merge preferences')

  const lineup = new SkySource(pack.source).channelsForRegion(pack.region, guide)
  const held = new Set(pack.held)
  const byId = new Map(feeds.map(feed => [feed.id, feed]))
  const groups: Groups = new Map()
  const saved: Topology = {}
  const projected: Topology = {}
  const review: Record<string, number> = {}
  const crossLinks: { from: number, to: number, active: boolean }[] = []
  let linkCount = 0
  let skipped = 0
  let confirmed = 0
  const flag = (reason: string) => { review[reason] = (review[reason] ?? 0) + 1 }

  for (const feed of feeds) {
    const slot = feed.channel
    if (feed.enabled) {
      if (!slot || saved[slot]) throw new Error('Missing or duplicate active slot')
      saved[slot] = [feed.id, ...feed.failover_ids]
    }
    const seen = new Set<number>()
    for (const id of feed.failover_ids) {
      if (id === feed.id || seen.has(id)) throw new Error('Invalid failover chain')
      seen.add(id)
      linkCount++
      const backup = byId.get(id)
      if (!backup || slot !== backup.channel || feed.stream_id_custom !== backup.stream_id_custom)
        crossLinks.push({ from: feed.id, to: id, active: feed.enabled })
    }
    if (held.has(feed.id) || feed.can_merge !== true) {
      if (feed.enabled) flag('ineligible_primary')
      skipped++
      continue
    }
    if (!slot) { flag('unassigned'); continue }
    const reason = verify(feed, lineup.get(slot), pack.history[slot])
    if (reason) { flag(reason); continue }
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
  for (const [number, group] of groups) {
    const slot = lineup.get(number)!
    const verified = regionalFeeds(slot, group, pack.source.metadata.region_fields)
    for (const feed of group) if (!verified.includes(feed)) flag('region')
    const ids = project(verified, preferences)
    if (!ids.length) { flag('no_eligible_primary'); continue }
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
    review, cross_links: crossLinks, changes, names, projected,
  }
}
