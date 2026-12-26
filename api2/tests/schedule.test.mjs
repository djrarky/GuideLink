import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { runAction } from '../dist/sync/guidelink/plugin.js'
import { editor } from './editor.mjs'
import { payload } from './fixture.mjs'

const tick = { source: 'schedule' }
function setup(mode = 'apply') {
  const f = editor()
  const { ctx } = f
  // A known rebrand with a manual title on one member.
  f.pack.history[310].confirmed[1].managed = { name_custom: f.slot.name, title_custom: f.slot.name }
  f.feeds[0].title_custom = 'Example Cinema HD'
  f.slot.aliases = [f.slot.name]
  f.slot.name = 'Seasonal Movies'
  f.install()
  ctx.trigger = 'schedule'
  ctx.settings = { schedule_enabled: true, schedule_mode: mode, schedule_playlist_id: '9',
    schedule_epg_id: '8', schedule_region: 2 }
  ctx.files.readJson = () => assert.fail('Scheduling accessed the PHP export')
  ctx.http = { get: () => assert.fail('Scheduling initiated a request') }
  return { ...f, run: (body = tick) => runAction('scheduled_sync', body, ctx) }
}

test('only the sync package declares a schedule, disabled by default with preview at 05:45', () => {
  for (const path of ['guidelink-preview', 'native/guidelink-preview', 'sync/guidelink']) {
    const m = JSON.parse(readFileSync('dist/' + path + '/plugin.json'))
    const sync = path === 'sync/guidelink'
    assert.equal(m.api_version, sync ? '2.2.0' : '2.1.0')
    assert.equal(m.permissions.includes('scheduled_runs'), sync)
    assert.equal(m.capabilities.includes('scheduled'), sync)
    if (!sync) {
      assert.equal(m.schedules, undefined)
      continue
    }
    const settings = Object.fromEntries(m.settings.map(s => [s.id, s]))
    assert.equal(settings.schedule_enabled.default, false)
    assert.equal(settings.schedule_mode.default, 'preview')
    assert.equal(settings.schedule_cron.default, '45 5 * * *')
    assert.equal(settings.schedule_playlist_id.type, 'model_select')
    assert.equal(settings.schedule_epg_id.type, 'model_select')
    assert.deepEqual(m.schedules, [{ action: 'scheduled_sync', enabled_setting: 'schedule_enabled', cron_setting: 'schedule_cron' }])
  }
})

test('the scheduled action requires the real host trigger, envelope and previously imported target', () => {
  const f = setup()
  for (const trigger of ['manual', 'hook', 'scheduled']) {
    f.ctx.trigger = trigger
    assert.throws(f.run, /scheduler/)
  }
  f.ctx.trigger = 'schedule'
  for (const action of ['preview', 'refresh', 'sync', 'import_baseline'])
    assert.throws(() => runAction(action, payload, f.ctx), /manual/)
  for (const body of [null, {}, { ...tick, approval: 'x' }, { ...tick, playlist_id: 1 }])
    assert.throws(() => f.run(body), /scheduler/)
  f.ctx.dryRun = true
  assert.throws(f.run, /scheduler/)
  f.ctx.dryRun = false
  f.ctx.settings.schedule_region = 6
  assert.throws(f.run, /Import this target/)
  f.ctx.settings.schedule_region = null
  assert.throws(f.run, /positive Sky/)
  assert.deepEqual(f.applied, [])
})

test('a queued job rechecks opt-in, mode and owner at execution', () => {
  const f = setup()
  f.ctx.settings.schedule_mode = 'unknown'
  assert.throws(f.run, /Preview or Apply/)
  f.ctx.settings.schedule_mode = 'apply'
  f.ctx.user = null
  assert.throws(f.run, /editor user/)
  for (const value of [false, null, 'false', 'true', 1]) {
    f.ctx.settings.schedule_enabled = value
    assert.deepEqual(f.run(), { skipped: 'disabled' })
  }
  assert.equal(f.storage.revision, 1)
})

test('a scheduled preview never validates patches with a write-enabled host or issues an approval', () => {
  const f = setup('preview')
  const before = structuredClone(f.storage)
  f.ctx.channels.updateMany = f.ctx.channels.applyLive = () => assert.fail('writer reached in preview')
  const r = f.run()
  assert.equal(r.mode, 'preview')
  assert.equal(r.metadata_updates, 1)
  assert.equal(r.approval, undefined)
  assert.equal(r.projected, undefined)
  assert.deepEqual(f.storage, before)
})

test('scheduled apply preserves an edited title, updates only the managed name and repeats cleanly', () => {
  const f = setup()
  const plan = f.ctx.channels.planLive
  f.ctx.channels.planLive = s => ({ ...plan(s), links_changed: false })
  assert.equal(f.run().metadata_updates, 1)
  assert.deepEqual(f.batches[0].changes, [{ id: 1, name_custom: 'Seasonal Movies' }])
  assert.equal(f.feeds[0].title_custom, 'Example Cinema HD')
  const before = structuredClone(f.storage)
  const again = f.run()
  assert.equal(again.mode, 'apply')
  assert.equal(again.preserved_slots, 1)
  assert.deepEqual(again.applied, [])
  assert.equal(again.rows, 0)
  assert.equal(again.link_updates, 0)
  assert.deepEqual(f.storage, before)
  assert.equal(f.batches.length, 1)
})

