// The source uses a narrow, line-oriented subset of MediaWiki tables.
// Resolve spans before selecting columns, including multi-row EPG headings.
export interface Cell {
  text: string
  visible: string
  alias?: string
  sort?: string
  uhd: boolean
}

function clean(text: string) {
  return text.replace(/<[^>]*>/g, '').replace(/&(?:nbsp|#160);/gi, ' ').replace(/&amp;/gi, '&')
    .replace(/&quot;/gi, '"').replace(/&#39;|&apos;/gi, "'").replace(/\s+/g, ' ').trim()
}

function cell(raw: string, sort: string, names?: Map<string, string>, changes = false): Cell {
  let value = raw
  let hint: string | undefined
  if (changes) {
    value = value.replace(/{{SkyQ}}/gi, 'SkyQ').replace(/{{SkyGlass}}/gi, 'SkyGlass')
    if (/^{{(?!Res\|)/i.test(value)) value = '??'
  } else {
    const template = /^{{(?!Res\b|Play\b|font color\b)([^|{}]+)}}/i.exec(value)
    if (template) {
      const label = names?.get(template[1]!.trim())
      if (!label) throw new Error('Unresolved TVCL template')
      hint = sort
      value = label + value.slice(template[0].length)
    }
  }
  value = value.replace(/\[\[File:[^\]]*\]\]/gi, '').replace(/\[\[(?:[^\]|]+\|)?([^\]]+)\]\]/g, '$1')
    .replace(/{{font color\|[^|]+\|([^}]+)}}/gi, '$1').replace(/'{2,3}/g, '')
  const uhd = /{{Res\|(?:UHD|UHDR|4K)}}/i.test(value)
  if ((!sort || /\+\s*1$/.test(sort)) && !/\+1\s*{{/.test(value))
    value = value.replaceAll('{{Res|+1}}', ' +1')
  value = value.replace(/{{[^{}]+}}/g, '')
  const alias = /<small>\s*\(([^)]+)\)\s*<\/small>/i.exec(value)?.[1]
  return { text: clean(value), visible: clean(value.replace(/<small>[\s\S]*?<\/small>|<br\s*\/?>/gi, ' ')),
    alias: alias && clean(alias), sort: hint, uhd }
}

export type Grid = Cell[][]
export const headers = (row?: Cell[]) => row?.map(c => c.text.toLowerCase()) ?? []
export const column = (keys: string[], ...patterns: string[]) =>
  keys.findIndex(key => patterns.some(p => key.includes(p)))

export function tables(text: string, section: string | null, names?: Map<string, string>) {
  let active = section === null
  let heading = '', sort = ''
  let grid: Grid | undefined
  let y = 0, x = 0, count = 0
  const result: { heading: string, grid: Grid }[] = []
  for (const line of text.split('\n').map(s => s.trim())) {
    const title = /^(={2,4})(?!=)\s*(.*?)\s*\1$/.exec(line)
    if (title) {
      if (grid) throw new Error('Truncated TVCL table')
      heading = clean(title[2]!).toLowerCase()
      if (title[1]!.length === 2) {
        if (active) break
        active = section === heading
      }
      continue
    }
    if (!active || !line) continue
    if (line.startsWith('{|')) {
      if (grid) throw new Error('Nested TVCL table')
      grid = []
      y = x = 0
      sort = ''
    } else if (grid && line.startsWith('|}')) {
      result.push({ heading, grid: grid.filter(row => row.length) })
      grid = undefined
    } else if (grid && line.startsWith('|-')) {
      if (x) y++
      x = 0
      sort = ''
    } else if (grid && /^[!|]/.test(line)) {
      const content = line.replace(/^(?:!+|\|)\s*/, '')
      const cells = section === null ? content.split(line[0] === '!' ? '!!' : '||') : [content]
      for (let value of cells) {
        const attr = /^([a-z]+\s*=[^|]*)\|(.*)$/i.exec(value.trim())
        const rows = Number(/\browspan\s*=\s*["']?(\d+)/i.exec(attr?.[1] ?? '')?.[1] ?? 1)
        const cols = Number(/\bcolspan\s*=\s*["']?(\d+)/i.exec(attr?.[1] ?? '')?.[1] ?? 1)
        count += rows * cols
        if (rows < 1 || cols < 1 || rows > 100 || cols > 100 || count > 50000) throw new Error('Invalid table span')
        value = (attr?.[2] ?? value).trim()
        const logo = /{{sort\|([^|]*)\|/i.exec(value)
        if (logo) {
          sort = logo[1]!.trim()
          value = ''
        }
        const c = cell(value, sort, names, section === null)
        while (grid[y]?.[x]) x++
        for (let dy = 0; dy < rows; dy++) {
          const row: Cell[] = grid[y + dy] ??= []
          for (let dx = 0; dx < cols; dx++) row[x + dx] = c
        }
        x += cols
      }
    }
  }
  if (grid || !result.length) throw new Error('Missing or incomplete TVCL tables')
  return result
}
