// Local migration check. Only the API-shaped input is given to the bundle.
// Expected PHP results and the stored playlist stay outside the plugin.
import { readFile } from 'node:fs/promises'
import { isDeepStrictEqual } from 'node:util'
import { compareChains } from './verification/chains.mjs'
import { runAction, decide, decisionDigest } from './dist/guidelink-preview/plugin.js'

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
  groups: { list: options => page({ id: playlist_id, channels: input.groups })(options.playlist_id, options).channels },
  failure: message => { throw new Error(message) },
  success: (_, report) => report,
}
const result = runAction('preview', { region, playlist_id, epg_id }, ctx)
const { projected, review, cross_links, confirmed, primaries, failovers, stored_links } = result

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

// Recompute each decision locally. The digest binds this full comparison
// to the editor run without keeping a second inventory in plugin history.
function checkDecisions() {
  const { rows } = decide(pack, guide.channels, inventory.channels, input.groups)
  const sync = result.sync
  if (decisionDigest(rows) !== sync.digest || rows.length !== Object.keys(php.decisions).length)
    throw new Error('Incomplete or inconsistent decision snapshot')
  const details = new Map((php.hold_details ?? []).map(([id, ...state]) => [id, state]))
  const mismatches = []
  const links = new Map()
  for (const { channel_id, channel_failover_id } of php.links) {
    for (const id of [channel_id, channel_failover_id]) links.set(id, (links.get(id) ?? 0) + 1)
  }
  for (const [i, r] of rows.entries()) {
    const feed = inventory.channels[i]
    const expected = php.decisions[r.id]
    const actual = [r.decision, r.number, r.name, r.on, r.reason, r.deferred, r.score, r.tier]
    const recover = expected && ['auto_apply', 'fingerprint'].includes(expected[0]) && !expected[5]
    const current = { enabled: !!feed.enabled, can_merge: !!feed.can_merge }
    const desired = { enabled: r.action === 'release' && current.enabled, can_merge: r.desiredMerge }
    const plan = r.action ? [r.action, r.reason || r.decision, current, desired,
      r.action === 'quarantine' ? links.get(r.id) ?? 0 : 0] : undefined
    if (!isDeepStrictEqual(expected, actual) || r.recover !== recover ||
        r.action !== (php.holds[r.id] ?? '') || !isDeepStrictEqual(plan, details.get(r.id)) ||
        (!r.action && r.desiredMerge !== feed.can_merge))
      mismatches.push(r.id)
  }
  for (const key of ['totals', 'quarantine', 'recovery']) {
    for (const [metric, count] of Object.entries(sync[key])) {
      if (metric in php[key] && php[key][metric] !== count) throw new Error('PHP differs on ' + key + '.' + metric)
    }
  }
  if (mismatches.length || details.size !== sync.quarantine.planned ||
      Object.keys(php.holds).length !== details.size)
    throw new Error('PHP matching, quarantine or recovery differs. First IDs ' + mismatches.slice(0, 10).join(', '))
  console.log('Verified ' + rows.length + ' PHP decisions, quarantine actions and recovery eligibility.')
}

if (pack.version === 3) checkDecisions()
const reference = compareChains(php.ranked, projected)
const saved = compareChains(php.original, projected)
console.log(JSON.stringify({
  version: php.version, captured: php.at, region, confirmed, primaries, failovers, stored_links, secondary,
  sync: result.sync, review, crossServiceLinks: cross_links.length, reference, saved,
}, null, 2))

if (hostResult) {
  const host = JSON.parse(await readFile(hostResult, 'utf8'))
  const { native, ...report } = host.data ?? {}
  // The sync package adds approval and write estimates. Validate those
  // separately and still compare the complete matching report with PHP.
  if (Object.hasOwn(report, 'state_revision')) {
    const { state_revision, approval, services, channel_updates, holds, releases, deferred } = report
    if (!native || !Number.isSafeInteger(state_revision) || state_revision < 1 ||
        typeof approval !== 'string' || !/^[0-9a-f]{64}$/.test(approval) ||
        !Array.isArray(services) || new Set(services).size !== services.length ||
        services.some(n => !Number.isSafeInteger(n) || !projected[n]) ||
        services.length < native.link_updates ||
        [channel_updates, holds, releases, deferred].some(n => !Number.isSafeInteger(n) || n < 0) ||
        holds + releases + deferred !== result.sync?.quarantine.planned)
      throw new Error('Inconsistent native preview summary')
    // Older host captures have no metadata section. Check the Stage 6
    // accounting separately from the PHP decision and topology report.
    if (Object.hasOwn(report, 'metadata')) {
      const { checked, fields, updates, slots, group_order } = report.metadata
      const count = n => Number.isSafeInteger(n) && n >= 0
      const columns = ['name_custom', 'title_custom', 'group_id', 'epg_channel_id', 'sort']
      for (const key of columns) {
        const { correct, change, preserved, unavailable } = fields[key]
        if (![correct, change, preserved, unavailable].every(count) ||
            correct + change + preserved + unavailable !== checked)
          throw new Error('Inconsistent metadata counts for ' + key)
      }
      const changes = columns.slice(0, -1).map(k => fields[k].change)
      if (checked !== confirmed || !count(updates) || updates < Math.max(...changes) ||
          updates > Math.min(checked, changes.reduce((a, b) => a + b)) ||
          new Set(slots).size !== slots.length || slots.some(n => !projected[n]) ||
          Boolean(slots.length) !== Boolean(updates || fields.sort.change) ||
          group_order.correct + group_order.review.length !== group_order.total)
        throw new Error('Inconsistent metadata preview')
      console.log('Verified metadata totals for ' + checked + ' streams, ' + updates + ' pending updates.')
      delete report.metadata
    }
    for (const field of ['state_revision', 'approval', 'services', 'channel_updates', 'holds', 'releases', 'deferred'])
      delete report[field]
    console.log('Verified native state revision ' + state_revision + ', ' + services.length + ' pending services.')
  }
  if (host.success !== true || !isDeepStrictEqual(report, result))
    throw new Error('Rust host and offline reports differ')
  if (native) {
    if (native.planned !== primaries || native.blocked.length || native.differences.length)
      throw new Error('Incomplete or different native live selections')
    console.log('Native selections with proposed link record updates: ' + native.link_updates)
    console.log('Verified all ' + native.planned + ' native live selections including failover order.')
  }
  console.log('The Rust host and offline reports agree.')
}
if (Object.values(reference).some(numbers => numbers.length) || !primaries ||
    confirmed !== php.totals.matched || stored_links !== php.links.length ||
    (!result.sync && Object.keys(review).length) || cross_links.some(link => link.active))
  process.exitCode = 1
