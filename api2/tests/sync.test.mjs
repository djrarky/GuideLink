import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { decide } from '../dist/guidelink-preview/plugin.js'
import { runAction as native } from '../dist/native/guidelink-preview/plugin.js'
import { syncFixture, incoming, payload } from './fixture.mjs'

const rows = ({ pack, guide, feeds, groups }) => decide(pack, guide, feeds, groups).rows

test('sync checks every group and distinguishes exclusions from preserved feeds', () => {
  const f = syncFixture()
  const { profile } = f.pack
  profile.include_group_prefixes = ['Other']
  profile.preserve_groups = ['General']
  profile.preserve_channel_title_regex = ['^Keep ']
  f.feeds[0].group_id = 1
  incoming(f.feeds[2], 'Keep this channel')
  assert.deepEqual(rows(f).map(r => [r.decision, r.reason, r.action]), [
    ['excluded', 'group_preserved', ''], ['fingerprint', '', ''], ['excluded', 'title_preserved', ''],
  ])
  profile.include_managed_groups = false
  const { sync } = f.run()
  assert.equal(sync.totals.excluded, 3)
  assert.equal(sync.quarantine.quarantine, 1)
  assert.equal(sync.quarantine.to_disable, 1)
  assert.equal(sync.quarantine.failover_links_to_remove, 2)
})

test('a reused backup leaves the chain, then returns only on verified provider evidence', () => {
  const f = syncFixture()
  f.add(311, 'Other Cinema')
  const [backup, primary] = f.feeds
  backup.name = backup.title = 'Other Cinema'
  backup.stream_id = '311.uk'
  assert.equal(rows(f)[0].reason, 'provider_conflict')
  assert.equal(rows(f)[0].action, 'quarantine')
  assert.deepEqual(f.run().projected[310], [2, 3])
  f.pack.held[1] = true
  backup.can_merge = false
  // A native rebuild recreated a link. Enforce the existing hold again.
  assert.equal(f.run().sync.quarantine.failover_links_to_remove, 1)
  primary.failover_ids = [3]
  assert.equal(f.run().sync.quarantine.planned, 0)
  backup.stream_id = 'original.uk'
  backup.name = backup.title = 'Unverified label'
  assert.equal(rows(f)[0].reason, 'awaiting_provider')
  assert.equal(rows(f)[0].action, '')
  backup.name = backup.title = f.slot.name
  assert.equal(rows(f)[0].action, 'release')
  assert.deepEqual(f.run().projected[310], [2, 3, 1])
  assert.equal(backup.can_merge, false)
  f.pack.held[1] = false
  assert.equal(rows(f)[0].desiredMerge, false)
  assert.equal(f.run().review.merge_disabled, 1)
  assert.deepEqual(f.run().projected[310], [2, 3])
})

test('a held generic feed needs positive health and no available local feed', () => {
  const f = syncFixture()
  f.pack.source.metadata.region_fields.ch4 = 'North'
  f.slot.name = f.g.name = f.g.display_name = 'Channel 4'
  const [generic, local, other] = f.feeds
  for (const feed of f.feeds) feed.title_custom = feed.name_custom = f.slot.name
  local.failover_ids = []
  generic.title = generic.name = 'UK: Channel 4 HD'
  local.title = local.name = 'UK: Channel 4 North'
  other.title = other.name = 'UK: Channel 4 London'
  generic.can_merge = other.can_merge = false
  f.pack.held = { 1: true, 3: true }
  assert.equal(rows(f)[0].reason, 'region_unverified')
  assert.deepEqual(f.run().projected[310], [2])
  local.health.live = false
  generic.health.live = null
  assert.equal(rows(f)[0].action, '')
  generic.health.live = true
  assert.deepEqual(rows(f).map(r => r.action), ['release', '', ''])
  assert.deepEqual(f.run().projected[310], [1, 2])
  local.health.live = true
  assert.equal(f.run().sync.quarantine.release, 0)
})

