import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { runAction } from '../dist/sync/guidelink/plugin.js'
import { runAction as previewOnly } from '../dist/native/guidelink-preview/plugin.js'
import { syncFixture, incoming, payload } from './fixture.mjs'

const version = '1'.repeat(64)

function editor() {
  const f = syncFixture()
  const { ctx, feeds } = f
  const applied = []
  for (const feed of feeds) feed.held_by_this_plugin = false
  ctx.trigger = 'manual'
  ctx.expectedExtras = ['health', 'failovers', 'holds']
  ctx.channels.planLive = ({ candidates, hold, channel }) => {
    const primary = feeds.find(c => candidates.includes(c.id) && c.enabled)
    const first = primary?.id ?? candidates[0]
    const order = [...new Set([...(primary?.failover_ids ?? []), ...candidates])]
    const failovers = order.filter(id => id !== first && candidates.includes(id))
    const changed = [...hold, ...candidates.filter(id => feeds.find(f => f.id === id).held_by_this_plugin)]
    return { primary: first, failovers, changed, links_changed: true, applied: false, revision: version }
  }
  ctx.channels.applyLive = (selection, revision) => {
    const plan = ctx.channels.planLive(selection)
    assert.equal(revision, plan.revision)
    applied.push(selection)
    return { ...plan, applied: true }
  }
  const preview = () => {
    ctx.dryRun = true
    return runAction('preview', payload, ctx)
  }
  const sync = approval => {
    ctx.dryRun = false
    return runAction('sync', { ...payload, approval }, ctx)
  }
  return { ...f, preview, sync, applied }
}

test('only the separate, manual sync package can write, after review', () => {
  for (const path of ['guidelink-preview', 'native/guidelink-preview', 'sync/guidelink']) {
    const m = JSON.parse(readFileSync('dist/' + path + '/plugin.json'))
    const writer = path === 'sync/guidelink'
    assert.equal(m.id, writer ? 'guidelink' : 'guidelink-preview')
    assert.equal(m.permissions.includes('db_write'), writer)
    assert.equal(m.hooks, undefined)
    assert.equal(m.actions[0].dry_run, true)
    assert.equal(m.actions.length, writer ? 2 : 1)
    if (writer) {
      assert.equal(m.actions[1].dry_run, false)
      assert.equal(m.actions[1].fields.at(-1).id, 'approval')
    }
  }
  const f = editor()
  const review = f.preview()
  assert.deepEqual(review.services, [310])
  assert.throws(() => runAction('sync', payload, f.ctx), /manual/)
  assert.throws(() => f.sync(), /approval/)
  assert.throws(() => previewOnly('sync', payload, f.ctx), /dry-run/)
  f.ctx.trigger = 'scheduled'
  assert.throws(() => f.sync(review.approval), /manual/)
  f.ctx.trigger = 'manual'
  assert.deepEqual(f.applied, [])
  assert.deepEqual(f.sync(review.approval), { applied: [310], rows: 0, link_updates: 1 })
  assert.equal(f.applied.length, 1)
})

test('a clean native plan never calls apply and older approvals expire', () => {
  const f = editor()
  const first = f.preview()
  const plan = f.ctx.channels.planLive
  f.ctx.channels.planLive = s => ({ ...plan(s), links_changed: false, revision: 'b'.repeat(64) })
  assert.throws(() => f.sync(first.approval), /changed/)
  const clean = f.preview()
  assert.deepEqual(clean.services, [])
  assert.deepEqual(f.sync(clean.approval).applied, [])
  assert.deepEqual(f.applied, [])
})

test('a confirmed provider conflict is held with the remaining complete service', () => {
  const f = editor()
  f.add(311, 'Other Cinema')
  const [backup] = f.feeds
  backup.name = backup.title = 'Other Cinema'
  backup.stream_id = '311.uk'
  const preview = f.preview()
  assert.equal(preview.holds, 1)
  f.sync(preview.approval)
  assert.deepEqual(f.applied, [{ playlist_id: 9, channel: 310, stream_id: '310.uk', candidates: [2, 3], hold: [1] }])
})

function held() {
  const f = editor()
  const [backup, primary] = f.feeds
  primary.failover_ids = [3]
  backup.can_merge = false
  backup.held_by_this_plugin = true
  return f
}

test('a verified held feed can rejoin but an explicit disable invalidates approval', () => {
  const f = held()
  const review = f.preview()
  assert.equal(review.sync.quarantine.release, 1)
  assert.equal(f.sync(review.approval).rows, 1)
  assert.deepEqual(f.applied[0].candidates, [1, 2, 3])
  f.pack.held[1] = true
  f.feeds[0].held_by_this_plugin = false
  assert.throws(() => f.sync(review.approval), /changed/)
  const manual = f.preview()
  assert.equal(manual.native.protected, 1)
  f.sync(manual.approval)
  assert.deepEqual(f.applied[1].candidates, [2, 3])
})

