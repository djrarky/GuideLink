import assert from 'node:assert/strict'
import { test } from 'node:test'
import { runAction } from '../dist/sync/guidelink/plugin.js'
import { editor } from './editor.mjs'
import { payload } from './fixture.mjs'
import { wikiUrl } from '../src/tvcl/wiki.ts'

const attempt = 'tvcl:sky-q:attempt'
const shared = 'tvcl:sky-q:v1'
const titles = new URL(wikiUrl).searchParams.get('titles').split('|')
const [channels, regions] = titles
const changes = 'Template:SkyEPGChanges'
const table = (heading, ...rows) => ['===' + heading + '===', '{|', rows.join('\n|-\n'), '|}'].join('\n')
const included = s => '<onlyinclude>\n' + s + '\n</onlyinclude>'
const header = '! UK\n! Ire\n! Channel logo\n! Channel name'
const listing = (n, name) => '|' + n + '\n|\n|\n|' + name

// All page contents are synthetic. Include one redirect and return pages
// in reverse order, as request order is not a binding to channel numbers.
function response() {
  const articles = {
    [regions]: '==Region mapping==\n' + table('England',
      '! Region #\n! Sky+ app region name\n! BBC One HD\n! ITV1 HD',
      '|2\n|Local\n|rowspan="2"|Example\n|Local', '|3\n|Other\n|Other'),
    [channels]: [
      '==Channels on electronic programme guide==',
      table('Entertainment & Documentaries', header, listing(101, 'Example One')),
      table('Movies', header, '|310\n|\n|{{sort|Example Cinema|file}}\n|{{CinDrama}}'),
      table('Sports', header, listing(401, 'Example Sport {{Res|UHD}}'), listing(857, 'Example Sport')),
      table('Regional & Interactive', '! UK\n! Excl.\n! Channel name',
        '|970\n|Excl. Local\n|Example One HD', '|971\n|Excl. Other\n|Example One HD'),
    ].join('\n'),
    [changes]: included(table('Upcoming', '! Date !! Region !! Devices !! Current EPG number !! Current channel name !! Type of change !! New EPG number !! New channel name',
      '! Date !! Region !! Devices !! Current EPG number !! Current channel name !! Type of change !! New EPG number !! New channel name',
      '|12/01/30||UK||{{SkyGlass}}||310||Example Cinema||Rename||||Glass only',
      '|12/01/30||UK||{{SkyQ}}||310||Example Cinema||Rename||||Next Cinema')),
    'Template:CinDrama': included('Example Cinema'),
  }
  const pages = titles.map(name => ({
    title: name === 'Template:Movies24+' ? 'Template:Movies24Plus' : name,
    revisions: [{ slots: { main: { contentmodel: 'wikitext', content: articles[name] ?? included('Unused') } } }],
  })).reverse()
  return { query: { pages, redirects: [{ from: 'Template:Movies24+', to: 'Template:Movies24Plus' }] } }
}

function source() {
  const f = editor(false)
  const urls = [], ttls = new Map()
  const body = response()
  f.ctx.settings = { min_channels: 4, transport: 'scrape_do' }
  f.ctx.files.read = path => {
    assert.equal(path, 'scrape-do.token')
    return 'private+test\n'
  }
  f.ctx.http = { get(url, options) {
    urls.push(url)
    assert.equal(options.timeout, 60)
    return { status: 200, headers: { 'Scrape.do-Request-Cost': '1', 'scrape.do-remaining-credits': '87' },
      body: JSON.stringify(body) }
  } }
  f.ctx.store.delete = key => f.cache.delete(key)
  const set = f.ctx.store.set
  f.ctx.store.set = (key, data, options) => {
    ttls.set(key, options?.ttl)
    return set(key, data)
  }
  const refresh = (target = payload) => {
    f.ctx.dryRun = false
    return runAction('refresh', target, f.ctx)
  }
  const content = title => body.query.pages.find(p => p.title === title).revisions[0].slots.main
  f.install()
  return { ...f, urls, body, content, ttls, refresh }
}

