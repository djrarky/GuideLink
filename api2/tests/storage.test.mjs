import assert from 'node:assert/strict'
import test from 'node:test'
import { runAction } from '../dist/sync/guidelink/plugin.js'
import { editor } from './editor.mjs'
import { payload, incoming } from './fixture.mjs'

const target = f => f.storage.value.targets['sky:9:8:2']
const noFile = () => assert.fail('Native actions must not read a PHP file')

test('an explicit import survives loss of the PHP file without storing historical hold grants', () => {
  const f = editor(false)
  f.pack.held[1] = true
  f.pack.profile.aliases.push({ target_stream_id: '310.uk', aliases: ['My Cinema'] })
  assert.throws(f.preview, /Import this target/)
  assert.equal(f.install().revision, 1)
  assert.equal(f.storage.revision, 1)
  assert.equal(f.cache.size, 1)
  assert.deepEqual(target(f).profile, f.pack.profile)
  assert.deepEqual(target(f).history, f.pack.history)
  assert.equal(target(f).source, undefined)
  assert.equal(target(f).held, undefined)
  assert.equal(f.applied.length, 0)
  f.ctx.files.readJson = noFile
  const before = structuredClone(f.storage)
  const preview = f.preview()
  assert.equal(preview.held, 0)
  assert.equal(preview.state_revision, 1)
  assert.deepEqual(preview.projected, { 310: [2, 3, 1] })
  assert.deepEqual(f.storage, before)
  assert.throws(f.install, /already been imported/)
  assert.deepEqual(f.storage, before)
})

test('storage refuses an unknown owner, an occupied writer lock or another target', () => {
  const f = editor(false)
  f.ctx.locks.acquire = () => false
  assert.throws(f.install, /in progress/)
  f.ctx.locks.acquire = () => true
  f.install()
  f.ctx.dryRun = true
  f.ctx.files.readJson = noFile
  for (const other of [{ playlist_id: 10 }, { epg_id: 2 }, { region: 1 }]) {
    assert.throws(() => runAction('preview', { ...payload, ...other }, f.ctx), /Import this target/)
  }
  f.ctx.user = null
  assert.throws(f.preview, /editor user/)
})

test('profiles for distinct playlists coexist and share identical cached sources', () => {
  const f = editor(false)
  f.install()
  const first = structuredClone(target(f))
  const second = { ...payload, playlist_id: 10 }
  f.pack.playlist_id = 10
  f.pack.profile.bundled = true
  f.ctx.files.readJson = path => {
    assert.equal(path, 'sky-2-10-8.json')
    return f.pack
  }
  for (const feed of f.feeds) feed.playlist_id = 10
  for (const group of f.groups) group.playlist_id = 10
  f.ctx.groups.list = ({ after_id }) => f.groups.filter(g => g.id > after_id)
  f.ctx.channels.list = ({ after_id }) => f.feeds.filter(c => c.id > after_id)
  assert.equal(runAction('import_baseline', second, f.ctx).revision, 2)
  assert.deepEqual(target(f), first)
  assert.equal(f.storage.value.targets['sky:10:8:2'].profile.bundled, true)
  assert.equal(f.cache.size, 1)
})

test('a stale approval or state revision during the reread prevents all live writes', () => {
  const f = editor()
  const review = f.preview()
  f.storage.revision++
  assert.throws(() => f.sync(review.approval), /plan changed/)
  const fresh = f.preview()
  f.ctx.heartbeat = p => { if (p === 80) f.storage.revision++ }
  assert.throws(() => f.sync(fresh.approval), /state changed/)
  assert.deepEqual(f.applied, [])
})

test('missing, changed or unsupported native data never falls back to the PHP baseline', () => {
  const f = editor()
  f.install()
  f.ctx.files.readJson = noFile
  const [entry] = f.cache.values()
  entry.entries[0].name = 'Tampered'
  assert.throws(f.preview, /cache/)
  f.cache.clear()
  assert.throws(f.preview, /cache/)
  f.storage.value.version = 99
  assert.throws(f.preview, /damaged/)
})

test('damaged evidence, oversized source data and failed cache writes cannot publish state', () => {
  const f = editor(false)
  f.pack.history[310].confirmed[1].fingerprint = 'invalid'
  assert.throws(f.install, /Invalid Sky/)
  f.bind()
  const fields = f.pack.source.metadata.region_fields
  fields.name = '£'.repeat(132000)
  assert.throws(f.install, /storage limit/)
  fields.name = 'Local'
  f.ctx.store.set = () => ({ saved: 0, dry_run: false })
  assert.throws(f.install, /cache write failed/)
  assert.equal(f.storage.revision, 0)
  assert.deepEqual(f.applied, [])
})

