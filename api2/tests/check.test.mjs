import assert from 'node:assert/strict'
import { test } from 'node:test'
import { readFileSync } from 'node:fs'
import { runAction } from '../dist/sync/guidelink/plugin.js'
import { editor } from './editor.mjs'
import { incoming, payload, logo } from './fixture.mjs'

function fixture() {
  const f = editor(false)
  f.install()
  const { ctx } = f
  function check(options = {}) {
    ctx.dryRun = true
    return runAction('check_channels', { ...payload, ...options }, ctx)
  }
  return { ...f, check }
}

test('Check Channels uses the saved chain without planning, probing, loading PHP or writing', () => {
  const manifest = JSON.parse(readFileSync('dist/sync/guidelink/plugin.json'))
  const action = manifest.actions.find(a => a.id === 'check_channels')
  assert.equal(action.dry_run, true)
  assert.equal(action.label, 'Check Channels')
  const { ctx, check, storage, feeds, cache } = fixture()
  const before = structuredClone({ storage, feeds, cache })
  const forbidden = () => assert.fail('unexpected side effect')
  ctx.files.readJson = ctx.channels.planLive = ctx.channels.updateMany = ctx.channels.applyLive = forbidden
  ctx.locks.acquire = ctx.store.set = ctx.state.replace = forbidden
  ctx.http = { get: forbidden, post: forbidden }
  const result = check({ channel_number: '310' })
  assert.equal(result.availability.enabled, 1)
  assert.equal(result.availability.disabled_no_fallback, 2)
  assert.equal(result.availability.unexplained_disabled_no_fallback, 0)
  assert.equal(result.source_coverage.coverage_percent, 100)
  assert.equal(result.failover.multiple_backups, 1)
  assert.equal(result.failover.hidden_attachments, 2)
  assert.equal(result.failover.missing_measurements, 3)
  assert.deepEqual(result.channel.chains.items[0].backups.items, [3, 1])
  assert.deepEqual(result, check({ channel_number: 310 }))
  assert.deepEqual({ storage, feeds, cache }, before)
  assert.doesNotMatch(JSON.stringify(result), /Example Cinema|original.uk|fingerprint|approval/)
  ctx.dryRun = false
  assert.throws(() => runAction('check_channels', payload, ctx), /manual/)
  ctx.trigger = 'scheduled'
  assert.throws(check, /manual/)
})

test('shared, duplicate and self links do not inflate distinct failures or measurement counts', () => {
  const { feeds, check } = fixture()
  const [shared, primary, second] = feeds
  shared.health.live = false
  primary.health.live = null
  primary.failover_ids = [1, 1, 2]
  second.enabled = true
  second.health.live = false
  second.failover_ids = [1]
  const report = check({ channel_number: 310 })
  const f = report.failover
  assert.equal(f.one_backup, 2)
  assert.equal(f.attachments, 2)
  assert.equal(f.distinct_backups, 1)
  assert.equal(f.failed_backups, 1)
  assert.equal(f.all_backups_failed, 2)
  assert.equal(f.unchecked_primaries, 1)
  assert.equal(f.failed_primaries, 1)
  assert.equal(f.distinct_streams, 3)
  assert.equal(f.missing_measurements, 3)
  const [one, two] = report.channel.chains.items
  assert.equal(one.recommendation, 'all_backups_failed')
  assert.equal(two.recommendation, 'primary_failed')
  assert.deepEqual(two.failed_backups.items, [1])
})

test('health, measurement age and visibility are independent, including the cutoff second', t => {
  t.mock.method(Date, 'now', () => Date.parse('2026-03-31T13:00:00.950Z'))
  const { feeds, check } = fixture()
  feeds[0].health.live = null
  feeds[0].health.probed_at = '2026-03-01T13:00:00Z'
  feeds[1].health.probed_at = '2026-03-01T12:59:59Z'
  feeds[2].health.live = false
  feeds[2].health.probed_at = '2026-02-01T13:00:00Z'
  const { failover, channel } = check({ channel_number: 310 })
  assert.equal(failover.stale_measurements, 2)
  assert.equal(failover.stale_primaries, 1)
  assert.equal(failover.stale_backups, 1)
  assert.equal(failover.missing_measurements, 0)
  assert.equal(failover.unchecked_backups, 1)
  assert.equal(failover.failed_backups, 1)
  assert.equal(failover.all_backups_failed, 0)
  assert.equal(channel.chains.items[0].recommendation, 'backup_failed')
  assert.equal(check({ max_age_days: '0' }).failover.stale_measurements, 0)
  feeds[1].health.probed_at = 'bad'
  assert.throws(check, /measurement time/)
})

