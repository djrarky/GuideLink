import rules from '../../src/Sources/Countries/UK/normalization.json'
import areas from '../../src/Sources/Countries/UK/regions.json'
import type { Thresholds } from './contracts.ts'
import type { Service } from './sky.ts'
import { compact, initials, labelKey, labelWords, length, markers, normalize, sameMarkers, withoutRegion, words } from './names.ts'
import { abbreviated, fuzzy, variant, type Candidate } from './similarity.ts'

export type Decision = 'auto_apply' | 'fingerprint' | 'needs_review' | 'unmatched' | 'excluded'
export interface Match {
  decision: Decision
  source?: Service
  conflict?: string
  on: string
  reason: string
  tier: number | ''
  score: number | ''
}
export const confirmed = (m: Match) => m.decision === 'auto_apply' || m.decision === 'fingerprint'
export const unmatched = (): Match => ({ decision: 'unmatched', reason: '', tier: '', score: 0, on: '' })

type Hit = { key: string, source: Service, explicit?: boolean }
export type Hits = Map<number, Hit>
type Index = Map<string, Hit[]>
type Bucket = 'name' | 'profile' | 'alias' | 'spacing' | 'profileCompact' | 'label' | 'initials' | 'regional' | 'base'

export function combine(...sets: Hits[]) {
  const result: Hits = new Map()
  for (const hits of sets) for (const [number, hit] of hits) if (!result.has(number)) result.set(number, hit)
  return result
}

export function choose(hits: Hits, method: string, tier = 3, score = 100, allowed = true): Match | undefined {
  if (!hits.size) return
  const { source, key, explicit } = hits.get(Math.min(...hits.keys()))!
  const shiftSafe = !explicit || markers(key).shifts === markers(normalize(source.name)).shifts
  return {
    decision: hits.size === 1 && allowed && source.stream && shiftSafe ? 'auto_apply' : 'needs_review',
    tier, score, source, reason: '', on: method + ':' + key,
  }
}

function compatibleLabels(a: string, b: string) {
  const x = labelWords(a), y = labelWords(b)
  return x.every(w => y.includes(w)) || y.every(w => x.includes(w))
}

// Standard, UHD and guide-only names stay in separate catalogues. Prefer exact
// ownership at every tier and retain competing hits for manual review.
export class Catalogue {
  readonly streams = new Map<string, Service>()
  readonly canonical = new Map<number, string>()
  readonly withheld = new Set<string>()
  readonly blocked = new Set<string>()
  private readonly buckets: Record<Bucket, Index> = {
    name: new Map(), profile: new Map(), alias: new Map(), spacing: new Map(), profileCompact: new Map(),
    label: new Map(), initials: new Map(), regional: new Map(), base: new Map(),
  }
  private readonly bases = new Set<string>()
  private readonly prefixes = new Map<string, number>()
  private readonly candidates: Candidate[] = []
  readonly limits: Thresholds
  readonly supplemental?: Catalogue

  constructor(services: Service[], limits: Thresholds, supplemental?: Catalogue) {
    this.limits = limits
    this.supplemental = supplemental
    for (const source of services) {
      const add = (bucket: Bucket, lookup: string, key = lookup) => {
        if (!lookup) return
        const index = this.buckets[bucket]
        const list = index.get(lookup) ?? []
        list.push({ source, key })
        index.set(lookup, list)
      }
      if (source.stream) {
        if (this.streams.has(source.stream)) throw new Error('Duplicate stream ID in catalogue')
        this.streams.set(source.stream, source)
      }
      for (const alias of source.withheld) {
        this.withheld.add(compact(normalize(alias)))
        this.blocked.add(source.stream)
      }
      const name = normalize(source.name)
      this.canonical.set(source.number, name)
      const tokens = words(name)
      if (tokens.length > 1) this.prefixes.set(tokens[0]!, (this.prefixes.get(tokens[0]!) ?? 0) + 1)
      const base = withoutRegion(name)
      if (base) {
        this.bases.add(compact(base))
        if (words(base).length >= limits.min_alias_words || length(base) >= limits.min_alias_chars)
          add('regional', compact(base))
      }
      if (source.area) add('base', compact(normalize(source.area.base)))
      const seen = new Set<string>()
      const index = (bucket: 'name' | 'alias', key: string) => {
        add(bucket, key)
        if (!key || seen.has(key)) return
        seen.add(key)
        add('spacing', compact(key), key)
        add('label', labelKey(key), key)
        for (const initial of initials(key)) add('initials', initial)
        this.candidates.push({ source, ...variant(key) })
      }
      index('name', name)
      for (const alias of source.aliases) index('alias', normalize(alias))
      for (const key of source.explicit) {
        add('profile', key)
        add('profileCompact', compact(key), key)
      }
    }
  }