test('an interrupted apply never advances service evidence', () => {
  const f = editor()
  f.add(311, 'Other Cinema')
  const other = { ...f.feeds[0], id: 4 }
  incoming(other, 'Other Cinema')
  f.feeds.push(other)
  const { approval } = f.preview()
  const before = structuredClone(f.storage)
  const apply = f.ctx.channels.applyLive
  f.ctx.channels.applyLive = (s, rev) => {
    if (s.channel === 311) throw new Error('Refused')
    return apply(s, rev)
  }
  assert.throws(() => f.sync(approval), /Stopped on 311/)
  assert.equal(f.applied.length, 1)
  assert.deepEqual(f.storage, before)
})

test('only a completed sync advances history, and repeated observations do not write', () => {
  const f = editor()
  f.pack.history[310].confirmed[2].managed = { name_custom: 'Manual edit', title_custom: f.slot.name }
  f.pack.history[310].confirmed[1].fingerprint = null
  const { approval } = f.preview()
  assert.equal(f.storage.revision, 1)
  f.sync(approval)
  const confirmed = target(f).history[310].confirmed
  assert.equal(confirmed[1].fingerprint, f.feeds[0].fingerprint)
  assert.deepEqual(confirmed[1].managed, {})
  assert.deepEqual(confirmed[2].managed, { title_custom: f.slot.name })
  assert.equal(f.storage.revision, 2)
  f.sync(f.preview().approval)
  assert.equal(f.storage.revision, 2)
})

test('an incomplete guide cannot advance history and cancellation before publication preserves it', () => {
  const f = editor()
  f.g.icon = null
  f.sync(f.preview().approval)
  assert.equal(f.storage.revision, 1)
  const g = editor()
  const { approval } = g.preview()
  g.ctx.heartbeat = p => { if (p === 99) throw new Error('Cancelled') }
  assert.throws(() => g.sync(approval), /not confirmed/)
  assert.equal(g.storage.revision, 1)
})

test('preflight accounts for the whole state document before storing a cache entry', () => {
  const f = editor(false)
  f.pack.history[310].name = '£'.repeat(2 * 1024 * 1024)
  assert.throws(f.install, /storage limit/)
  assert.equal(f.cache.size, 0)
  assert.equal(f.storage.revision, 0)
})

test('a refused state write leaves no target and retry reuses the verified cache', () => {
  const f = editor(false)
  const replace = f.ctx.state.replace
  f.ctx.state.replace = () => ({ revision: 0, dry_run: true })
  assert.throws(f.install, /not confirmed/)
  assert.equal(f.storage.value, null)
  assert.equal(f.cache.size, 1)
  f.ctx.store.set = () => assert.fail('A retry must reuse the same entry')
  f.ctx.state.replace = replace
  assert.equal(f.install().revision, 1)
})

test('approved seasonal labels advance ownership after the editor confirms the batch', () => {
  const f = editor()
  for (const binding of Object.values(f.pack.history[310].confirmed))
    binding.managed = { title_custom: f.slot.name, name_custom: f.slot.name }
  f.slot.name = f.g.name = f.g.display_name = 'Seasonal Movies'
  const first = f.preview()
  assert.equal(first.names[310], 'Seasonal Movies')
  f.sync(first.approval)
  f.ctx.files.readJson = noFile
  assert.equal(target(f).history[310].name, 'Seasonal Movies')
  for (const feed of f.feeds) {
    assert.equal(feed.title_custom, 'Seasonal Movies')
    assert.equal(feed.name_custom, 'Seasonal Movies')
  }
  const again = f.preview()
  assert.equal(again.names[310], first.names[310])
  assert.deepEqual(again.projected, first.projected)
  assert.equal(again.metadata.updates, 0)
  f.feeds[0].title = f.feeds[0].name = 'Unrelated Network'
  assert.throws(() => f.sync(again.approval), /changed|missing services/)
})

test('a partial guide cannot confirm a profile edit or authorize scheduled writes', () => {
  const f = editor()
  f.sync(f.preview().approval)
  runAction('edit_profile', { ...payload, revision: f.storage.revision, profile_name: 'Edited' }, f.ctx)
  const pending = structuredClone(f.storage)
  const icon = f.g.icon
  f.g.icon = null
  assert.throws(f.preview, /identities/)
  f.ctx.trigger = 'schedule'
  f.ctx.dryRun = false
  f.ctx.settings = { schedule_enabled: true, schedule_mode: 'apply', schedule_playlist_id: payload.playlist_id,
    schedule_epg_id: payload.epg_id, schedule_region: payload.region }
  assert.throws(() => runAction('scheduled_sync', { source: 'schedule' }, f.ctx), /reviewed sync/)
  assert.deepEqual(f.storage, pending)
  f.ctx.trigger = 'manual'
  f.g.icon = icon
  f.sync(f.preview().approval)
  assert.equal(target(f).needsReview, undefined)
})
