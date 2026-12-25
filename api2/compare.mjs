// Local migration check. Only the API-shaped input is given to the bundle.
// Expected PHP results and the stored playlist stay outside the plugin.
import { readFile } from 'node:fs/promises'
import { isDeepStrictEqual } from 'node:util'
import { runAction } from './dist/guidelink-preview/plugin.js'

const [file, hostResult] = process.argv.slice(2)
if (!file) throw new Error('Supply a private comparison snapshot')
const { input, php } = JSON.parse(await readFile(file, 'utf8'))
const { pack, inventory, guide, playlist } = input
const { region, playlist_id, epg_id } = pack
const page = data => (id, { after_id, limit }) => {
  if (data.id !== id) throw new Error('Unexpected read target')
  return { ...data, channels: data.channels.filter(c => c.id > after_id).slice(0, limit) }
}
const ctx = {
  dryRun: true,
  heartbeat() {},
  files: { readJson: path => path === ['sky', region, playlist_id, epg_id].join('-') + '.json' ? pack : null },
  playlists: { get: id => id === playlist.id ? playlist : null },
  channels: { list: ({ playlist_id, is_vod, with: extras, ...options }) => {
    if (is_vod !== false || !isDeepStrictEqual(extras, ['health', 'failovers']))
      throw new Error('Expected live health and failover reads')
    return page(inventory)(playlist_id, options).channels
  } },
  epgs: { channels: page(guide) },
  failure: message => { throw new Error(message) },
  success: (_, report) => report,
}
const result = runAction('preview', { region, playlist_id, epg_id }, ctx)
const { projected, review, cross_links, confirmed, primaries, failovers, stored_links } = result

function differences(expected) {
  const numbers = new Set([...Object.keys(expected), ...Object.keys(projected)])
  const primary = [], membership = [], order = []
  for (const n of numbers) {
    const a = expected[n] ?? [], b = projected[n] ?? []
    if (a[0] !== b[0]) primary.push(n)
    if (!isDeepStrictEqual(a.slice(1).sort(), b.slice(1).sort())) membership.push(n)
    else if (!isDeepStrictEqual(a.slice(1), b.slice(1))) order.push(n)
  }
  return { primary, membership, order }
}

// Include historical links owned by disabled feeds, separately from the
// playable chains. Fail on a swapped link even if the aggregate count agrees.
const chains = new Map()
let secondary = 0
for (const link of php.links) {
  const edges = chains.get(link.channel_id) ?? []
  edges.push(link)
  chains.set(link.channel_id, edges)
}
for (const feed of inventory.channels) {
  const edges = chains.get(feed.id) ?? []
  if (!feed.enabled) secondary += edges.length
  const ordered = edges.sort((a, b) => a.sort - b.sort).map(link => link.channel_failover_id)
  if (!isDeepStrictEqual(feed.failover_ids, ordered))
    throw new Error('Stored failover order differs from the captured inventory')
  chains.delete(feed.id)
}
if (chains.size) throw new Error('A stored failover owner is missing from the captured inventory')

const reference = differences(php.ranked)
const saved = differences(php.original)
console.log(JSON.stringify({
  version: php.version, captured: php.at, region, confirmed, primaries, failovers, stored_links, secondary,
  review, crossServiceLinks: cross_links.length, reference, saved,
}, null, 2))

if (hostResult) {
  const host = JSON.parse(await readFile(hostResult, 'utf8'))
  if (host.success !== true || !isDeepStrictEqual(host.data, result))
    throw new Error('Rust host and offline reports differ')
  console.log('The Rust host and offline reports agree.')
}
if (Object.values(reference).some(numbers => numbers.length) || !primaries ||
    confirmed !== php.totals.matched || stored_links !== php.links.length ||
    Object.keys(review).length || cross_links.some(link => link.active))
  process.exitCode = 1