test('one standard request serves both regions, independent of previews and syncs', () => {
  const f = source()
  const second = { ...payload, region: 3 }
  const pack = structuredClone(f.pack)
  pack.region = 3
  pack.source.metadata.region = '3'
  pack.source.metadata.region_fields.num = 3
  f.ctx.files.readJson = () => pack
  runAction('import_baseline', second, f.ctx)
  f.ctx.files.readJson = () => assert.fail('Export read after migration')
  const old = f.preview()
  assert.equal(f.urls.length, 0)
  const downloaded = f.refresh()
  assert.equal(downloaded.credits_used, 1)
  assert.equal(downloaded.credits_remaining, 87)
  assert.equal(downloaded.changed, true)
  assert.equal(downloaded.channels, 5)
  assert.equal(f.ttls.get(attempt), 86400)
  assert.equal(f.ttls.get(shared), 2 * 86400)
  const url = new URL(f.urls[0])
  assert.equal(url.origin, 'https://api.scrape.do')
  assert.equal(url.searchParams.get('token'), 'private+test')
  assert.equal(url.searchParams.get('url'), wikiUrl)
  assert.equal(url.searchParams.get('render'), 'false')
  assert.equal(url.searchParams.get('super'), 'false')
  assert.equal(titles.length, 36)
  assert.equal(new Set(titles).size, 36)
  assert.equal(f.refresh().changed, false)
  const other = f.refresh(second)
  assert.equal(other.from_cache, true)
  assert.equal(other.credits_used, 0)
  assert.equal(other.requests, 0)
  const lineups = [...f.cache.values()].filter(v => v.entries)
  assert.equal(lineups.length, 2)
  assert.equal(lineups[0].entries[0].name, 'Example One Local')
  assert.equal(lineups[1].entries[0].name, 'Example One Other')
  assert.equal(lineups[1].metadata.region_fields.bbc_one, 'Example')
  assert.equal(lineups[0].entries.find(e => e.number === 401).name, 'Example Sport UHD')
  assert.deepEqual(lineups[0].entries.find(e => e.number === 310).aliases, ['Next Cinema'])
  assert.throws(() => f.sync(old.approval), /changed/)
  const current = f.preview()
  assert.deepEqual(current.projected, old.projected)
  f.sync(current.approval)
  assert.equal(f.urls.length, 1)
  assert.doesNotMatch(JSON.stringify([downloaded, f.storage, [...f.cache]]), /private|api\.scrape\.do/)
})

test('a timeout reserves the daily attempt even across actions and never leaks the request', () => {
  const f = source()
  const before = f.preview()
  f.ctx.http.get = url => { f.urls.push(url); throw new Error('Failed ' + url) }
  assert.throws(f.refresh, error => /download failed/.test(error.message) && !error.message.includes('private'))
  assert.throws(f.refresh, /24 hours/)
  assert.deepEqual(f.preview(), before)
  assert.equal(f.urls.length, 1)
  assert.equal(f.cache.has(shared), false)
})

test('direct HTTPS cannot use the token or fall back to Scrape.do', () => {
  const f = source()
  delete f.ctx.settings.transport
  f.ctx.files.read = () => assert.fail('Direct transport read a token')
  f.ctx.http.get = url => { f.urls.push(url); return { status: 403, body: 'blocked' } }
  assert.throws(f.refresh, /download failed/)
  assert.throws(f.refresh, /24 hours/)
  assert.deepEqual(f.urls, [wikiUrl])
})

test('missing key, writer contention, cancellation and failed reservation prevent a paid request', () => {
  const f = source()
  f.ctx.locks.acquire = () => false
  assert.throws(f.refresh, /progress/)
  f.ctx.locks.acquire = () => true
  f.ctx.files.read = () => null
  assert.throws(f.refresh, /token/)
  f.ctx.files.read = () => 'example'
  f.ctx.heartbeat = () => { throw new Error('cancelled') }
  assert.throws(f.refresh, /cancelled/)
  f.ctx.heartbeat = () => {}
  f.ctx.store.set = () => ({ saved: 0, dry_run: false })
  assert.throws(f.refresh, /not confirmed/)
  assert.equal(f.urls.length, 0)
  assert.equal(f.cache.has(attempt), false)
})

test('incomplete pages, unsupported templates and damaged tables preserve the last good source', () => {
  for (const damage of [
    f => f.body.query.pages.pop(),
    f => f.body.query.pages.push(f.body.query.pages[0]),
    f => { f.body.continue = {} },
    f => { f.content('Template:CinDrama').content = included('{{Other}}') },
    f => { f.content(regions).content += '\n{|'},
    f => { f.content(channels).content = f.content(channels).content.replace('Example Sport', 'Bad').replace('857', '401') },
    f => { f.content(regions).content = f.content(regions).content.replace('rowspan="2"', 'rowspan="150"') },
    f => { f.content(changes).content = included('Missing changes') },
    f => { f.ctx.settings.min_channels = 6 },
  ]) {
    const f = source(), previous = f.preview()
    damage(f)
    assert.throws(f.refresh, /Keeping the last verified lineup/)
    assert.throws(f.refresh, /24 hours/)
    assert.equal(f.urls.length, 1)
    assert.equal(f.cache.has(shared), false)
    assert.deepEqual(f.preview(), previous)
  }
})