test('disabled primaries, external live backups, missing links and owned holds use separate accounting', () => {
  const { ctx, feeds, check } = fixture()
  for (const feed of feeds) feed.enabled = false
  Object.assign(feeds[0], { can_merge: false, held_by_this_plugin: true })
  Object.assign(feeds[2], { can_merge: false, held_by_this_plugin: false })
  feeds[1].failover_ids = [8, 9, 10, 8]
  ctx.channels.get = (id, options) => {
    assert.deepEqual(options.with, ['health'])
    if (id === 10) return null
    return { ...feeds[0], id, playlist_id: 77, is_vod: id === 9, enabled: true }
  }
  const result = check()
  assert.equal(result.availability.primary_disabled_with_enabled_fallback, 1)
  assert.equal(result.source_coverage.disabled_only_with_enabled_fallback, 1)
  assert.equal(result.failover.attachments, 0)
  assert.deepEqual(result.unexplained.items, [3])
  feeds[1].failover_ids = []
  assert.equal(check().source_coverage.disabled_only_no_fallback, 1)
  feeds[1].enabled = true
  feeds[1].failover_ids = [8, 9, 10]
  assert.equal(check().failover.attachments, 1)
  assert.equal(check().failover.hidden_attachments, 0)
})

test('only applied syncs establish coverage, a promoted backup can lose its last fallback', () => {
  const f = fixture()
  assert.deepEqual(f.check().failover.baseline_revisions, [])
  const review = f.preview()
  assert.deepEqual(f.check().failover.baseline_revisions, [])
  f.sync(review.approval)
  const [one, primary, promoted] = f.feeds
  primary.enabled = false
  primary.failover_ids = []
  promoted.enabled = true
  promoted.sort = '310.0000'
  promoted.health.live = false
  const before = structuredClone(f.storage)
  const loss = f.check({ channel_number: 310 })
  assert.equal(loss.failover.lost_last_backup, 1)
  assert.equal(loss.channel.chains.items[0].recommendation, 'lost_last_backup')
  assert.equal(loss.channel.chains.items[0].last_coverage.backup_count, 2)
  assert.equal(loss.channel.chains.items[0].primary_health, 'failed')
  assert.deepEqual(f.check({ channel_number: 310 }), loss)
  assert.deepEqual(f.storage, before)
  f.g.icon = logo(99)
  assert.equal(f.check().failover.uncompared_without_backup, 1)
  f.g.icon = logo(31)
  promoted.stream_id_custom = 'other.uk'
  assert.equal(f.check().failover.lost_last_backup, 0)
  promoted.stream_id_custom = '310.uk'
  promoted.health.live = true
  for (const feed of [one, primary]) feed.can_merge = false
  f.sync(f.preview().approval)
  assert.equal(f.check().failover.lost_last_backup, 1)
  f.sync(f.preview().approval)
  assert.equal(f.check().failover.lost_last_backup, 0)
  assert.equal(f.check().failover.uncompared_without_backup, 0)
})

test('number conflicts and generic regional feeds remain review candidates, never active backups', () => {
  const f = editor(false)
  f.add(103, 'ITV1')
  f.add(666, 'Example Sports 2')
  f.add(700, 'Unknown station')
  f.install()
  const { feeds, ctx } = f
  function add(label, slot, enabled) {
    const feed = { ...feeds[0], id: feeds.length + 1 }
    incoming(feed, label)
    Object.assign(feed, { enabled, channel: slot, can_merge: enabled, held_by_this_plugin: !enabled })
    feeds.push(feed)
  }
  add('ITV1 Local', 103, true)
  add('ITV1 4K', null, false)
  add('Example Sports 2', 666, true)
  add('Example Sports 23 HD', null, false)
  add('Example Sports HD', null, false)
  ctx.dryRun = true
  const report = runAction('check_channels', { ...payload, channel_number: 666 }, ctx)
  assert.equal(report.failover.without_backup_with_candidates, 2)
  assert.equal(report.failover.attachments, 2)
  assert.deepEqual(report.failover.backup_candidate_counts,
    { region_unverified: 1, numbered_service_conflict: 1, missing_service_number: 1 })
  assert.equal(report.channel.review.total, 2)
  assert.deepEqual(report.source_gaps.items, [{ number: 700, status: 'no_iptv_match' }])
})

