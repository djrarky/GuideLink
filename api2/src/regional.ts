import regions from '../../src/Sources/Countries/UK/regions.json'
import type { Feed, Listing } from './contracts.ts'

function key(name: string) {
  return name.toUpperCase()
    .replace(/^\s*UK\s*:\s*/, '')
    .replace(/[\u1d00-\u1d7f\u1d9c-\u1dbf/]/g, '')
    .replace(/\b(?:FHD|UHD|HEVC|4K|HD|SD|RAW)\b/g, ' ')
    .replace(/\s+\(BK\)\s*$/u, '')
    .replace(/[^\p{L}\p{N}+]/gu, '')
    .replace(/^BBC1/, 'BBCONE')
}

// Only previously verified feeds are candidates. An out-of-region or unknown
// suffix can never stand in for a missing local feed.
export function regionalFeeds(slot: Listing, feeds: Feed[], fields: Record<string, string | number>) {
  if (regions.regional_alternate_categories.includes(slot.category)) return feeds
  for (const [base, rule] of Object.entries(regions.regional_services)) {
    const region = fields[rule.field]
    const generic = rule.labels.map(key)
    if (!region && key(slot.name) === key(base)) return []
    if (!region) continue
    const local = rule.labels.map(name => key(name + ' ' + region))
    if (![...generic, ...local].includes(key(slot.name))) continue
    const solely = (feed: Feed, names: string[]) => {
      const labels = [feed.title, feed.name].filter((s): s is string => Boolean(s)).map(key)
      return labels.length > 0 && labels.every(label => names.includes(label))
    }
    const exact = feeds.filter(feed => solely(feed, local))
    if (exact.some(feed => feed.last_scrubber_live !== false)) return exact
    return [...exact, ...feeds.filter(feed => solely(feed, generic))]
  }
  return feeds
}