test('a blocked direct request permits a deliberate switch without resetting the paid limit', () => {
  const f = source()
  f.ctx.http.get = url => { f.urls.push(url); return { status: 403, headers: {}, body: 'blocked' } }
  for (const transport of ['direct', 'scrape_do', 'direct', 'scrape_do']) {
    f.ctx.settings.transport = transport
    assert.throws(f.refresh, f.urls.length < 2 ? /HTTP 403/ : /24 hours/)
  }
  assert.equal(f.urls.length, 2)
  assert.equal(f.urls[0], wikiUrl)
  assert.equal(new URL(f.urls[1]).origin, 'https://api.scrape.do')
})

test('cached data cannot bypass the region, minimum or drop checks', () => {
  for (const field of ['region', 'size', 'drop']) {
    const f = source()
    f.refresh()
    const before = f.preview()
    if (field === 'size') f.ctx.settings.min_channels = 10
    else {
      // Emulate the end of the native TTL for both entries.
      f.cache.delete(shared)
      f.cache.delete(attempt)
      if (field === 'region') f.content(regions).content = f.content(regions).content.replace('! ITV1 HD', '! Unknown')
      else {
        f.content(channels).content = f.content(channels).content.replace('|857', '|')
        f.ctx.settings.max_drop_percent = 10
      }
    }
    assert.throws(f.refresh, /regional, size or guide checks/)
    assert.deepEqual(f.preview(), before)
    assert.equal(f.urls.length, field === 'size' ? 1 : 2)
  }
})

test('a shared snapshot is verified before use and tampering does not trigger another download', () => {
  const f = source()
  const receipt = f.refresh(), previous = f.preview()
  assert.equal(receipt.changed, true)
  f.cache.get(shared).catalogue.rows[0].name = 'Wrong name'
  assert.throws(f.refresh, /cache failed verification/)
  assert.deepEqual(f.preview(), previous)
  assert.equal(f.urls.length, 1)
})

test('a failed publication keeps the previous revision, then reuses the paid download on retry', () => {
  const f = source()
  const previous = f.preview()
  const replace = f.ctx.state.replace
  f.ctx.state.replace = () => { throw new Error('simulated conflict') }
  assert.throws(f.refresh, /storage write was not confirmed/)
  assert.deepEqual(f.preview(), previous)
  f.ctx.state.replace = replace
  const retry = f.refresh()
  assert.equal(retry.from_cache, true)
  assert.equal(retry.credits_used, 0)
  assert.equal(retry.changed, true)
  assert.equal(f.refresh().revision, retry.revision)
  assert.equal(f.urls.length, 1)
})

test('a missing receipt stays unknown and a retry cannot fetch after mid-run cancellation', () => {
  const f = source()
  const get = f.ctx.http.get
  f.ctx.http.get = (...args) => ({ ...get(...args), headers: {} })
  assert.equal(f.refresh().credits_used, null)
  const g = source()
  const before = g.preview()
  g.ctx.heartbeat = p => { if (p === 50) throw new Error('cancelled') }
  assert.throws(g.refresh, /cancelled/)
  assert.throws(g.refresh, /24 hours/)
  assert.deepEqual(g.preview(), before)
  assert.equal(g.urls.length, 1)
})

test('a stale guide, unsupported trigger or active import blocks publication', () => {
  const f = source()
  const before = f.preview()
  assert.throws(() => runAction('refresh', payload, f.ctx), /manual/)
  f.ctx.trigger = 'scheduled'
  assert.throws(f.refresh, /manual/)
  f.ctx.trigger = 'manual'
  const channels = f.ctx.epgs.channels
  f.ctx.epgs.channels = (id, options) => ({ ...channels(id, options), processing: true })
  assert.throws(f.refresh, /Guide import active/)
  assert.equal(f.urls.length, 0)
  f.ctx.epgs.channels = channels
  f.ctx.heartbeat = p => { if (p === 95) f.g.name = 'Changed' }
  assert.throws(f.refresh, /inputs changed/)
  assert.equal(f.cache.has(shared), false)
  assert.equal(f.storage.revision, before.state_revision)
  assert.equal(f.urls.length, 1)
})

test('future reversion hints do not persist as display names after cache expiry', () => {
  const f = source()
  const page = f.content(changes)
  page.content = page.content.replace('Example Cinema||Rename||||Next Cinema', 'Winter Cinema||Reversion||||Example Cinema')
  const now = Date.now
  try {
    Date.now = () => Date.parse('2030-01-11T21:00:00Z')
    f.refresh()
    assert.equal(f.preview().names[310], 'Winter Cinema')
    Date.now = () => Date.parse('2030-01-14T21:00:00Z')
    f.cache.delete(attempt)
    assert.equal(f.refresh().from_cache, false)
    assert.equal(f.preview().names[310], 'Example Cinema')
    assert.equal(f.urls.length, 2)
  } finally {
    Date.now = now
  }
})
