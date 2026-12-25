import assert from 'node:assert/strict'
import test from 'node:test'
import { compareMerge } from '../verification/check.mjs'

function snapshot() {
  const channels = [1, 2, 3, 4, 5, 6].map(id => ({
    id, user_id: 7, channel: 301, enabled: id === 1, can_merge: id <= 4, sort: id,
  }))
  const link = (id, from, to, sort) => ({
    id, user_id: 7, channel_id: from, channel_failover_id: to, sort, cross_service: false,
    auto_merge_playlist_id: from === 1 ? 9 : null, origin_unknown: from !== 1, regex_matched: false,
  })
  return {
    playlist: 9, channels, links: [link(10, 1, 2, 1), link(11, 1, 3, 2), link(12, 4, 3, 1)],
    holds: [{ channel_id: 5, user_id: 7, extension_plugin_id: 8 }],
  }
}

test('native verification distinguishes playable and inactive links regardless of input order', () => {
  const copy = snapshot()
  copy.links.reverse()
  copy.channels.reverse()
  const report = compareMerge(snapshot(), copy)
  assert.equal(report.stable, true)
  assert.deepEqual(report.counts, { streams: 6, primaries: 1, active: 2, inactive: 1, holds: 1 })
})

test('the same number of links can conceal order, membership and primary changes', () => {
  const copy = snapshot()
  copy.links[0].sort = 3
  assert.deepEqual(compareMerge(snapshot(), copy).chains, { primary: [], membership: [], order: ['301'] })
  copy.links[0].channel_failover_id = 4
  assert.deepEqual(compareMerge(snapshot(), copy).chains.membership, ['301'])
  copy.channels[0].enabled = false
  copy.channels[3].enabled = true
  assert.deepEqual(compareMerge(snapshot(), copy).chains.primary, ['301'])
})

test('recreated IDs and changes to inactive link owners fail even with identical playback', () => {
  const copy = snapshot()
  copy.links[0].id = 15
  copy.links[2].auto_merge_playlist_id = 9
  copy.links[2].origin_unknown = false
  const report = compareMerge(snapshot(), copy)
  assert.equal(report.stable, false)
  assert.equal(report.replaced, 1)
  assert.equal(report.owners, 1)
  assert.equal(report.links, 2)
  assert.deepEqual(report.chains, { primary: [], membership: [], order: [] })
})

test('manual merge choices and exact hold owners survive independently of totals', () => {
  const copy = snapshot()
  copy.holds[0].extension_plugin_id++
  assert.equal(compareMerge(snapshot(), copy).holds, 1)
  copy.holds[0].channel_id = 6
  assert.equal(compareMerge(snapshot(), copy).holds, 2)
  copy.channels[4].can_merge = true
  assert.equal(compareMerge(snapshot(), copy).channels, 1)
  copy.channels[5].can_merge = true
  assert.throws(() => compareMerge(snapshot(), copy), /eligibility/)
})

test('an incomplete inventory, duplicate link, cross-service or held backup is rejected', () => {
  const copy = snapshot()
  copy.links[0].channel_failover_id = 5
  assert.throws(() => compareMerge(copy, copy), /quarantined/)
  copy.links[0].channel_failover_id = 3
  assert.throws(() => compareMerge(copy, copy), /Duplicate/)
  copy.links[0].channel_failover_id = 2
  copy.links[0].cross_service = true
  assert.throws(() => compareMerge(copy, copy), /cross-service/)
  delete copy.holds
  assert.throws(() => compareMerge(copy, copy), /Missing/)
})

test('sort ties follow link ID, nulls sort last and incomplete ownership is rejected', () => {
  const a = snapshot(), b = snapshot()
  a.links[0].sort = a.links[1].sort
  b.links[0].sort = null
  assert.deepEqual(compareMerge(a, b).chains.order, ['301'])
  delete b.links[1].auto_merge_playlist_id
  assert.throws(() => compareMerge(a, b), /Missing link/)
})
