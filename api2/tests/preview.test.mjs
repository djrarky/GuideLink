import { test } from 'node:test'
import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { runAction } from '../dist/guidelink-preview/plugin.js'
import { labelDigest } from '../src/identity.ts'

const payload = { region: 2, playlist_id: 9, epg_id: 8 }
const logo = id => 'https://d2n0069hmnqmmx.cloudfront.net/epgdata/1.0/newchanlogos/512/512/skychb' + id + '.png'
const manifest = JSON.parse(readFileSync('plugin.json', 'utf8'))

function fixture() {
  const name = 'Example Cinema'
  const slot = { name, number: 310, category: 'Movies' }
  const g = { id: 77, name, display_name: name, channel_id: '310.uk', additional_display_names: ['310'], icon: logo(31) }
  const guide = [g]
  const feeds = [1, 2, 3].map(id => ({
    id, name, title: name, title_custom: name, name_custom: name,
    playlist_id: payload.playlist_id, is_vod: false, channel: 310, stream_id_custom: '310.uk', fingerprint: String(id).repeat(64),
    enabled: id === 2, can_merge: true, failover_ids: id === 2 ? [3, 1] : [],
    catchup: '1', health: { live: true, video: { width: 1280, height: 720 } },
  }))
  const prefs = { prefer_catchup_as_primary: true, check_resolution: true, deactivate_failovers: true }
  const pack = {
    ...payload, version: 2, held: [],
    history: {},
    source: {
      metadata: { provider: 'sky', provider_source: 'tvchannellists', region: '2', region_fields: { num: 2, itv: 'Local' } },
      entries: [slot],
    },
  }
  function bind() {
    pack.history[310] = {
      name: slot.name, sid: '31', stream_id: '310.uk',
      confirmed: Object.fromEntries(feeds.map(c => [c.id, {
        fingerprint: c.fingerprint, provider_labels: labelDigest(c),
      }])),
    }
  }
  bind()
  // Force one row per page. The adapter has to keep going after a short page.
  const page = (rows, after) => rows.filter(c => c.id > after).slice(0, 1)
  const ctx = {
    dryRun: true,
    heartbeat() {},
    files: { readJson(key) { assert.equal(key, 'sky-2-9-8.json'); return pack } },
    playlists: { get: id => ({ id, syncing: false, scrubbing: false, auto_merge: { ...prefs } }) },
    channels: { list: p => {
      assert.equal(p.playlist_id, payload.playlist_id)
      assert.equal(p.is_vod, false)
      assert.deepEqual(p.with, ['health', 'failovers'])
      return structuredClone(page(feeds, p.after_id))
    } },
    epgs: { channels: (id, p) => ({ id, processing: false, channels: page(guide, p.after_id) }) },
    success: (_, data) => data,
    failure: message => { throw new Error(message) },
  }
  return { pack, slot, g, guide, feeds, prefs, ctx, bind, run: () => runAction('preview', payload, ctx) }
}

test('manifest exposes only a manual read-only action and rejects apply', () => {
  assert.equal(manifest.api_version, '2.1.0')
  assert.deepEqual(manifest.permissions.sort(), ['db_read', 'filesystem_read', 'queue_jobs'])
  assert.deepEqual(manifest.actions.map(a => [a.id, a.dry_run]), [['preview', true]])
  assert.ok(!manifest.hooks && !manifest.schedules)
  const { ctx, run } = fixture()
  assert.throws(() => runAction('sync', payload, ctx), /dry-run/)
  ctx.dryRun = false
  assert.throws(run, /dry-run/)
  ctx.dryRun = true
  delete ctx.epgs.channels
  assert.throws(run, /read access/)
})

test('stable equal scores use the enabled chain, ignoring a former primary', () => {
  const { run, feeds, pack } = fixture()
  feeds[0].failover_ids = [3]
  const original = structuredClone({ feeds, pack })
  const report = run()
  assert.deepEqual(report.projected[310], [2, 3, 1])
  assert.deepEqual(report.changes, [])
  assert.deepEqual(run(), report)
  assert.deepEqual({ feeds, pack }, original)
})

test('health precedes catch-up, then measured resolution, then saved order', () => {
  const { run, feeds } = fixture()
  feeds[0].health.video = { width: 3840, height: 2160 }
  feeds[0].catchup = '0'
  assert.deepEqual(run().projected[310], [2, 3, 1])
  feeds[0].catchup = '1'
  assert.deepEqual(run().projected[310], [1, 2, 3])
  feeds[0].health.live = false
  assert.deepEqual(run().projected[310], [2, 3, 1])
  for (const c of feeds) c.health.live = false
  assert.equal(run().primaries, 0)
})

