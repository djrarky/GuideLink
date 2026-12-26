import type { Feed, Group, GuideRow, ServicePlan, SyncBaseline } from './contracts.ts'
import { groupKey, preservedGroup } from './decisions.ts'
import { channelSort } from './services.ts'
import type { Service } from './sky.ts'

const columns = ['name_custom', 'title_custom', 'group_id', 'epg_channel_id'] as const
type Field = typeof columns[number]
export type MetadataFeed = Omit<Feed, 'health' | 'failover_ids'> & { revision: string }
export type GuardedPatch = Patch & { if_revision: string }
export type Patch = { id: number } & Partial<Pick<Feed, Field>>

function totals() {
  return { correct: 0, change: 0, preserved: 0, unavailable: 0 }
}

// Group administration is outside API 2.1. Match only unique usable targets
// and report the source order without moving or renaming anyone's groups.
function destinations(pack: SyncBaseline, groups: Group[]) {
  const keep = preservedGroup(pack.profile)
  const categories = new Map<string, number | undefined>()
  const review: { category: string, position: number, reason: string }[] = []
  for (const { category } of pack.source.entries) {
    const key = groupKey(category)
    if (!key || categories.has(key)) continue
    const matches = groups.filter(g => groupKey(g.name) === key)
    const group = matches[0]
    const position = categories.size + 1
    let reason = ''
    if (!group) reason = 'missing'
    else if (matches.length !== 1) reason = 'ambiguous'
    else if (keep(group.name) || !group.custom) reason = 'preserved'
    else if (!group.enabled || group.is_merged !== false || group.parent_id !== null) reason = 'inactive_or_merged'
    categories.set(key, reason ? undefined : group?.id)
    if (!reason && Number(group?.sort_order) !== position) reason = 'order'
    if (reason) review.push({ category, position, reason })
  }
  return { categories, order: { total: categories.size, correct: categories.size - review.length, review } }
}

function associations(guide: GuideRow[]) {
  // The editor stores the row ID, not the XMLTV ID. Even an unnumbered
  // duplicate elsewhere in the imported guide makes a lookup unsafe.
  const links = new Map<string, number | undefined>()
  for (const row of guide) {
    const key = row.channel_id.trim()
    links.set(key, links.has(key) ? undefined : row.id)
  }
  return links
}

// Only the unmodified provider group of a first-time assignment is a
// default. A later move back to the provider group is a manual choice.
function originalGroup(feed: Feed, group?: Group) {
  return group?.custom === false && group.is_merged === false && group.parent_id === null &&
    feed.stream_id_custom === null && feed.sort === null &&
    feed.name_custom === null && feed.title_custom === null &&
    feed.group_internal === group.name && (feed.group == null || feed.group === group.name)
}

export function planMetadata(pack: SyncBaseline, lineup: Map<number, Service>, feeds: Feed[],
                             groups: Group[], guide: GuideRow[], plans: ServicePlan[]) {
  const { categories, order } = destinations(pack, groups)
  const links = associations(guide)
  const byId = new Map(feeds.map(f => [f.id, f]))
  const groupById = new Map(groups.map(g => [g.id, g]))
  const known = new Set(Object.values(pack.history).flatMap(s => Object.keys(s.confirmed).map(Number)))
  const fields = { name_custom: totals(), title_custom: totals(), group_id: totals(),
    epg_channel_id: totals(), sort: totals() }
  const patches: Patch[] = []
  const slots = new Set<number>()
  const preserved = new Set<number>()
  const expected = new Map<number, Feed>()
  let checked = 0

  for (const { selection, plan } of plans) {
    const slot = lineup.get(selection.channel)!
    const previous = pack.history[slot.number]
    const same = previous && !previous.missing && previous.sid === slot.serviceId && previous.stream_id === slot.stream
    const name = slot.guideOnly ? undefined : slot.name
    const group = slot.guideOnly ? undefined : categories.get(groupKey(slot.category))
    const epg = links.get(selection.stream_id)
    for (const id of selection.candidates) {
      const feed = byId.get(id)!
      checked++
      const sort = channelSort(slot.number, id === plan.primary)
      if (Number(feed.sort) === Number(sort)) fields.sort.correct++
      else {
        fields.sort.change++
        slots.add(slot.number)
      }

      const prior = previous?.confirmed[id]
      const managed = same && prior?.fingerprint === feed.fingerprint ? prior.managed : undefined
      const first = !known.has(id)
      const providerGroup = first && originalGroup(feed, groupById.get(feed.group_id ?? 0))
      const patch: Patch = { id }
      function consider<K extends Field>(key: K, target: NonNullable<Feed[K]> | undefined) {
        const count = fields[key]
        const current = feed[key]
        if (target === undefined) count.unavailable++
        else if (current === target) count.correct++
        // Never infer ownership from equal labels or a channel number. On a
        // known feed even an empty value can be a deliberate manual clear.
        else if (slot.serviceId && ((current === null && first) || (key === 'group_id' && providerGroup) ||
                 (current != null && managed?.[key] === current))) {
          Object.assign(patch, { [key]: target })
          count.change++
        } else {
          count.preserved++
          preserved.add(slot.number)
        }
      }
      consider('name_custom', name)
      consider('title_custom', name)
      consider('group_id', group)
      consider('epg_channel_id', epg)
      if (Object.keys(patch).length > 1) {
        expected.set(id, { ...feed, channel: slot.number, stream_id_custom: slot.stream, sort, enabled: id === plan.primary })
        patches.push(patch)
        slots.add(slot.number)
      }
    }
  }
  const report = { checked, fields, group_order: order, updates: patches.length,
    slots: [...slots], preserved_slots: [...preserved] }

  // Only live placement may change eligibility and holds. Always take the
  // revision from the same read as the values we checked.
  function verify(read: (id: number) => MetadataFeed | null, phase: 'review' | 'placed' | 'written') {
    return patches.map(patch => {
      const feed = read(patch.id)
      const prior = phase === 'review' ? byId.get(patch.id)! : expected.get(patch.id)!
      const values = phase === 'written' ? { ...prior, ...patch } : prior
      if (!feed || typeof feed.revision !== 'string' || !/^[0-9a-f]{64}$/.test(feed.revision))
        throw new Error('The editor must supply channel revisions for metadata updates')
      if (feed.id !== patch.id || feed.playlist_id !== prior.playlist_id || feed.is_vod !== false ||
          feed.can_merge !== (phase === 'review' ? prior.can_merge : true) ||
          feed.held_by_this_plugin !== (phase === 'review' ? prior.held_by_this_plugin : false) ||
          (phase !== 'written' && patch.group_id !== undefined && feed.group !== prior.group) ||
          feed.fingerprint !== prior.fingerprint || feed.title !== prior.title || feed.name !== prior.name ||
          feed.stream_id !== prior.stream_id || feed.stream_id_custom !== prior.stream_id_custom ||
          feed.channel !== prior.channel || feed.enabled !== prior.enabled || Number(feed.sort) !== Number(prior.sort) ||
          feed.group_internal !== prior.group_internal || columns.some(key => feed[key] !== values[key]))
        throw new Error('Channel metadata changed')
      return { ...patch, if_revision: feed.revision }
    })
  }
  return { patches, report, verify }
}
