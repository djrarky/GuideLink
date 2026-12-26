import rules from '../../src/Sources/Countries/UK/normalization.json'
import type { Thresholds } from './contracts.ts'
import { length, letters, markers, samePrimary, unique, words } from './names.ts'
import type { Service } from './sky.ts'

export function variant(key: string) {
  const tokens = words(key)
  const sorted = tokens.slice().sort()
  return { key, tokens, sorted: sorted.join(' '), set: unique(sorted), size: length(key) }
}
type Variant = ReturnType<typeof variant>
export type Candidate = Variant & { source: Service }

function distance(left: string, right: string) {
  if (left === right) return 0
  // Cheap indexing for BMP text. Split supplementary characters only when present.
  const a = /[\uD800-\uDFFF]/.test(left) ? Array.from(left) : left
  const b = /[\uD800-\uDFFF]/.test(right) ? Array.from(right) : right
  const row = new Uint32Array(b.length + 1)
  for (let j = 0; j <= b.length; j++) row[j] = j
  for (let i = 1; i <= a.length; i++) {
    let diagonal = row[0]!
    row[0] = i
    for (let j = 1; j <= b.length; j++) {
      const last = row[j]!
      row[j] = Math.min(last + 1, row[j - 1]! + 1, diagonal + Number(a[i - 1] !== b[j - 1]))
      diagonal = last
    }
  }
  return row[b.length]!
}

function ratio(a: string, b: string) {
  return a === b ? 100 : Math.round((1 - distance(a, b) / Math.max(length(a), length(b))) * 100)
}

function tokenSet(a: string[], b: string[]) {
  const shared = a.filter(w => b.includes(w))
  if (!shared.length) return 0
  if (shared.length === a.length || shared.length === b.length) return 100
  const prefix = shared.join(' ')
  const withRest = (tokens: string[]) => [...shared, ...tokens.filter(w => !shared.includes(w))].join(' ')
  const left = withRest(a), right = withRest(b)
  return Math.max(ratio(prefix, left), ratio(prefix, right), ratio(left, right))
}

function partial(a: string, b: string) {
  let small = Array.from(a), big = Array.from(b)
  if (small.length > big.length) [small, big] = [big, small]
  const needle = small.join('')
  let best = 0
  for (let i = 0; i <= big.length - small.length; i++) {
    best = Math.max(best, ratio(needle, big.slice(i, i + small.length).join('')))
    if (best === 100) break
  }
  return best
}

function score(q: Variant, c: Candidate, t: Thresholds) {
  const short = Math.min(q.size, c.size)
  const proportion = short / Math.max(q.size, c.size, 1)
  const upper = Math.round(100 * proportion)
  const setPossible = q.tokens.length >= 2 && c.tokens.length >= t.min_set_tokens &&
    (q.tokens.length <= c.tokens.length || upper >= t.sort_floor) && q.set.some(token => c.set.includes(token))
  const partialPossible = proportion >= t.min_partial_len_ratio && short >= t.min_partial_len &&
    upper >= Math.max(t.sort_floor, t.min_partial_ratio_score)
  // Length bounds avoid edit distance for impossible pairs. A subset of
  // tokens can still score 100 even with very different string lengths.
  if (upper < t.fuzzy_threshold && !setPossible && !partialPossible) return
  const order = ratio(q.sorted, c.sorted)
  let best = order
  if (setPossible && (q.tokens.length <= c.tokens.length || order >= t.sort_floor))
    best = Math.max(best, tokenSet(q.set, c.set))
  const direct = ratio(q.key, c.key)
  if (proportion >= t.min_ratio_len_ratio && (direct >= t.min_ratio_score || order >= t.sort_floor))
    best = Math.max(best, direct)
  if (partialPossible && direct >= t.min_partial_ratio_score && order >= t.sort_floor)
    best = Math.max(best, partial(q.key, c.key))
  if (best >= t.fuzzy_threshold) return { order, score: best, query: q.key, key: c.key, source: c.source }
}

// Keep diagnostic evidence separate from the matching decision. The query
// is already normalized, so a quality label cannot become a service number.
function markerConflict(query: string, canonical: string, id: string) {
  const a = markers(query), b = markers(canonical)
  if (a.shifts !== b.shifts) return 'timeshift'
  if (a.numbers !== b.numbers && !samePrimary(query, canonical, id))
    return /\p{Nd}/u.test(query.replace(/\+\p{Nd}*/gu, '')) ? 'numbered_service_conflict' : 'missing_service_number'
}

export function compatible(query: string, canonical: string, id: string, t: Thresholds) {
  if (markerConflict(query, canonical, id)) return false
  const q = words(query), s = words(canonical)
  const left = q.filter(w => !s.includes(w)), right = s.filter(w => !q.includes(w))
  if (!left.length || !right.length) return true
  return left.some(x => right.some(y => {
    if (letters.test(x + y) && Math.min(length(x), length(y)) <= Math.max(3, t.max_short_token_len)) return false
    return distance(x, y) <= 1 && ratio(x, y) >= t.min_token_similarity
  }))
}

export function abbreviated(query: string[], source: string[], t: Thresholds) {
  if (query.length !== source.length) return false
  let exact = 0, short = false, expanded = false
  for (const [i, word] of source.entries()) {
    const q = query[i]!
    if (q === word) { exact++; continue }
    const min = Math.min(length(q), length(word))
    if (min < 2 || !letters.test(q + word) || !(word.startsWith(q) || q.startsWith(word))) return false
    if (min <= t.max_short_token_len) short = true
    if (q.startsWith(word) && !rules.plural_suffixes.includes(q.slice(word.length))) expanded = true
  }
  return exact >= 2 || (exact === 1 && !short && !expanded)
}

type Hit = NonNullable<ReturnType<typeof score>>
function compare(a: Hit, b: Hit) {
  return b.order - a.order || b.score - a.score || a.source.number - b.source.number
}

function distinctSibling(best: Hit, runner: Hit, canonical: Map<number, string>) {
  const first = words(canonical.get(best.source.number)!)
  const second = words(canonical.get(runner.source.number)!)
  const difference = first.findIndex((word, i) => word !== second[i])
  return difference >= 1 && difference === first.length - 1 && words(best.query).includes(first[difference]!)
}

export function fuzzy(keys: string[], candidates: Candidate[], canonical: Map<number, string>, id: string, t: Thresholds) {
  const queries = keys.map(variant)
  const hits = new Map<number, Hit>()
  for (const c of candidates) {
    for (const q of queries) {
      const hit = score(q, c, t)
      const prior = hits.get(c.source.number)
      if (hit && (!prior || compare(hit, prior) < 0)) hits.set(c.source.number, hit)
    }
  }
  const [best, runner] = [...hits.values()].sort(compare)
  if (!best) return
  const margin = best.order - (runner?.order ?? 0)
  const confident = best.score >= t.min_auto_score &&
    (margin >= t.min_auto_margin || !!runner && distinctSibling(best, runner, canonical)) &&
    compatible(best.query, canonical.get(best.source.number)!, id, t)
  return { ...best, confident, conflict: markerConflict(best.query, canonical.get(best.source.number)!, id) }
}
