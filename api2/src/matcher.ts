import type { Feed, SyncBaseline } from './contracts.ts'
import { Catalogue, choose, combine, confirmed, unmatched, type Match } from './catalogue.ts'
import { compact, lookupKey, markers, normalize, providerIdentifier, sameMarkers, samePrimary, streamId, title, unique, words } from './names.ts'
import { compatible } from './similarity.ts'
import { labelDigest } from './identity.ts'
import { uhd, type Service } from './sky.ts'

const stored = (f: Feed) => f.stream_id_custom != null && (f.title_custom != null || f.name_custom != null)
const originals = (f: Feed) => unique([f.title, f.name].filter((s): s is string => !!s?.trim()).map(normalize))
const providerTarget = (f: Feed, index: Catalogue) =>
  index.streams.get(f.stream_id ?? '') ?? index.supplemental?.streams.get(f.stream_id ?? '')

function position(feed: Feed, keys: string[], index: Catalogue, generic = false) {
  let target = providerTarget(feed, index)
  for (const key of keys) {
    let hits = index.providerHits(key)
    if (generic && !hits.size) hits = index.lookup('base', [key])
    if (hits.size !== 1 || index.withheld.has(compact(key))) return
    const candidate = [...hits.values()][0]!.source
    if (target && target.number !== candidate.number) return
    target = candidate
  }
  if (target?.stream && !index.blocked.has(target.stream)) return target.number
}

function conflict(feed: Feed, keys: string[], source: Service, index: Catalogue) {
  const raw = feed.stream_id ?? ''
  const target = providerTarget(feed, index)
  if (target && target.number !== source.number) return true
  const canonical = index.canonical.get(source.number)!
  const expected = markers(canonical)
  return keys.some(key => {
    const hits = index.providerHits(key)
    const { numbers, shifts } = markers(key)
    if (shifts !== expected.shifts) return true
    if (!hits.size) return !!numbers && numbers !== expected.numbers && !samePrimary(key, canonical, raw)
    if (hits.size === 1 && hits.has(source.number)) return false
    return !(hits.size === 1 && canonical.startsWith(key + ' ') && numbers === expected.numbers &&
      providerIdentifier(raw) === compact(canonical))
  })
}

// History may carry an existing managed label through a rebrand. It must
// never introduce a new feed, override a manual edit, or release quarantine.
function continues(feed: Feed, keys: string[], source: Service, index: Catalogue, pack: SyncBaseline, lineup: Map<number, Service>) {
  const prior = pack.history[source.number]
  const binding = prior?.confirmed[feed.id]
  if (!prior || prior.missing || !source.serviceId || source.serviceId !== prior.sid ||
      !source.stream || source.stream !== prior.stream_id || source.area || !prior.name ||
      feed.channel !== source.number || feed.stream_id_custom !== source.stream ||
      !binding || !/^[a-f0-9]{64}$/.test(feed.fingerprint) || binding.fingerprint !== feed.fingerprint ||
      binding.managed?.title_custom !== prior.name || binding.managed.name_custom !== prior.name) return false
  for (const [field, value] of Object.entries(binding.managed)) {
    const actual = feed[field as keyof Feed]
    if (actual !== value && !(field === 'sort' && actual != null && value != null && Number(actual) === Number(value)))
      return false
  }
  const rawSlot = /^([1-9]\d*)\.uk$/.exec(feed.stream_id ?? '')
  const other = rawSlot && lineup.get(Number(rawSlot[1]))?.serviceId
  if (other && other !== prior.sid) return false
  const old = markers(normalize(prior.name)), now = markers(index.canonical.get(source.number)!)
  if (old.shifts !== now.shifts || (old.numbers && now.numbers && now.numbers !== old.numbers) ||
      uhd.test(prior.name) !== uhd.test(source.name) || !keys.length || keys.includes('') ||
      conflict(feed, keys, source, index)) return false
  return keys.every(key => {
    const hits = index.providerHits(key)
    return hits.size ? hits.size === 1 && hits.has(source.number) : binding.provider_labels === labelDigest(feed)
  })
}

function refreshable(feed: Feed, keys: string[], originals: string[], source: Service, index: Catalogue) {
  if (!feed.title_custom || feed.title_custom !== feed.name_custom || keys.length !== 1 || !originals.length ||
      !source.stream || index.blocked.has(source.stream) || index.providerHits(keys[0]!).size) return false
  const name = index.canonical.get(source.number)!
  if (!words(keys[0]!).some(word => words(name).includes(word) && /\p{L}/u.test(word))) return false
  if (![...keys, ...originals].every(key => sameMarkers(key, name) && !index.withheld.has(compact(key)))) return false
  return originals.every(key => {
    const hits = index.exact(key)
    return hits.size === 1 && hits.has(source.number)
  })
}

