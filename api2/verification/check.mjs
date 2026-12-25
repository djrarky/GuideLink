// Offline only. A later recovery must never hide drift at the native checkpoint.
import { isDeepStrictEqual as equal } from 'node:util'
import { compareChains } from './chains.mjs'

const positive = n => Number.isSafeInteger(n) && n > 0

function index(rows, key) {
  if (!Array.isArray(rows)) throw new Error('Missing snapshot rows')
  const result = new Map()
  for (const row of rows) {
    const id = key(row)
    if (result.has(id) || !positive(row.user_id)) throw new Error('Duplicate row or missing owner')
    result.set(id, row)
  }
  return result
}

function describe({ playlist, channels, links, holds }) {
  const feeds = index(channels, c => c.id)
  const quarantine = index(holds, h => h.channel_id)
  const stored = index(links, f => f.id)
  const pairs = index(links, f => f.channel_id + '/' + f.channel_failover_id)
  if (!positive(playlist) || !feeds.size) throw new Error('Missing playlist or live inventory')

  const chains = {}
  for (const c of channels) {
    if (!positive(c.id) || typeof c.enabled !== 'boolean' || ![true, false, null].includes(c.can_merge))
      throw new Error('Incomplete channel')
    if (!c.enabled) continue
    if (!positive(c.channel) || chains[c.channel]) throw new Error('Missing or duplicate primary slot')
    chains[c.channel] = [c.id]
  }
  if (!Object.keys(chains).length) throw new Error('No primaries')
  for (const h of holds) {
    const c = feeds.get(h.channel_id)
    if (!positive(h.extension_plugin_id) || !c || c.user_id !== h.user_id || c.enabled || c.can_merge !== false)
      throw new Error('Invalid quarantine ownership or merge eligibility')
  }

  let active = 0
  // PostgreSQL ascending order puts null sort positions last. Link ID breaks ties.
  const position = f => f.sort ?? Infinity
  for (const f of [...links].sort((a, b) => position(a) - position(b) || a.id - b.id)) {
    const a = feeds.get(f.channel_id), b = feeds.get(f.channel_failover_id)
    if (typeof f.origin_unknown !== 'boolean' || typeof f.regex_matched !== 'boolean' ||
        !(f.auto_merge_playlist_id === null || positive(f.auto_merge_playlist_id)) ||
        !(f.sort === null || Number.isSafeInteger(f.sort)))
      throw new Error('Missing link ownership or order')
    if (!positive(f.id) || !a || !b || a === b || f.user_id !== a.user_id || f.user_id !== b.user_id ||
        a.channel !== b.channel || f.cross_service !== false || quarantine.has(a.id) || quarantine.has(b.id))
      throw new Error('Invalid, cross-service or quarantined failover')
    if (a.enabled) {
      chains[a.channel].push(b.id)
      active++
    }
  }
  const counts = { streams: feeds.size, primaries: Object.keys(chains).length,
    active, inactive: stored.size - active, holds: quarantine.size }
  return { playlist, feeds, quarantine, pairs, chains, counts }
}

function changed(a, b) {
  return [...new Set([...a.keys(), ...b.keys()])].filter(k => !equal(a.get(k), b.get(k))).length
}

export function compareMerge(before, after) {
  const a = describe(before), b = describe(after)
  if (a.playlist !== b.playlist) throw new Error('Different playlists')
  const chains = compareChains(a.chains, b.chains)
  const channels = changed(a.feeds, b.feeds)
  const holds = changed(a.quarantine, b.quarantine)
  const links = changed(a.pairs, b.pairs)
  let replaced = 0, owners = 0
  for (const [pair, link] of a.pairs) {
    const other = b.pairs.get(pair)
    if (!other) continue
    if (link.id !== other.id) replaced++
    if (link.auto_merge_playlist_id !== other.auto_merge_playlist_id ||
        link.origin_unknown !== other.origin_unknown || link.user_id !== other.user_id) owners++
  }
  const stable = !channels && !holds && !links && Object.values(chains).every(list => !list.length)
  return { stable, counts: b.counts, chains, channels, holds, links, replaced, owners }
}