test('a partial guide stops scheduled metadata changes before any writes', () => {
  const f = setup()
  const before = structuredClone(f.storage)
  f.add(311, 'Another service')
  f.guide[1].icon = null
  assert.throws(f.run, /identities/)
  assert.deepEqual(f.applied, [])
  assert.deepEqual(f.batches, [])
  assert.deepEqual(f.storage, before)
})

test('scheduled runs report deferred history and still check the final state revision', () => {
  const f = setup()
  const plan = f.ctx.channels.planLive
  f.ctx.channels.planLive = s => ({ ...plan(s), links_changed: false })
  f.run()
  const before = structuredClone(f.storage)
  f.add(311, 'Another service')
  f.guide[1].icon = null
  for (const mode of ['preview', 'apply']) {
    f.ctx.settings.schedule_mode = mode
    assert.equal(f.run().history_deferred, true)
    assert.deepEqual(f.storage, before)
  }
  f.ctx.heartbeat = progress => {
    if (progress === 99) f.storage.revision++
  }
  assert.throws(f.run, /history was not confirmed/)
  assert.deepEqual(f.storage.value, before.value)
})

test('a competing writer blocks scheduled work before reads, then the next tick can proceed', () => {
  const f = setup()
  const keys = []
  f.ctx.locks.acquire = key => { keys.push(key); return false }
  const read = f.ctx.state.read
  f.ctx.state.read = () => assert.fail('lock contention reached matching')
  assert.equal(f.run().skipped, 'writer')
  assert.deepEqual(keys, ['guidelink:12'])
  f.ctx.locks.acquire = () => true
  f.ctx.state.read = read
  assert.equal(f.run().metadata_updates, 1)
})

test('an active playlist import, scrubber or EPG import skips without updating state', () => {
  for (const operation of ['syncing', 'scrubbing', 'processing']) {
    const f = setup()
    const get = f.ctx.playlists.get
    const read = f.ctx.epgs.channels
    if (operation === 'processing') f.ctx.epgs.channels = (...args) => ({ ...read(...args), processing: true })
    else f.ctx.playlists.get = id => ({ ...get(id), [operation]: true })
    assert.equal(f.run().skipped, operation === 'processing' ? 'guide' : 'playlist')
    assert.equal(f.storage.revision, 1)
    assert.deepEqual(f.applied, [])
    assert.deepEqual(f.batches, [])
  }
})

test('losing the lock or a changed guide generation immediately before apply stops native writes', () => {
  for (const change of ['lock', 'guide', 'scrub']) {
    const f = setup()
    const get = f.ctx.playlists.get
    const guide = f.ctx.epgs.channels
    f.ctx.heartbeat = p => {
      if (p !== 85) return
      if (change === 'lock') f.ctx.locks.acquire = () => false
      if (change === 'guide') f.ctx.epgs.channels = (...args) => ({ ...guide(...args), synced: 'new' })
      if (change === 'scrub') f.ctx.playlists.get = id => ({ ...get(id), scrubbing: true })
    }
    assert.throws(f.run, /Stopped on 310/)
    assert.equal(f.storage.revision, 1)
    assert.deepEqual(f.applied, [])
    assert.deepEqual(f.batches, [])
  }
})

test('an operator change after live selection stops the metadata batch and ownership publication', () => {
  const f = setup()
  const read = f.ctx.channels.get
  f.ctx.channels.get = (...args) => {
    if (f.applied.length) f.feeds[0].name_custom = 'Edited while running'
    return read(...args)
  }
  assert.throws(f.run, /metadata was not confirmed/)
  assert.equal(f.applied.length, 1)
  assert.deepEqual(f.batches, [])
  assert.equal(f.feeds[0].name_custom, 'Edited while running')
  assert.equal(f.storage.revision, 1)
})

test('a save at scheduled batch entry survives the rejection and the next tick', () => {
  const f = setup()
  const before = structuredClone(f.storage)
  const update = f.ctx.channels.updateMany
  let attempts = 0
  f.ctx.channels.updateMany = rows => {
    attempts++
    f.feeds[0].name_custom = 'Example Cinema UHD'
    return update(rows)
  }
  assert.throws(f.run, /metadata was not confirmed/)
  assert.deepEqual(f.storage, before)
  assert.deepEqual(f.batches, [])
  assert.equal(f.run().metadata_updates ?? 0, 0)
  assert.equal(attempts, 1)
  assert.equal(f.feeds[0].name_custom, 'Example Cinema UHD')
  assert.equal(f.feeds[0].title_custom, 'Example Cinema HD')
})