test('invalid options, changing inputs or missing ownership abort a check without writing', () => {
  const { check, ctx, feeds, storage } = fixture()
  for (const max_age_days of [-1, 1.5, 366, true, 'x']) assert.throws(() => check({ max_age_days }), /age/)
  assert.throws(() => check({ channel_number: 0 }), /Sky number/)
  ctx.heartbeat = progress => { if (progress === 80) feeds[0].health.live = false }
  assert.throws(check, /Inputs changed/)
  delete feeds[0].held_by_this_plugin
  assert.throws(check, /hold ownership/)
  ctx.playlists.get = id => ({ id, syncing: true, scrubbing: false, auto_merge: {} })
  assert.throws(check, /import or scrubber/)
  assert.equal(storage.revision, 1)
})

test('checks bound the size of the saved findings while keeping accurate totals', () => {
  const { feeds, check } = fixture()
  for (let id = 4; id < 204; id++) {
    const feed = { ...feeds[0], id, health: { live: false, probed_at: null, video: null } }
    feeds.push(feed)
    feeds[1].failover_ids.push(id)
  }
  const { failover, channel } = check({ channel_number: 310 })
  const chain = channel.chains.items[0]
  assert.equal(failover.failed_backups, 200)
  assert.equal(chain.backups.total, 202)
  assert.equal(chain.failed_backups.total, 200)
  assert.equal(chain.failed_backups.items.length, 120)
  assert.equal(channel.matches.items.length, 120)
})

test('another guide on the same playlist breaks continuity only after successful apply', () => {
  const f = fixture()
  f.sync(f.preview().approval)
  const other = { ...payload, epg_id: 22 }
  f.ctx.files.readJson = () => ({ ...f.pack, ...other })
  f.ctx.dryRun = false
  runAction('import_baseline', other, f.ctx)
  const review = () => {
    f.ctx.dryRun = true
    return runAction('preview', other, f.ctx)
  }
  // An unverified switch could change the playlist while leaving the
  // original guide's baseline attached to it.
  const before = structuredClone(f.storage)
  f.g.icon = null
  assert.throws(review, /identities/)
  assert.deepEqual(f.storage, before)
  f.g.icon = logo(31)
  const { approval } = review()
  assert.equal(f.check().failover.baseline_revisions.length, 1)
  f.ctx.dryRun = false
  runAction('sync', { ...other, approval }, f.ctx)
  assert.deepEqual(f.check().failover.baseline_revisions, [])
})

test('changes to source cache or state and partial host data cannot silently pass', () => {
  for (const change of ['cache', 'revision', 'probe']) {
    const f = fixture()
    if (change === 'probe') delete f.feeds[0].health.probed_at
    f.ctx.heartbeat = progress => {
      if (progress !== 80) return
      if (change === 'cache') f.cache.clear()
      if (change === 'revision') f.storage.revision++
    }
    assert.throws(f.check, /source cache|state changed|measurement time/)
    assert.equal(f.applied.length, 0)
  }
})

test('damaged or out-of-order observations cannot be used to claim a loss', () => {
  const f = fixture()
  f.sync(f.preview().approval)
  const target = Object.values(f.storage.value.targets)[0]
  const [last] = target.coverage
  target.coverage.push(last)
  assert.throws(f.check, /failover history/)
  target.coverage.pop()
  last.chains[2].backups = [1, 1]
  assert.throws(f.check, /failover history/)
})

test('retained failures are independent of current health, visibility and holds', () => {
  const { ctx, feeds, check } = fixture()
  ctx.failed = new Set([1, 2])
  ctx.success = (summary, data) => ({ ...data, summary })
  const current = check({ channel_number: 310 })
  assert.match(current.summary, /1 disabled with a recorded scrubber failure/)
  assert.equal(current.scrubber_history, 'included')
  assert.equal(current.availability.scrubber_disabled_no_fallback, 1)
  assert.equal(current.source_coverage.enabled_coverage, 1)
  assert.equal(current.channel.scrubber_matches, 2)
  assert.equal(current.channel.matches.items.find(f => f.id === 2).scrubber_flagged, true)
  assert.equal(current.failover.failed_primaries + current.failover.failed_backups, 0)
  for (const feed of feeds) feed.enabled = false
  Object.assign(feeds[0], { can_merge: false, held_by_this_plugin: true })
  const disabled = check()
  assert.equal(disabled.availability.scrubber_disabled_no_fallback, 2)
  assert.equal(disabled.source_coverage.scrubber_disabled_no_fallback, 1)
  assert.deepEqual(disabled.unexplained.items, [3])
  feeds[1].failover_ids = [9]
  ctx.channels.get = id => ({ ...feeds[0], id, playlist_id: 77, enabled: true })
  const fallback = check()
  assert.equal(fallback.availability.scrubber_disabled_no_fallback, 1)
  assert.equal(fallback.availability.primary_disabled_with_enabled_fallback, 1)
  assert.equal(fallback.source_coverage.disabled_only_with_enabled_fallback, 1)
  assert.equal(fallback.source_coverage.scrubber_disabled_no_fallback, 0)
})

