// One revisions query. Never follow a link or fetch a transclusion separately.
const channels = 'List of channels on Sky Q (United Kingdom & Ireland)'
const regions = 'Additional information for List of channels on Sky (UK and Ireland)'
const changes = 'Template:SkyEPGChanges'
const templates = [
  'CinPrem', 'CinSelect', 'CinHits', 'CinFamily', 'CinAction', 'CinGreats',
  'CinComedy', 'CinThriller', 'CinDrama', 'CinSci', 'Movies24', 'Movies24+',
  'GreatRomance', 'Clubland', 'NOW70s', 'NOW80s', 'NOW90s00s', 'NOWRock',
  'SpMainEv', 'SpPremL', 'SpFootball', 'SpPlus', 'SpCricket', 'SpGolf', 'SpF1',
  'SpTennis', 'SpNews', 'SpAction', 'SpRacing', 'SpMix', 'NickToons', 'NickJrToo', 'QVCExtra',
]
const titles = [channels, regions, ...templates.map(t => 'Template:' + t), changes]

export const wikiUrl = 'https://www.tvchannellists.com/wiki/api.php?action=query&prop=revisions&titles=' +
  encodeURIComponent(titles.join('|')).replaceAll('(', '%28').replaceAll(')', '%29') +
  '&rvslots=main&rvprop=ids%7Ctimestamp%7Ccontent%7Ccontentmodel&redirects=1&format=json&formatversion=2'

function included(text: string) {
  const matches = [...text.matchAll(/<onlyinclude>([\s\S]*?)<\/onlyinclude>/gi)]
  if (matches.length !== 1 || !matches[0]?.[1]?.trim()) throw new Error('Invalid template body')
  return matches[0][1].trim()
}

export function articles(body: string) {
  if (!body || body.length > 1024 * 1024) throw new Error('Unexpected response size')
  const data = JSON.parse(body)
  const query = data?.query
  if (data.error || data.continue || !Array.isArray(query?.pages) || !Array.isArray(query.redirects ?? []))
    throw new Error('Invalid MediaWiki response')
  const pages = new Map<string, string>()
  for (const page of query.pages) {
    const main = page.revisions?.[0]?.slots?.main
    if (typeof page.title !== 'string' || pages.has(page.title) || 'invalid' in page || 'missing' in page ||
        main?.contentmodel !== 'wikitext' || typeof main.content !== 'string' || !main.content.trim())
      throw new Error('Missing, duplicate or invalid MediaWiki revision')
    pages.set(page.title, main.content.replace(/<!--[\s\S]*?-->/g, ''))
  }
  for (const { from, to } of query.redirects ?? []) {
    if (!from.startsWith('Template:') || !to.startsWith('Template:') || !pages.has(to) || pages.has(from))
      throw new Error('Invalid template redirect')
    pages.set(from, pages.get(to)!)
  }
  if (titles.some(title => !pages.has(title))) throw new Error('Incomplete Sky Q response')
  const names = new Map<string, string>()
  for (const key of templates) {
    const text = included(pages.get('Template:' + key)!).replace(/<sup>[\s\S]*?<\/sup>/gi, '').trim()
    const label = text.replace(/<small>[\s\S]*?<\/small>/gi, '').replace(/<[^>]*>/g, '').trim()
    if (!label || label.includes('??') || text.includes('{{')) throw new Error('Unsupported name template')
    names.set(key, text)
  }
  return { channels: pages.get(channels)!, regions: pages.get(regions)!, changes: included(pages.get(changes)!), names }
}
