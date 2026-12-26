import rules from '../../../src/Sources/Countries/UK/regions.json'
import { separators } from '../names.ts'
import { column, headers, tables } from './tables.ts'

const countries = ['England', 'Scotland', 'Northern Ireland', 'Ireland', 'Wales']
export type Region = ReturnType<typeof regionFields>
function regionFields(row: string[], keys: string[], country: string, num: number) {
  const field = (...labels: string[]) => row[column(keys, ...labels)] ?? ''
  return {
    num, country, name: field('sky+ app', 'sky region', 'region name'),
    bbc_one: field('bbc one'), bbc_two: field('bbc two'),
    itv: row[keys.findIndex(k => /(?:stv|itv1)\b/.test(k) && !k.includes('+1'))] ?? '',
    itv_plus1: field('itv1 +1'),
    ch4: field('channel 4 hd', 'channel 4'), ch4_plus1: field('channel 4 +1'),
  }
}

export function mappings(text: string) {
  const regions: Record<number, Region> = {}
  for (const { heading, grid } of tables(text, 'region mapping')) {
    const country = countries.find(c => heading.includes(c.toLowerCase()))
    const keys = headers(grid[0])
    const id = column(keys, 'region #', 'region')
    if (id < 0 || column(keys, 'sky+ app', 'sky region', 'region name') < 0) continue
    for (const cells of grid.slice(1)) {
      const value = cells[id]?.text ?? ''
      if (!/^[1-9]\d*$/.test(value)) continue
      const num = Number(value)
      const region = regionFields(cells.map(c => c.text), keys, country ?? '', num)
      if (!Number.isSafeInteger(num) || regions[num] || !country || !region.name || !region.bbc_one)
        throw new Error('Duplicate or incomplete Sky region')
      regions[num] = region
    }
  }
  return regions
}

function tokens(r: Region) {
  if (r.country === 'Ireland') return ['Ire', 'Ireland']
  if (r.country === 'Scotland') return ['Scot', /stv/i.test(r.itv) ? 'ScotSTV' : 'ScotITVB']
  if (r.country === 'Northern Ireland' || /northern ireland/i.test(r.bbc_one)) return ['NI']
  if (r.country === 'Wales') return ['Wales']
  return /channel/i.test(r.name) && /isle/i.test(r.name) ? ['CI'] : ['Eng']
}

const key = (s: string) => separators(s.toUpperCase()).toLowerCase()
const title = (s: string) => s.replace(/(^|\s)[a-z]/g, v => v.toUpperCase())
const cleanup = rules.excl_suffix_cleanup.map(({ pattern, replace }) =>
  [new RegExp(pattern, 'gi'), replace.replace(/\\(\d)/g, '$$$1')] as const)

export function market(region: Region) {
  const codes = tokens(region)
  const values = new Set([region.name, region.bbc_one, region.bbc_two, region.itv, region.itv_plus1,
    region.ch4, region.ch4_plus1, ...codes].map(key).filter(v => v && v !== 'network'))
  for (const [name, labels] of Object.entries(rules.region_abbrevs)) {
    const group = [name.replaceAll('_', ' '), ...labels].map(key)
    if (group.some(v => values.has(v))) group.forEach(v => values.add(v))
  }
  for (const [name, members] of Object.entries(rules.region_groups))
    if (codes.some(c => members.includes(c))) codes.push(name)
  const matches = new RegExp('\\b(?:' + codes.join('|') + ')\\b', 'i')

  function applies(label: string) {
    const [include, exclude = ''] = label.split(/\b(?:excl(?:uding)?\.?|not)\s*/i, 2)
    return (!include?.trim() || matches.test(include)) && !matches.test(exclude)
  }

  // An excluded local variant supplies the main service's name. Other
  // variants remain separate channels in the regional section.
  function variant(label: string, name: string) {
    const area = label.slice(5).trim().toLowerCase()
    const parts = area.split(/[,&]/).map(v => v.trim()).filter(Boolean)
    const local = [area, ...parts].some(v => values.has(key(v)))
    const plain = name.replace(/\s*(HD|SD|UHD|4K)\b/gi, '').trim()
    const feed = /\s*\(([^)]+)\)$/.exec(plain)
    const base = plain.replace(/\s*\([^)]+\)$/, '').trim()
    const suffix = feed?.[1]?.trim() || cleanup.reduce((v, [re, to]) => v.replace(re, to), title(area)).trim()
    const aliases = parts.length > 1 && parts.every(p => rules.country_tokens.includes(p))
      ? parts.map(p => base + ' ' + title(p)) : []
    return { local, base, full: (base + ' ' + suffix).trim(), aliases }
  }
  return { applies, variant }
}