test('opting out skips history, and unsupported editors negotiate once without claiming zero failures', () => {
  const { ctx, check, preview } = fixture()
  const list = ctx.channels.list
  let attempts = 0
  ctx.channels.list = filter => {
    if (filter.with.includes('scrubber_history')) {
      attempts++
      throw new Error(`Channels can't be read with "scrubber_history".`)
    }
    return list(filter)
  }
  preview()
  assert.throws(() => check({ include_scrubber_logs: 'maybe' }), /history option/)
  const off = check({ include_scrubber_logs: 'no' })
  assert.equal(attempts, 0)
  assert.equal(off.scrubber_history, 'disabled')
  assert.equal(off.availability.scrubber_disabled_no_fallback, 0)
  const legacy = check({ channel_number: 310 })
  assert.equal(attempts, 1)
  assert.equal(legacy.scrubber_history, 'unavailable')
  assert.equal('scrubber_disabled_no_fallback' in legacy.availability, false)
  assert.equal('scrubber_disabled_no_fallback' in legacy.source_coverage, false)
  assert.equal('scrubber_matches' in legacy.channel, false)
  assert.deepEqual(legacy.failover, off.failover)
})

test('partial history, changed flags and failed reads abort without a downgrade', () => {
  for (const failure of ['missing', 'changed', 'later page', 'recheck', 'database']) {
    const { ctx, check, storage } = fixture()
    const list = ctx.channels.list
    let recheck = false
    ctx.heartbeat = progress => {
      if (progress !== 80) return
      recheck = true
      if (failure === 'changed') ctx.failed = new Set([2])
    }
    ctx.channels.list = filter => {
      if (failure === 'database') throw new Error('Query failed')
      if ((failure === 'later page' && filter.after_id) || (failure === 'recheck' && recheck))
        throw new Error(`Channels can't be read with "scrubber_history".`)
      const page = list(filter)
      if (failure === 'missing' && filter.after_id === 1) delete page[0].failed_in_retained_logs
      return page
    }
    assert.throws(check, /Incomplete scrubber history|Inputs changed|can't be read|Query failed/)
    assert.equal(storage.revision, 1)
  }
})

test('an unrelated missing Sky ID preserves a verified baseline and a later backup loss', () => {
  const f = editor(false)
  f.add(311, 'Another service')
  f.install()
  const plan = f.ctx.channels.planLive
  f.ctx.channels.planLive = selection => ({ ...plan(selection), links_changed: false })
  f.sync(f.preview().approval)
  const before = structuredClone(f.storage)
  const check = () => {
    f.ctx.dryRun = true
    return runAction('check_channels', { ...payload, channel_number: 310 }, f.ctx)
  }
  const baseline = check().failover.baseline_revisions
  assert.deepEqual(baseline, [before.revision])

  f.guide[1].icon = null
  const preview = f.preview()
  const result = f.sync(preview.approval)
  assert.deepEqual(f.storage, before)
  assert.equal(preview.history_deferred, true)
  assert.equal(result.history_deferred, true)
  assert.deepEqual(check().failover.baseline_revisions, baseline)
  assert.equal(f.applied.length, 0)

  const backups = f.feeds[1].failover_ids
  f.feeds[1].failover_ids = []
  f.guide[1].icon = logo(311)
  const restored = check()
  assert.equal(restored.failover.lost_last_backup, 1)
  assert.equal(restored.channel.chains.items[0].last_coverage.backup_count, 2)
  assert.deepEqual(f.storage, before)
  f.feeds[1].failover_ids = backups
  const complete = f.preview()
  assert.equal(complete.history_deferred, undefined)
  f.sync(complete.approval)
  assert.equal(check().failover.lost_last_backup, 0)
  assert.deepEqual(f.storage, before)
})
