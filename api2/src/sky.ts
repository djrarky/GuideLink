import type { Baseline, GuideRow, Listing, Profile } from './contracts.ts'

import aliases from '../../src/AliasSets/sky-uk.json'
import regions from '../../src/Sources/Countries/UK/regions.json'
import { lookupKey, normalize, unique } from './names.ts'

export const uhd = /(?:UHD|\bUltra[\s-]*HD|\b4K|\b2160p)\b/i
const skyLogo = /^https:\/\/d2n0069hmnqmmx\.cloudfront\.net\/epgdata\/1\.0\/newchanlogos\/[0-9]+\/[0-9]+\/skychb([1-9][0-9]{0,9})\.png(?:\?[^#]*)?$/

interface Slot {
  stream: string
  serviceId?: string
  uhd: boolean
  standard: boolean
  labels: string[]
}

export function numberedGuide(rows: GuideRow[]) {
  const slots = new Map<number, Slot>()
  const streams = new Set<string>()
  const ids = new Set<string>()
  for (const row of rows) {
    const names = [row.display_name, row.name, ...(row.additional_display_names ?? [])]
      .map(name => name?.trim() ?? '')
    const labels = names.filter(name => /^\d+$/.test(name))
    const numbers = new Set(labels.length ? labels : names.flatMap(name => {
      const match = /^([1-9]\d{0,4})\s+\p{L}/u.exec(name)
      return match ? [match[1]!] : []
    }))
    if (numbers.size > 1) throw new Error('Conflicting guide number labels')
    const [label] = numbers
    const stream = row.channel_id.trim()
    if (!label || label.startsWith('0') || !stream) continue
    const number = Number(label)
    const serviceId = skyLogo.exec(row.icon ?? '')?.[1]
    if (!Number.isSafeInteger(number) || slots.has(number) || streams.has(stream) ||
        (serviceId && ids.has(serviceId))) {
      throw new Error('Ambiguous Sky guide identity')
    }
    slots.set(number, {
      stream, serviceId, labels: unique(names.filter(name => /\p{L}/u.test(name))),
      uhd: names.some(name => uhd.test(name)),
      standard: names.some(name => /(?:HD|SD)\b/i.test(name) && !uhd.test(name)),
    })
    streams.add(stream)
    if (serviceId) ids.add(serviceId)
  }
  return slots
}

// TV Channel Lists may put UHD on the lower slot. Sky's imported guide
// decides which of two otherwise identical services has the UHD badge.
function align(entries: Listing[], guide: Map<number, Slot>) {
  const standard = new Map(entries.filter(e => !e.uhd).map(e => [e.name.toLowerCase(), e]))
  const omitted = new Set<Listing>()
  for (const high of entries.filter(e => e.uhd)) {
    const base = standard.get(high.name.replace(uhd, '').trim().toLowerCase())
    if (!base) continue
    base.category = high.category = high.number < base.number ? high.category : base.category
    const a = guide.get(high.number)
    const b = guide.get(base.number)
    if (!a || !b) {
      if (a) base.number = high.number
      omitted.add(high)
    } else if (b.uhd && !a.uhd) {
      const number = high.number
      high.number = base.number
      base.number = number
    } else if (!a.uhd && a.standard) {
      base.number = Math.min(base.number, high.number)
      omitted.add(high)
    }
  }
  return entries.filter(e => !omitted.has(e)).sort((a, b) => a.number - b.number)
}

export class SkySource {
  constructor(private source: Baseline['source']) {}

  private prepare(region: number, rows: GuideRow[]) {
    const { metadata, entries } = this.source
    if (metadata.provider !== 'sky' || metadata.provider_source !== 'tvchannellists' ||
        Number(metadata.region) !== region || Number(metadata.region_fields.num) !== region ||
        !Array.isArray(entries) || entries.length === 0) {
      throw new Error('Wrong or empty Sky source cache')
    }
    const slots = numberedGuide(rows)

    const used = new Set<number>()
    for (const entry of entries) {
      if (!Number.isSafeInteger(entry.number) || entry.number < 1 || !entry.name?.trim() || used.has(entry.number))
        throw new Error('Invalid or duplicate source slot')
      used.add(entry.number)
    }
    const aligned = align(entries.map(e => ({ ...e })), slots)
    if (!aligned.some(e => slots.has(e.number))) throw new Error('No source slots mapped to the guide')
    return { aligned, slots }
  }

  channelsForRegion(region: number, rows: GuideRow[], profile?: Profile) {
    const { aligned, slots } = this.prepare(region, rows)
    const lineup = new Map<number, Service>()
    const areas = regionalNames(this.source.metadata.region_fields)
    for (const entry of aligned) {
      const slot = slots.get(entry.number)
      if (!slot && !profile) continue
      const area = !entry.uhd && slot && !regions.regional_alternate_categories.includes(entry.category)
        ? areas.get(lookupKey(entry.name)) : undefined
      lineup.set(entry.number, {
        ...service(entry, slot), area,
        aliases: unique([...(entry.aliases ?? []), ...(area?.names ?? [])]),
      })
    }
    if (profile) {
      addGuideNames(lineup, slots)
      addProfileAliases(lineup, profile)
    }
    return lineup
  }
}

type Area = { base: string, names: string[] }
export interface Service extends Listing {
  stream: string
  serviceId?: string
  guideOnly: boolean
  labels: string[]
  aliases: string[]
  explicit: string[]
  withheld: string[]
  area?: Area
}

function service(entry: Listing, slot?: Slot, guideOnly = false): Service {
  return {
    ...entry, stream: slot?.stream ?? '', serviceId: slot?.serviceId, labels: slot?.labels ?? [],
    guideOnly, aliases: entry.aliases ?? [], explicit: [], withheld: [],
  }
}

function regionalNames(fields: Record<string, string | number>) {
  const areas = new Map<string, Area>()
  for (const [base, rule] of Object.entries(regions.regional_services)) {
    const region = String(fields[rule.field] ?? '').trim()
    if (!region || region.toLowerCase() === 'network') continue
    const names = rule.labels.flatMap(label => {
      const shift = /^(.+) (\+\d+)$/.exec(label)
      const local = label + ' ' + region
      return shift ? [local, shift[1] + ' ' + region + ' ' + shift[2]] : [local]
    })
    for (const name of [base, ...names]) areas.set(lookupKey(name), { base, names })
  }
  return areas
}

// Alias ownership is scoped to the UHD or standard catalogue. Two services
// sharing a guide label cannot both claim it as an automatic alias.
function ownersOf(lineup: Map<number, Service>, includeGuide: boolean) {
  const owners = new Map<string, Set<number>>()
  function claim(s: Service, name: string) {
    const key = ownerKey(s, name)
    const numbers = owners.get(key) ?? new Set<number>()
    numbers.add(s.number)
    owners.set(key, numbers)
    return numbers
  }
  for (const s of lineup.values())
    for (const name of [s.name, ...s.aliases, ...(includeGuide ? s.labels : [])]) claim(s, name)
  return { owners, claim }
}

const ownerKey = (s: Service, name: string) => (s.uhd ? 'uhd:' : '') + lookupKey(name)

function addGuideNames(lineup: Map<number, Service>, slots: Map<number, Slot>) {
  const { owners } = ownersOf(lineup, true)
  for (const s of lineup.values()) {
    const safe = s.labels.filter(name => lookupKey(name) && owners.get(ownerKey(s, name))?.size === 1)
    s.aliases = unique([...s.aliases, ...safe])
  }
  for (const [number, slot] of slots) {
    if (lineup.has(number) || !slot.labels.length) continue
    const duplicates = unique(slot.labels.flatMap(name => [...(owners.get(lookupKey(name)) ?? [])]))
    if (!duplicates.length) {
      lineup.set(number, service({ number, name: slot.labels[0]!, category: 'Other', aliases: slot.labels }, slot, true))
    } else if (duplicates.length === 1 && slot.uhd) {
      const base = lineup.get(duplicates[0]!)!
      if (base.stream && !slots.get(base.number)?.uhd)
        lineup.set(number, service({ number, name: base.name + ' UHD', category: base.category, aliases: slot.labels, uhd: true }, slot, true))
    }
  }
}

function addProfileAliases(lineup: Map<number, Service>, profile: Profile) {
  const { owners, claim } = ownersOf(lineup, false)
  const targets = new Map([...lineup.values()].filter(s => s.stream).map(s => [s.stream, s]))
  function add(id: string, names: string[], expected?: string[]) {
    const target = targets.get(id)
    if (!target) return
    const verified = !expected || target.labels.some(label => expected.includes(lookupKey(label)))
    for (const name of names) {
      const other = [...(owners.get(ownerKey(target, name)) ?? [])].some(n => n !== target.number)
      if (!verified || other || !lookupKey(name)) {
        if (!expected) throw new Error('Invalid or conflicting custom alias for ' + id)
        target.withheld.push(name)
      } else {
        claim(target, name)
        target.explicit.push(normalize(name))
      }
    }
  }
  if (profile.bundled) {
    for (const row of aliases.entries)
      add(row.target_stream_id, row.aliases, [row.target_name, ...('guide_names' in row ? row.guide_names ?? [] : [])].map(lookupKey))
  }
  for (const row of profile.aliases) add(row.target_stream_id, row.aliases)
}