test('a regional feed returning between approval and sync cancels generic recovery', () => {
  const f = held()
  f.pack.source.metadata.region_fields.ch4 = 'North'
  f.slot.name = f.g.name = f.g.display_name = 'Channel 4'
  const [generic, local, other] = f.feeds
  for (const feed of f.feeds) feed.title_custom = feed.name_custom = f.slot.name
  generic.title = generic.name = 'UK: Channel 4 HD'
  local.title = local.name = 'UK: Channel 4 North'
  other.title = other.name = 'UK: Channel 4 London'
  other.can_merge = false
  other.held_by_this_plugin = true
  local.failover_ids = []
  local.health.live = false
  const plan = f.ctx.channels.planLive
  f.ctx.channels.planLive = s => local.health.live ? plan(s) : { ...plan(s), primary: 1, failovers: [2] }
  const review = f.preview()
  assert.equal(review.sync.quarantine.release, 1)
  local.health.live = true
  assert.throws(() => f.sync(review.approval), /changed/)
  assert.equal(f.preview().sync.quarantine.release, 0)
  assert.deepEqual(f.applied, [])
})

test('an incomplete or manually protected chain is never submitted', () => {
  for (const protect of [false, true]) {
    const f = editor()
    if (protect) f.feeds[0].can_merge = false
    else {
      f.feeds[0].title_custom = f.feeds[0].name_custom = 'Unrelated branding'
      f.feeds[0].title = f.feeds[0].name = 'Unknown label'
    }
    f.ctx.channels.planLive = () => assert.fail('incomplete plan')
    assert.throws(f.preview, /missing services/)
    assert.deepEqual(f.applied, [])
  }
})

test('a stale revision during apply stops the batch and reports only confirmed services', () => {
  const f = editor()
  f.add(311, 'Other Cinema')
  const extra = { ...f.feeds[0], id: 4 }
  incoming(extra, 'Other Cinema')
  f.feeds.push(extra)
  const review = f.preview()
  assert.deepEqual(review.services, [310, 311])
  const apply = f.ctx.channels.applyLive
  f.ctx.channels.applyLive = (s, rev) => {
    if (s.channel === 311) throw new Error('Live selection changed')
    return apply(s, rev)
  }
  f.ctx.failure = (summary, data) => ({ summary, data })
  const result = f.sync(review.approval)
  assert.deepEqual(result.data, { applied: [310], stopped: 311 })
  assert.match(result.summary, /preview again/)
})

test('a change during the inventory reread or a busy editor prevents all writes', () => {
  const f = held()
  const { approval } = f.preview()
  f.ctx.heartbeat = p => { if (p === 80) f.feeds[0].held_by_this_plugin = false }
  assert.throws(() => f.sync(approval), /changed during preview/)
  const get = f.ctx.playlists.get
  f.ctx.playlists.get = id => ({ ...get(id), scrubbing: true })
  assert.throws(() => f.sync(approval), /scrubber/)
  assert.deepEqual(f.applied, [])
})

test('a failed heartbeat between services reports the committed service and stops', () => {
  const f = editor()
  f.add(311, 'Other Cinema')
  const extra = { ...f.feeds[0], id: 4 }
  incoming(extra, 'Other Cinema')
  f.feeds.push(extra)
  const review = f.preview()
  f.ctx.heartbeat = p => { if (p > 85) throw new Error('Run cancelled') }
  f.ctx.failure = (summary, data) => ({ summary, data })
  const result = f.sync(review.approval)
  assert.deepEqual(result.data, { applied: [310], stopped: 311 })
  assert.deepEqual(f.applied.map(s => s.channel), [310])
  assert.match(result.summary, /1 confirmed service\./)
})

test('malformed or disagreeing native plans cannot be approved', () => {
  const f = editor()
  const plan = f.ctx.channels.planLive
  for (const invalid of [{ revision: '' }, { changed: [999] }, { failovers: null }, { failovers: [3, 3] }, { applied: true }]) {
    f.ctx.channels.planLive = s => ({ ...plan(s), ...invalid })
    assert.throws(f.preview, /Invalid native/)
  }
  f.ctx.channels.planLive = s => ({ ...plan(s), failovers: [1, 3] })
  assert.throws(f.preview, /ordering/)
})

test('a standalone hold is reported separately and never attached to a service', () => {
  const f = editor()
  const extra = { ...f.feeds[0], id: 4 }
  incoming(extra, 'Unlisted local feed')
  f.feeds.push(extra)
  const review = f.preview()
  assert.equal(review.deferred, 1)
  assert.equal(review.holds, 0)
  f.sync(review.approval)
  assert.deepEqual(f.applied[0].hold, [])
  assert.deepEqual(f.applied[0].candidates, [1, 2, 3])
})

test('a service with no healthy primary is kept while another service can sync', () => {
  const f = editor()
  f.add(311, 'Other Cinema')
  const extra = { ...f.feeds[0], id: 4 }
  incoming(extra, 'Other Cinema')
  for (const feed of f.feeds) feed.health = { live: false }
  f.feeds.push(extra)
  const review = f.preview()
  assert.deepEqual(review.native.blocked, [310])
  assert.deepEqual(review.projected[310], [2, 3, 1])
  assert.deepEqual(f.sync(review.approval).applied, [311])
})
