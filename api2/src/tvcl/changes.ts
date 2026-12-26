import { lookupKey } from '../names.ts'
import { uhd } from '../sky.ts'
import type { Listing } from '../contracts.ts'
import { headers, tables } from './tables.ts'

export type Entry = Listing & { aliases: string[], sort?: string }
type Change = { date: string, market: string, current: string, type: string, destination: string, next: string }
const columns = ['date', 'region', 'devices', 'current epg number', 'current channel name',
  'type of change', 'new epg number', 'new channel name']

export function changes(text: string) {
  const rows: Record<number, Change[]> = {}
  let found = false
  for (const { grid } of tables(text, null)) {
    const keys = headers(grid[1])
    if (!columns.every((k, i) => keys[i] === k)) continue
    found = true
    for (const row of grid.slice(2)) {
      const [date = '', market = '', device, slot = '', current = '', type = '', destination = '', next = ''] =
        row.map(c => c.text)
      if (row.length < 8 || (device !== '' && device !== 'SkyQ') || !/^[1-9]\d{2}$/.test(slot)) continue
      const list = rows[Number(slot)] ??= []
      list.push({ date, market, current, type: type.toLowerCase(), destination, next })
    }
  }
  if (!found) throw new Error('Missing Sky Q changes table')
  return rows
}

// QuickJS has no Intl timeZone database. UK summer time changes on the
// last Sunday of March and October at 01:00 UTC.
function londonDay(now: number) {
  const y = new Date(now).getUTCFullYear()
  const change = (month: number) => {
    const end = Date.UTC(y, month, 31, 1)
    return end - new Date(end).getUTCDay() * 86400000
  }
  const offset = now >= change(2) && now < change(9) ? 3600000 : 0
  return new Date(now + offset).toISOString().slice(0, 10)
}

function future(date: string, today: string) {
  const parts = /^(\d\d)\/(\d\d)\/(\d\d)$/.exec(date)
  if (!parts) return false
  const iso = '20' + parts[3] + '-' + parts[2] + '-' + parts[1]
  const time = Date.parse(iso + 'T00:00:00Z')
  return Number.isFinite(time) && new Date(time).toISOString().slice(0, 10) === iso && iso > today
}

interface Claim { alias: string, display?: string }
function transition(entry: Entry, row: Change, today: string): Claim | undefined {
  if (!['rename', 'temporary rename', 'reversion'].includes(row.type) ||
      row.destination && row.destination !== String(entry.number)) return
  const listed = entry.name.replace(uhd, ' ').trim()
  const shifted = (s: string) => /\+\s*1$/.test(s)
  if ([row.current, row.next].some(s => !s || s.length > 80 || s.includes('??') || shifted(s) !== shifted(listed))) return
  if (row.current.toLowerCase() === listed.toLowerCase()) return { alias: row.next }
  // A future reversion can supply today's brand if the template still
  // carries the old name. Never anticipate the next rename.
  if (row.type === 'reversion' && entry.sort && !entry.aliases.length &&
      row.next.toLowerCase() === listed.toLowerCase() && future(row.date, today))
    return { alias: listed, display: row.current + (entry.uhd ? ' UHD' : '') }
}

export function applyChanges(entries: Entry[], rows: Record<number, Change[]>, applies: (s: string) => boolean, now: number) {
  const today = londonDay(now)
  const owners = new Set<string>()
  const pending = new Map<string, Map<Entry, Claim>>()
  for (const e of entries) {
    const key = (s: string) => (e.uhd ? 'uhd:' : '') + lookupKey(s)
    for (const name of [e.name, ...e.aliases]) owners.add(key(name))
    function claim(c: Claim) {
      const label = key(c.display ?? c.alias)
      if (!pending.has(label)) pending.set(label, new Map())
      pending.get(label)!.set(e, c)
    }
    if (e.sort && e.sort.length <= 80) claim({ alias: e.sort })
    const row = rows[e.number]?.find(r => applies(r.market))
    const change = row && transition(e, row, today)
    if (change) claim(change)
    delete e.sort
  }
  for (const [label, claims] of pending) {
    if (owners.has(label) || claims.size !== 1) continue
    for (const [entry, change] of claims) {
      entry.aliases.push(change.alias)
      if (change.display) entry.name = change.display
    }
  }
  return entries
}