test('a pending linked identity defers the service without rebuilding part of it', () => {
  const f = syncFixture()
  f.feeds[0].title_custom = f.feeds[0].name_custom = 'Unrelated branding'
  f.feeds[0].title = f.feeds[0].name = 'Unknown label'
  assert.equal(rows(f)[0].reason, 'fingerprint_unverified')
  const result = f.run()
  assert.deepEqual(result.sync.recovery, { candidates: 0, deferred: 2 })
  assert.equal(result.sync.quarantine.planned, 0)
  assert.deepEqual(result.changes, [])
})

test('seasonal continuity requires an unchanged, managed provider and the same Sky service', () => {
  const f = syncFixture()
  for (const binding of Object.values(f.pack.history[310].confirmed))
    binding.managed = { title_custom: f.slot.name, name_custom: f.slot.name }
  f.slot.name = f.g.name = f.g.display_name = 'Seasonal Movies'
  assert.equal(rows(f)[0].on, 'sky_sid:31')
  assert.equal(f.run().names[310], 'Seasonal Movies')
  assert.deepEqual(f.run().changes, [])
  f.feeds[0].fingerprint = 'a'.repeat(64)
  f.feeds[1].title_custom = 'Manual choice'
  f.pack.held[3] = true
  assert.ok(rows(f).every(r => !r.recover))
  f.feeds[0].fingerprint = '1'.repeat(64)
  f.g.icon = null
  assert.equal(rows(f)[0].recover, false)
})

test('new aliases respect shift markers, stale bundled targets and conflicting ownership', () => {
  const f = syncFixture()
  f.add(705, 'Star Plus')
  f.pack.profile.bundled = true
  f.pack.profile.aliases = [{ target_stream_id: '310.uk', aliases: ['Movie House', 'Shifted +1'] }]
  incoming(f.feeds[0], 'UK: Movie House HD (BK)')
  incoming(f.feeds[1], 'Utsav Plus')
  incoming(f.feeds[2], 'Shifted +1')
  assert.deepEqual(rows(f).map(r => r.recover), [true, true, false])
  f.guide[1].name = f.guide[1].display_name = 'Changed service'
  const withheld = rows(f)[1]
  assert.equal(withheld.reason, 'alias_unverified')
  assert.equal(withheld.action, '')
  f.pack.profile.aliases[0].aliases.push('Star Plus')
  assert.throws(f.run, /conflicting custom alias/)
})

test('HD and UHD companions have independent matches, including unnumbered inputs', () => {
  const f = syncFixture()
  f.add(881, f.slot.name + ' UHD', { uhd: true })
  incoming(f.feeds[0], 'Example Cinema 4K')
  incoming(f.feeds[1], 'Example Cinema HD')
  incoming(f.feeds[2], 'Example Cinema (BK)')
  assert.deepEqual(f.run().projected, { 310: [2, 3], 881: [1] })
})

test('snapshot rejects ambiguous held state, wrong groups, and mid-run group edits', () => {
  const f = syncFixture()
  f.pack.held = []
  assert.throws(f.run, /baseline/)
  f.pack.held = {}
  f.groups[0].playlist_id++
  assert.throws(f.run, /live group/)
  f.groups[0].playlist_id--
  f.ctx.heartbeat = p => { if (p === 80) f.groups[0].name = 'Changed' }
  assert.throws(f.run, /changed during preview/)
})

test('missing settings cannot be interpreted as an instruction to release held streams', () => {
  const f = syncFixture()
  f.pack.held = { 1: true }
  delete f.pack.profile.disable_other_groups
  assert.throws(f.run, /baseline/)
  f.pack.profile.disable_other_groups = false
  assert.equal(rows(f)[0].action, 'release')
  delete f.pack.profile.thresholds.min_auto_score
  assert.throws(f.run, /baseline/)
})