test('the imported identity, provider, managed labels and quarantine are independent gates', () => {
  const { pack, feeds, g, run } = fixture()
  feeds[0].fingerprint = 'a'.repeat(64)
  feeds[1].title = 'Reused feed'
  feeds[2].title_custom = 'Manual edit'
  assert.deepEqual(run().review, { provider: 1, provider_labels: 1, name: 1 })
  pack.held.push(1)
  feeds[2].can_merge = false
  g.icon = 'https://invalid.example/skychb31.png'
  assert.deepEqual(run().review, { service: 1 })
  assert.equal(run().confirmed, 0)
})

test('a generic feed is eligible only when the local feed is unavailable', () => {
  const { feeds, slot, run, bind } = fixture()
  slot.name = 'ITV1'
  for (const c of feeds) c.title_custom = c.name_custom = slot.name
  feeds[0].title = feeds[0].name = 'UK: ITV1 HD'
  feeds[1].title = feeds[1].name = 'UK: ITV LOCAL HD'
  feeds[2].title = feeds[2].name = 'ITV1 London'
  bind()
  assert.deepEqual(run().projected[310], [2])
  feeds[1].health.live = false
  assert.deepEqual(run().projected[310], [1, 2])
})

test('UHD slots follow the guide, and a conflicting guide stops the preview', () => {
  const { guide, run, pack, slot } = fixture()
  pack.source.entries.push({ ...slot, number: 881 })
  slot.name += ' UHD'
  slot.uhd = true
  guide.push({ ...guide[0], id: 78, channel_id: '881.uk', additional_display_names: ['881'], name: 'ExampleUHD', icon: logo(32) })
  assert.equal(run().confirmed, 3)
  guide[1].additional_display_names = ['310']
  assert.throws(run, /Ambiguous/)
})

test('cross-service links are reported without importing their targets', () => {
  const { feeds, run } = fixture()
  feeds[0].failover_ids = [90]
  assert.deepEqual(run().cross_links, [{ from: 1, to: 90, active: false }])
  assert.deepEqual(run().projected[310], [2, 3, 1])
})

test('imports, cursor errors and concurrent health changes prevent a mixed preview', () => {
  const { ctx, feeds, run } = fixture()
  const get = ctx.playlists.get
  ctx.playlists.get = id => ({ ...get(id), scrubbing: true })
  assert.throws(run, /scrubber/)
  ctx.playlists.get = get
  ctx.heartbeat = progress => { if (progress === 80) feeds[0].health.live = false }
  assert.throws(run, /changed during preview/)
  ctx.channels.list = () => [feeds[0]]
  assert.throws(run, /cursor/)
})

test('PHP-compatible label digest preserves Unicode, escaped slashes and nulls', () => {
  const digest = createHash('sha256').update('["a\\/\\u25c9\\ud83d\\udcfa",""]').digest('hex')
  assert.equal(labelDigest({ title: 'a/◉📺', name: null }), digest)
})

test('disappeared feeds and changed identities cannot silently pass the comparison', () => {
  const { run, feeds, g } = fixture()
  feeds.pop()
  assert.equal(run().review.missing_feed, 1)
  g.icon = logo(32)
  assert.equal(run().review.service, 2)
  assert.equal(run().primaries, 0)
})

test('a missing baseline, stale region or unsupported merge profile stops the run', () => {
  const { run, pack, prefs } = fixture()
  pack.region = 3
  assert.throws(run, /baseline/)
  pack.region = 2
  pack.source.metadata.region = '3'
  assert.throws(run, /source cache/)
  pack.source.metadata.region = '2'
  prefs.deactivate_failovers = false
  assert.throws(run, /merge preferences/)
})

test('API 2.1 rejects incomplete, misplaced or changing host data', () => {
  const { ctx, run, feeds, pack } = fixture()
  const get = ctx.playlists.get
  let reads = 0
  ctx.playlists.get = id => ({ ...get(id), synced: String(++reads) })
  assert.throws(run, /changed during pagination/)
  ctx.playlists.get = get
  feeds[0].playlist_id++
  assert.throws(run, /incomplete live channel/)
  feeds[0].playlist_id--
  delete feeds[0].health
  assert.throws(run, /incomplete live channel/)
  pack.version = 1
  assert.throws(run, /version 2 baseline/)
})

test('a binding that failed migration cannot be matched by number', () => {
  const { pack, run } = fixture()
  pack.history[310].confirmed[3].fingerprint = null
  assert.deepEqual(run().review, { provider: 1 })
})
