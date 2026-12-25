import type { Context, Feed, Topology } from './contracts.ts'
import type { DecisionRow } from './decisions.ts'
import type { Service } from './sky.ts'

// Only the editor can alter the membership of a service. A quarantine
// must belong to an existing, identified slot with a surviving candidate.
export function nativeCheck(playlist: number, neighbours: Map<number, Set<number>>, saved: Topology,
                            plan: NonNullable<Context['channels']['planLive']>) {
  const report = { protected: 0, planned: 0, link_updates: 0, blocked: [] as number[], differences: [] as number[] }
  const holds = new Map<number, Feed[]>()

  function quarantine(feed: Feed, row: DecisionRow, lineup: Map<number, Service>) {
    const slot = feed.channel
    if (!slot || !saved[slot] || slot !== row.number || feed.stream_id_custom !== lineup.get(slot)?.stream ||
        !feed.can_merge && !feed.held_by_this_plugin) return
    // Ambiguous labels and unassigned feeds cannot justify removing a link.
    if (row.reason !== 'provider_conflict' && row.reason !== 'region_unverified') return
    const group = holds.get(slot) ?? []
    group.push(feed)
    holds.set(slot, group)
  }

  function check(channel: number, stream: string, feeds: Feed[], expected: number[]) {
    const candidates = feeds.map(f => f.id)
    const pending = holds.get(channel) ?? []
    const hold = pending.map(f => f.id)
    const members = new Set([...candidates, ...hold])
    const incomplete = saved[channel]?.some(id => !members.has(id)) ||
      [...feeds, ...pending].some(f => (!f.can_merge && !f.held_by_this_plugin) ||
        (f.enabled && f.channel !== channel) ||
        [...neighbours.get(f.id) ?? []].some(id => !members.has(id)))
    if (incomplete || members.size > 100) {
      report.blocked.push(channel)
      return false
    }
    const result = plan({ playlist_id: playlist, channel, stream_id: stream, candidates, hold })
    if (result.applied !== false || !Array.isArray(result.failovers) || typeof result.links_changed !== 'boolean')
      throw new Error('Invalid live preview response')
    report.planned++
    // Ownership adoption can update storage without changing playback.
    if (result.links_changed) report.link_updates++
    const ranked = [result.primary, ...result.failovers]
    if (ranked.length !== expected.length || ranked.some((id, i) => id !== expected[i])) report.differences.push(channel)
    return true
  }
  return { check, quarantine, report }
}