test('the digest distinguishes two equally sized plans with different held feeds', () => {
  const f = syncFixture()
  f.pack.held = { 1: true }
  const first = f.run().sync
  f.pack.held = { 3: true }
  const second = f.run().sync
  assert.deepEqual(first.totals, second.totals)
  assert.deepEqual(first.quarantine, second.quarantine)
  assert.notEqual(first.digest, second.digest)
})

test('only the native build requests plan access, never writes or assumes legacy ownership', () => {
  const f = syncFixture()
  const manifest = JSON.parse(readFileSync('dist/native/guidelink-preview/plugin.json', 'utf8'))
  assert.deepEqual(manifest.permissions, ['db_read', 'filesystem_read', 'queue_jobs', 'live_policy'])
  const preview = () => native('preview', payload, f.ctx)
  assert.throws(preview, /live selection API/)
  let calls = 0
  f.ctx.channels.planLive = selection => {
    calls++
    assert.deepEqual(selection, { playlist_id: 9, channel: 310, stream_id: '310.uk', candidates: [1, 2, 3], hold: [] })
    return { primary: 2, failovers: [1, 3], applied: false, links_changed: true }
  }
  const before = structuredClone(f.feeds)
  assert.equal(f.run().native, undefined)
  assert.equal(calls, 0)
  f.ctx.expectedExtras = ['health', 'failovers', 'holds']
  assert.throws(preview, /ownership/)
  for (const feed of f.feeds) feed.held_by_this_plugin = false
  assert.deepEqual(preview().native, { protected: 0, planned: 1, link_updates: 1, differences: [310], blocked: [] })
  assert.deepEqual(f.feeds.map(({ held_by_this_plugin, ...feed }) => feed), before)
  f.feeds[0].can_merge = false
  f.pack.held[1] = true
  const manual = preview()
  assert.equal(manual.sync.quarantine.planned, 0)
  assert.equal(manual.held, 0)
  assert.deepEqual(manual.changes, [])
  assert.deepEqual(manual.native, { protected: 1, planned: 0, link_updates: 0, differences: [], blocked: [310] })
  assert.equal(calls, 1)
})

test('native recovery follows current ownership and rejects changed or conflicting holds', () => {
  const f = syncFixture()
  f.ctx.expectedExtras = ['health', 'failovers', 'holds']
  const preview = () => native('preview', payload, f.ctx)
  for (const feed of f.feeds) feed.held_by_this_plugin = false
  const [backup, primary] = f.feeds
  primary.failover_ids = [3]
  backup.can_merge = false
  backup.held_by_this_plugin = true
  f.ctx.channels.planLive = ({ candidates }) => ({
    primary: 2, failovers: candidates.includes(1) ? [3, 1] : [3], applied: false, links_changed: false,
  })
  const owned = preview()
  assert.equal(owned.sync.quarantine.release, 1)
  assert.equal(owned.held, 1)
  assert.deepEqual(owned.projected[310], [2, 3, 1])
  assert.equal(owned.native.planned, 1)
  backup.can_merge = true
  assert.throws(preview, /ownership/)
  backup.can_merge = false
  f.ctx.heartbeat = progress => { if (progress === 80) backup.held_by_this_plugin = false }
  assert.throws(preview, /changed during preview/)
  f.pack.held[1] = true
  const manual = preview()
  assert.equal(manual.native.protected, 1)
  assert.equal(manual.sync.quarantine.planned, 0)
  assert.deepEqual(manual.projected[310], [2, 3])
})

test('a manually disabled primary keeps its saved service and is never submitted', () => {
  const f = syncFixture()
  f.ctx.expectedExtras = ['health', 'failovers', 'holds']
  f.ctx.channels.planLive = () => assert.fail('Protected service was submitted')
  for (const feed of f.feeds) feed.held_by_this_plugin = false
  f.feeds[1].can_merge = false
  const result = native('preview', payload, f.ctx)
  assert.deepEqual(result.native.blocked, [310])
  assert.deepEqual(result.projected[310], [2, 3, 1])
  assert.deepEqual(result.changes, [])
})
