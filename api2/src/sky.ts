import type { Baseline, GuideRow, Listing } from './contracts.ts'

const uhd = /(?:UHD|\bUltra[\s-]*HD|\b4K|\b2160p)\b/i
const skyLogo = /^https:\/\/d2n0069hmnqmmx\.cloudfront\.net\/epgdata\/1\.0\/newchanlogos\/[0-9]+\/[0-9]+\/skychb([1-9][0-9]{0,9})\.png(?:\?[^#]*)?$/

interface Slot {
  stream: string
  serviceId?: string
  uhd: boolean
  standard: boolean
}

function numberedGuide(rows: GuideRow[]) {
  const slots = new Map<number, Slot>()
  const streams = new Set<string>()
  const ids = new Set<string>()
  for (const row of rows) {
    const names = [row.name, row.display_name, ...(row.additional_display_names ?? [])]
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
      stream, serviceId,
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
  return entries.filter(e => !omitted.has(e))
}

export class SkySource {
  constructor(private source: Baseline['source']) {}

  channelsForRegion(region: number, rows: GuideRow[]) {
    const { metadata, entries } = this.source
    if (metadata.provider !== 'sky' || metadata.provider_source !== 'tvchannellists' ||
        Number(metadata.region) !== region || Number(metadata.region_fields.num) !== region ||
        !Array.isArray(entries) || entries.length === 0) {
      throw new Error('Wrong or empty Sky source cache')
    }
    const slots = numberedGuide(rows)
    const lineup = new Map<number, Listing & Slot>()
    const used = new Set<number>()
    for (const entry of entries) {
      if (!Number.isSafeInteger(entry.number) || entry.number < 1 || !entry.name?.trim() || used.has(entry.number))
        throw new Error('Invalid or duplicate source slot')
      used.add(entry.number)
    }
    for (const entry of align(entries.map(e => ({ ...e })), slots)) {
      const slot = slots.get(entry.number)
      if (slot) lineup.set(entry.number, { ...entry, ...slot })
    }
    if (!lineup.size) throw new Error('No source slots mapped to the guide')
    return lineup
  }
}