function fingerprint(feed: Feed, keys: string[], provider: string[], source: Service, index: Catalogue): Match {
  const name = index.canonical.get(source.number)!
  const id = feed.stream_id || source.stream
  const result: Match = {
    source, on: source.stream, decision: source.stream ? 'fingerprint' : 'needs_review', score: 100, tier: 1, reason: '',
  }
  const uncertain = keys.some(key => {
    const hits = index.exact(key)
    return markers(key).shifts !== markers(name).shifts || [...hits.keys()].some(n => n !== source.number) ||
      (!hits.has(source.number) && !compatible(key, name, id, index.limits))
  })
  if (uncertain && feed.stream_id_custom && feed.stream_id_custom !== feed.stream_id && provider.length) {
    const all = unique([...keys, ...provider])
    const matches = all.map(key => index.exact(key))
    const hits = combine(...matches)
    const target = index.streams.get(feed.stream_id ?? '')
    if (hits.size === 1 && matches.every(h => h.size === 1) && (!target || hits.has(target.number))) {
      const remap = choose(hits, 'remapped_name', 2)!
      if (all.every(key => markers(key).shifts === markers(index.canonical.get(remap.source!.number)!).shifts))
        return remap
    }
  }
  if (stored(feed) && conflict(feed, provider, source, index)) {
    const other = position(feed, provider, index)
    result.decision = 'needs_review'
    result.reason = other && other !== source.number ? 'provider_conflict' : 'fingerprint_unverified'
  } else if (uncertain) {
    if (stored(feed) && refreshable(feed, keys, provider, source, index)) result.on = 'provider_name:' + source.stream
    else {
      result.decision = 'needs_review'
      if (stored(feed)) result.reason = 'fingerprint_unverified'
    }
  }
  return result
}

export function matcher(lineup: Map<number, Service>, pack: SyncBaseline) {
  const all = [...lineup.values()]
  const t = pack.profile.thresholds
  const guide = new Catalogue(all.filter(s => s.guideOnly && !s.uhd), t)
  const main = new Catalogue(all.filter(s => !s.guideOnly && !s.uhd), t, guide)
  const high = new Catalogue(all.filter(s => s.uhd), t)
  return (feed: Feed) => {
    const held = Object.hasOwn(pack.held, feed.id)
    const provider = originals(feed)
    const raw = unique([title(feed), feed.name_custom ?? feed.name ?? ''])
    const names = unique([...raw, feed.title ?? '', feed.name ?? ''])
    function match(index: Catalogue, labels: string[], allowFuzzy: boolean) {
      const keys = unique(labels.map(s => normalize(index === high ? s.replace(uhd, ' ') : s)).filter(Boolean))
      if (!keys.length) return unmatched()
      const source = index.streams.get(streamId(feed))
      if (source && source.number === feed.channel) return fingerprint(feed, keys, provider, source, index)
      return index.matchNames(keys, labels, feed.stream_id || streamId(feed), allowFuzzy)
    }
    let index = main
    const qualified = names.filter(s => uhd.test(s))
    let result = qualified.length ? match(high, qualified, false) : unmatched()
    if (result.source) index = high
    else {
      result = match(main, raw, true)
      if (!confirmed(result) && !result.reason) {
        const fallback = match(guide, raw, false)
        if (confirmed(fallback)) {
          result = { ...fallback, on: 'guide:' + fallback.on }
          index = guide
        }
      }
    }
    const s = result.source
    if (s && !held && result.reason === 'fingerprint_unverified' && continues(feed, provider, s, index, pack, lineup))
      result = { ...result, decision: 'fingerprint', on: 'sky_sid:' + s.serviceId, reason: '' }
    if (s && held && stored(feed) && confirmed(result) && (!provider.length ||
        position(feed, provider, index, !!s.area) !== s.number))
      result = { ...result, decision: 'needs_review', reason: 'awaiting_provider' }
    if (!confirmed(result) && (index.blocked.has(streamId(feed)) || names.some(n => index.withheld.has(lookupKey(n)))))
      result = { ...result, decision: 'needs_review', reason: 'alias_unverified' }

    if (!s?.area || !confirmed(result)) return { result }
    const verified = provider.length > 0 && position(feed, provider, index, true) === s.number
    const localNames = s.area.names.map(lookupKey)
    const local = verified && provider.every(k => localNames.includes(compact(k)))
    const generic = verified && provider.every(k => compact(k) === lookupKey(s.area!.base))
    return { result, regional: { local, fallback: generic && (!held || feed.health.live === true) } }
  }
}
