import type { SyncBaseline } from '../contracts.ts'
import { lookupKey, unique } from '../names.ts'
import { uhd } from '../sky.ts'
import { applyChanges, changes, type Entry } from './changes.ts'
import { mappings, market } from './regions.ts'
import { column, headers, tables, type Cell } from './tables.ts'
import { articles } from './wiki.ts'

const categories = new Map(Object.entries({
  'entertainment & documentaries': 'Entertainment', movies: 'Movies', music: 'Music', sports: 'Sports',
  'interactive sports': 'Sports', news: 'News', religion: 'Religion', kids: 'Children', shopping: 'Shopping',
  international: 'International', adult: 'Adult', other: 'Entertainment', 'ultra hd & hdr': 'Entertainment',
}))

interface Row {
  uk?: number
  ire?: number
  area: string
  name: string
  category: string
  alias?: string
  sort?: string
  high?: boolean
}

function number(c?: Cell) {
  return Number(/^([1-9]\d{2})(?:\s*\([^)]*\))?$/.exec(c?.text ?? '')?.[1]) || undefined
}

function channel(c: Cell, note?: Cell) {
  const label = /^Labelled (.+)$/.exec(note?.text ?? '')
  const text = c.visible.replace(/\b(HD|SD|UHD|4K)\s*$/i, '').replace(/[\p{So}\uFE0F]/gu, '')
    .replace(/\s+/g, ' ').replace(/^[\s.,:;]+|[\s.,:;]+$/g, '')
  const name = (label?.[1] ?? text).replace(uhd, ' ').trim()
  if (!name || name.length > 80 || name.includes('{{')) throw new Error('Invalid channel name')
  const shift = /\+\s*1$/
  const alias = c.alias && shift.test(name) && !shift.test(c.alias) ? c.alias + ' +1' : c.alias
  return { name, alias, sort: c.sort, high: c.uhd || uhd.test(c.text) }
}

// Cache only the columns used to resolve each region. One successful
// query can then serve other profiles without further paid requests.
export function parse(body: string) {
  const source = articles(body)
  const rows: Row[] = []
  const seen = new Set<string>()
  for (const { heading, grid } of tables(source.channels, 'channels on electronic programme guide', source.names)) {
    const regional = heading === 'regional & interactive'
    const category = regional ? 'Regional' : categories.get(heading.replace(/^secondary /, ''))
    if (!category) continue
    const keys = headers(grid[0])
    const name = column(keys, 'channel name'), notes = column(keys, 'notes')
    const grouped = keys[0] === 'epg'
    const fields = grouped ? headers(grid[1]) : keys
    const uk = fields.indexOf('uk'), ire = fields.indexOf('ire')
    const area = column(fields, regional ? 'excl.' : 'region')
    if (uk < 0 && fields.includes('eng')) continue // Unnumbered four-digit event feeds.
    if (name < 0 || uk < 0 || (regional ? area < 0 : ire < 0)) throw new Error('Missing Sky Q columns')
    for (const row of grid.slice(grouped ? 2 : 1)) {
      const slots = { uk: number(row[uk]), ire: number(row[ire]), area: row[area]?.text ?? '' }
      if (!slots.uk && !slots.ire) continue
      const label = row[name]
      if (!label?.text) throw new Error('Missing numbered service')
      rows.push({ ...slots, category, ...(regional ? { name: label.text } : channel(label, row[notes])) })
      seen.add(category)
    }
  }
  if (!['Entertainment', 'Movies', 'Sports', 'Regional'].every(c => seen.has(c)))
    throw new Error('Missing Sky Q channel sections')
  return { regions: mappings(source.regions), changes: changes(source.changes), rows }
}

export type Catalogue = ReturnType<typeof parse>
type Candidate = Entry & { high?: boolean }

function deduplicate(rows: Candidate[]) {
  const slots = new Map<number, Candidate>()
  for (const row of rows) {
    const prior = slots.get(row.number)
    if (!prior) slots.set(row.number, row)
    else {
      if (lookupKey(prior.name) !== lookupKey(row.name)) throw new Error('Conflicting Sky Q services')
      if (prior.name.toLowerCase() !== row.name.toLowerCase()) prior.aliases.push(row.name)
      prior.aliases = unique([...prior.aliases, ...row.aliases])
    }
  }
  const sorted = [...slots.values()].sort((a, b) => a.number - b.number)
  const standard = new Map<string, number>(), high = new Map<string, number>()
  for (const row of sorted) {
    const lowest = row.high ? high : standard
    for (const name of [row.name, ...row.aliases])
      if (!lowest.has(name.toLowerCase())) lowest.set(name.toLowerCase(), row.number)
  }
  return sorted.filter(e => (e.high ? high : standard).get(e.name.toLowerCase()) === e.number)
}

export class TvChannelLists {
  constructor(private data: Catalogue) {}

  channelsForRegion(num: number, now: number): SyncBaseline['source'] {
    const fields = this.data.regions[num]
    if (!fields || fields.num !== num) throw new Error('Unknown Sky region')
    const { variant, applies } = market(fields)
    const ireland = fields.country === 'Ireland'
    const renames = new Map<string, string>()
    const aliases = new Map<string, string[]>()
    const rows: Candidate[] = []
    for (const row of this.data.rows) {
      const number = ireland ? row.ire : row.uk
      if (!number) continue
      if (row.category === 'Regional') {
        if (ireland) continue
        if (!row.area) rows.push({ number, category: 'Entertainment', name: row.name, aliases: [] })
        if (!/^excl\./i.test(row.area)) continue
        const v = variant(row.area, row.name)
        const key = v.base.toLowerCase()
        if (!v.local) rows.push({ number, name: v.full, category: 'Regional', aliases: [] })
        else if (v.aliases.length) aliases.set(key, [...(aliases.get(key) ?? []), ...v.aliases])
        else renames.set(key, v.full)
      } else if (ireland || applies(row.area)) {
        rows.push({ number, category: row.category, name: row.name, aliases: row.alias ? [row.alias] : [],
          high: row.high, sort: row.sort })
      }
    }
    const distinct = deduplicate(rows)
    const standard = new Set(distinct.filter(e => !e.high).flatMap(e => [e.name, ...e.aliases]).map(n => n.toLowerCase()))
    for (const entry of distinct) {
      if (entry.high && standard.has(entry.name.toLowerCase())) {
        entry.uhd = true
        entry.name += ' UHD'
      }
      delete entry.high
      if (entry.category !== 'Regional') entry.name = renames.get(entry.name.toLowerCase()) ?? entry.name
      entry.aliases = unique([...entry.aliases, ...(aliases.get(entry.name.toLowerCase()) ?? [])])
    }
    return {
      metadata: { provider: 'sky', provider_source: 'tvchannellists', region: String(num), region_fields: fields },
      entries: applyChanges(distinct, this.data.changes, applies, now),
    }
  }
}