  lookup(bucket: Bucket, keys: string[]) {
    const result: Hits = new Map()
    for (const key of keys) {
      if (bucket === 'label' && /^\p{Nd}/u.test(key)) continue
      const value = bucket === 'label' ? labelKey(key)
        : ['profile', 'name', 'alias'].includes(bucket) ? key : compact(key)
      for (const hit of this.buckets[bucket].get(value) ?? []) {
        if (bucket === 'label' && !compatibleLabels(key, hit.key)) continue
        result.set(hit.source.number, { source: hit.source, key, explicit: bucket === 'profile' || bucket === 'profileCompact' })
      }
    }
    return result
  }

  exact(key: string) {
    return combine(this.lookup('spacing', [key]), this.lookup('profileCompact', [key]))
  }

  providerHits(key: string) {
    return this.supplemental ? combine(this.exact(key), this.supplemental.exact(key)) : this.exact(key)
  }

  matchNames(keys: string[], raw: string[], stream: string, allowFuzzy: boolean): Match {
    for (const bucket of ['name', 'profile', 'alias'] as const) {
      const hit = choose(this.lookup(bucket, keys), bucket === 'profile' ? 'profile_alias' : bucket, bucket === 'name' ? 2 : 3)
      if (hit) return hit
    }
    if (!/\p{L}/u.test(keys.join(''))) return unmatched()
    for (const bucket of ['spacing', 'profileCompact', 'label'] as const) {
      const hit = choose(this.lookup(bucket, keys), bucket === 'profileCompact' ? 'profile_alias' : bucket)
      if (hit) return hit
    }
    const named = this.regional(keys) ?? this.composite(keys, raw) ?? this.shortNames(keys)
    if (named) return named
    const hit = allowFuzzy && fuzzy(keys, this.candidates, this.canonical, stream, this.limits)
    if (!hit) return unmatched()
    return {
      source: hit.source, decision: hit.confident && hit.source.stream ? 'auto_apply' : 'needs_review',
      on: 'fuzzy:' + hit.key, conflict: hit.conflict, score: hit.score, tier: 4, reason: '',
    }
  }

  private regional(keys: string[]) {
    let hits = this.lookup('regional', keys)
    if (hits.size > 1 && new Set([...hits.values()].map(hit => hit.key)).size === 1) {
      const main = new Map([...hits].filter(([, hit]) => !areas.regional_alternate_categories.includes(hit.source.category)))
      if (main.size === 1 && [...main.values()][0]!.source.category) hits = main
    }
    if (hits.size) return choose(hits, 'regional_alias')
    for (const key of keys) {
      const [prefix, suffix, extra] = words(key)
      if (!prefix || !suffix || extra || (this.prefixes.get(prefix) ?? 0) < 2 ||
        length(suffix) < this.limits.min_alias_chars || !/\p{L}/u.test(suffix)) continue
      const hits = this.lookup('spacing', [suffix])
      if (hits.size === 1) return { ...choose(hits, 'catalogue_prefix')!, on: 'catalogue_prefix:' + key }
    }
    const labels: Hits = new Map()
    for (const key of keys) {
      const regionless = withoutRegion(key)
      if (!regionless) continue
      const base = normalize(regionless)
      if (this.bases.has(compact(base))) continue
      for (const [n, hit] of this.exact(base))
        if (!withoutRegion(this.canonical.get(n)!)) labels.set(n, { ...hit, key })
    }
    return choose(labels, 'regional_label')
  }

  private composite(keys: string[], raw: string[]) {
    let hits: Hits = new Map()
    for (const name of raw) {
      const parts = name.split(/(?<!\d)\/(?!\d)|\s+[-|]\s+/)
      if (parts.length < 2 || parts.length > 4) continue
      for (const part of parts) {
        const key = normalize(part)
        if (length(compact(key)) < this.limits.min_alias_chars && words(key).length < this.limits.min_alias_words) continue
        hits = combine(hits, this.lookup('spacing', [key]), this.lookup('label', [key]), this.lookup('profileCompact', [key]))
      }
    }
    if (!hits.size) return
    const first = [...hits.values()][0]!
    return choose(hits, 'composite', 3, 100, keys.every(k => sameMarkers(k, first.key)))
  }

  private shortNames(keys: string[]) {
    const show = keys.flatMap(key => {
      const tokens = words(key)
      return tokens.length > 2 && rules.presentation_suffixes.includes(tokens.at(-1)!) ? [tokens.slice(0, -1).join(' ')] : []
    })
    const presentation = choose(this.lookup('spacing', show), 'presentation')
    if (presentation) return presentation
    const allowed = this.limits.min_auto_score <= 95
    const hits = combine(this.lookup('initials', keys), ...keys.map(k => this.lookup('spacing', initials(k))))
    if (hits.size) return choose(hits, 'initials', 3, 95, allowed)
    for (const key of keys) {
      const query = words(key)
      for (const c of this.candidates) {
        if (abbreviated(query, c.tokens, this.limits)) hits.set(c.source.number, c)
      }
    }
    return choose(hits, 'abbreviation', 3, 95, allowed)
  }
}
