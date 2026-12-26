import rules from '../../src/Sources/Countries/UK/normalization.json'
import regions from '../../src/Sources/Countries/UK/regions.json'
import type { Feed } from './contracts.ts'

export const compact = (key: string) => key.replaceAll(' ', '')
export const unique = <T>(values: T[]) => [...new Set(values)]
export const title = (feed: Feed) => feed.title_custom ?? feed.title ?? feed.name_custom ?? feed.name ?? ''
export const streamId = (feed: Feed) => feed.stream_id_custom ?? feed.stream_id ?? ''
export const words = (key: string) => key.split(' ').filter(Boolean)
export const letters = /^[\p{L}\p{M}]+$/u
export const length = (value: string) => Array.from(value).length
const tidy = (s: string) => s.replace(/\s+/g, ' ').trim()

function alternatives(items: string[]) {
  return items.sort((a, b) => b.length - a.length).map(s => s.replace(/[.*+?^$()|[\]\\{}]/g, '\\$&')).join('|')
}

function whole(items: string[]) {
  return new RegExp('(?<![\\p{L}\\p{N}\\p{M}_])(?:' + alternatives(items) + ')(?![\\p{L}\\p{N}\\p{M}_])', 'gu')
}

const numbers: Record<string, string> = rules.number_words
const numberPattern = whole(Object.keys(numbers))
const noise = whole(['HD', 'SD', 'UHD', '4K', 'HEVC', ...rules.noise_tokens])
const separator = whole([...rules.separator_words])
const labels = whole([...rules.channel_labels])
const substitutions = rules.canonical_subs.map(({ pattern, replace }) =>
  [new RegExp(pattern, 'giu'), replace.replace(/\\(\d)/g, '$$$1')] as const)

export function separators(value: string) {
  return tidy(value.replace(/[/|-]|\s*&\s*|(?<=\p{L})\+(?=\p{L})/gu, ' ').replace(separator, ' '))
}

const areas = new Map<string, string>()
const suffixes = new Set<string>()
for (const [area, aliases] of Object.entries(regions.region_abbrevs)) {
  const name = area.replaceAll('_', ' ')
  suffixes.add(name)
  const [first, ...rest] = words(name)
  if (rest.length && regions.region_directions.includes(first!)) {
    suffixes.add(first!)
    suffixes.add(rest.join(' '))
  }
  for (const alias of [name, ...aliases]) areas.set(separators(alias.toUpperCase()), separators(name))
}
const areaPattern = whole([...areas.keys()])

// Apply PHP's country rules once. Numbers and +1 are identity, quality and
// frame rate are presentation. Preserve non-Latin names and combining marks.
export function normalize(value: string) {
  let s = value.normalize('NFC')
    .replace(/(?<=\p{Ll})(?:UHD|HD|SD|HEVC)\b/gu, ' ').toUpperCase()
    .replace(/(?<![\p{L}\p{N}])\p{N}+(?:\.\p{N}+)?\s*FPS\b/gu, ' ')
    .replace(/(?=\p{Lm})\p{Script=Latin}/gu, '')
    .replace(/[^\x00-\x7F\s\p{L}\p{M}\p{Nd}]/gu, '').replace(/[.!]/g, '')
    .replace(/^(?:\s*[\p{L}\p{Nd}][\p{L}\p{M}\p{Nd}&+._-]*\s*[:;]\s*)+/u, '').replace(/^[\s:;]+/, '')
    .replace(numberPattern, word => numbers[word]!)
    .replace(/\s*\+\s*(\d+)\b/g, ' +$1').replace(noise, ' ')
  s = tidy(s).replace(/\s+\(BK\)$/, '')
  for (const [pattern, replacement] of substitutions) s = s.replace(pattern, replacement)
  return tidy(separators(s).replace(areaPattern, name => areas.get(name)!))
}
export const lookupKey = (name: string) => compact(normalize(name))
export const labelKey = (key: string) => compact(key.replace(labels, ''))
export const labelWords = (key: string): string[] => key.match(labels) ?? []
export const markers = (key: string) => ({
  numbers: (key.match(/\p{Nd}+/gu) ?? []).join(','),
  shifts: (key.match(/\+\p{Nd}*/gu) ?? []).join(','),
})
export const sameMarkers = (a: string, b: string) => {
  const x = markers(a), y = markers(b)
  return x.numbers === y.numbers && x.shifts === y.shifts
}

const regionPattern = new RegExp('\\s+(?:' + alternatives([...suffixes, ...regions.country_tokens.map(normalize)].filter(Boolean)) + ')$')
export function withoutRegion(key: string) {
  const shift = key.match(/\s*(\+\d+)$/)
  const core = shift ? key.slice(0, -shift[0].length) : key
  const base = core.replace(regionPattern, '')
  return base && base !== core ? base + (shift ? ' ' + shift[1] : '') : undefined
}

export function initials(key: string) {
  const tokens = key.split(/\s+|(?<=\p{L})(?=\d)|(?<=\d)(?=\p{L})/u)
  const variants: string[] = []
  for (let start = 0; start + 1 < tokens.length; start++) {
    for (let size = 2; size <= 4 && start + size <= tokens.length; size++) {
      const span = tokens.slice(start, start + size)
      const before = tokens.slice(0, start), after = tokens.slice(start + size)
      if (span.every(w => letters.test(w)) && [...before, ...after].some(w => length(w) > 2 && letters.test(w)))
        variants.push([...before, ...span.map(w => Array.from(w)[0]), ...after].join(''))
    }
  }
  return unique(variants)
}

export function providerIdentifier(id: string) {
  return lookupKey(id.replace(/\.[a-z]{2,3}$/i, '').replace(/([A-Z]+)([A-Z][a-z])|([a-z])([A-Z])/g, '$1$3 $2$4'))
}

export function samePrimary(query: string, source: string, id: string) {
  const left = markers(query).numbers, right = markers(source).numbers
  if (!(left === '1' && !right || right === '1' && !left)) return false
  const bare = (s: string) => compact(s.replace(/(?<![0-9+])1\b/g, ''))
  return bare(query) === bare(source) && providerIdentifier(id) === bare(query)
}
