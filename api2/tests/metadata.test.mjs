import assert from 'node:assert/strict'
import { test } from 'node:test'
import { editor } from './editor.mjs'

function fresh() {
  const f = editor()
  const feed = f.feeds[0]
  delete f.pack.history[310].confirmed[feed.id]
  Object.assign(feed, { title_custom: null, name_custom: null, epg_channel_id: null, group_id: null })
  return f
}

function binding(f) {
  return Object.values(f.storage.value.targets)[0].history[310].confirmed[1]
}

test('the preview checks both labels, group, exact XMLTV row and native decimal order on every member', () => {
  const f = editor()
  const { metadata } = f.preview()
  assert.equal(metadata.checked, 3)
  for (const field of Object.values(metadata.fields))
    assert.deepEqual(field, { correct: 3, change: 0, preserved: 0, unavailable: 0 })
  assert.deepEqual(metadata.group_order, { total: 1, correct: 1, review: [] })
  assert.deepEqual(metadata.slots, [])
  assert.deepEqual(f.batches, [])
})

test('a metadata-only change validates in preview, applies once and records only fields actually written', () => {
  const f = fresh()
  const native = f.ctx.channels.planLive
  f.ctx.channels.planLive = s => ({ ...native(s), links_changed: false })
  const before = structuredClone(f.feeds)
  const { approval, metadata, services } = f.preview()
  assert.deepEqual(services, [])
  assert.deepEqual(metadata.slots, [310])
  const patch = { title_custom: f.slot.name, name_custom: f.slot.name, group_id: 2, epg_channel_id: 77 }
  assert.deepEqual(f.batches, [{ dryRun: true, changes: [{ id: 1, ...patch }] }])
  assert.deepEqual(f.feeds, before)
  assert.equal(f.sync(approval).metadata_updates, 1)
  assert.deepEqual(f.applied, [])
  assert.deepEqual(binding(f).managed, patch)
  assert.equal(f.preview().metadata.updates, 0)
  assert.equal(f.batches.length, 2)
  assert.equal(f.batches[1].dryRun, false)
  assert.deepEqual(f.batches[1].changes, f.batches[0].changes)
})

test('manual values and clears stay untouched on subsequent runs even after managed evidence is dropped', () => {
  const f = fresh()
  f.sync(f.preview().approval)
  Object.assign(f.feeds[0], { title_custom: 'Example Cinema HD', name_custom: null,
    group_id: 1, epg_channel_id: 321 })
  const manual = structuredClone(f.feeds)
  for (let i = 0; i < 2; i++) {
    const { approval, metadata } = f.preview()
    for (const key of ['name_custom', 'title_custom', 'group_id', 'epg_channel_id'])
      assert.equal(metadata.fields[key].preserved, 1)
    f.sync(approval)
    assert.deepEqual(binding(f).managed, {})
    assert.deepEqual(f.feeds, manual)
  }
  assert.equal(f.batches.length, 2)
})

test('only proven managed fields on the same feed and service can follow a category or guide row change', () => {
  for (const mode of ['same', 'provider', 'service', 'unowned']) {
    const f = editor()
    if (mode !== 'unowned') f.pack.history[310].confirmed[1].managed = { group_id: 2, epg_channel_id: 77 }
    if (mode === 'provider') f.feeds[0].fingerprint = 'a'.repeat(64)
    if (mode === 'service') f.pack.history[310].sid = '999'
    f.g.id = 333
    f.slot.category = 'General'
    const { approval, metadata } = f.preview()
    assert.equal(metadata.updates, mode === 'same' ? 1 : 0)
    f.sync(approval)
    if (mode === 'same') {
      assert.deepEqual(f.batches[1].changes, [{ id: 1, group_id: 1, epg_channel_id: 333 }])
      assert.deepEqual(binding(f).managed, { group_id: 1, epg_channel_id: 333 })
    } else assert.deepEqual(f.batches, [])
  }
})

test('missing, duplicate, protected and unavailable destinations cannot cause a group move', () => {
  for (const mode of ['missing', 'ambiguous', 'inactive_or_merged', 'preserved']) {
    const f = fresh()
    const group = f.groups[1]
    if (mode === 'missing') group.name = 'Original'
    if (mode === 'ambiguous') f.groups.push({ ...group, id: 4, name: '  MOVIES ' })
    if (mode === 'inactive_or_merged') group.enabled = false
    if (mode === 'preserved') group.custom = false
    const { metadata } = f.preview()
    assert.equal(metadata.group_order.review[0].reason, mode)
    assert.equal(metadata.fields.group_id.unavailable, 3)
    assert.equal(Object.hasOwn(f.batches[0].changes[0], 'group_id'), false)
  }
})

test('an ambiguous guide ID is never guessed, and a manual group position is only reported', () => {
  const f = fresh()
  f.guide.push({ ...f.g, id: 78, additional_display_names: [], icon: null })
  f.groups[1].sort_order = 99
  const { approval, metadata } = f.preview()
  assert.equal(metadata.group_order.review[0].reason, 'order')
  assert.equal(metadata.fields.epg_channel_id.unavailable, 3)
  f.sync(approval)
  assert.equal(f.feeds[0].epg_channel_id, null)
  assert.equal(f.groups[1].sort_order, 99)
})

test('a manual backup position protects the service without blocking independent channels', () => {
  const f = editor()
  f.add(311, 'Cinema Plus')
  f.feeds.push({ ...f.feeds[0], id: 4, name: 'Cinema Plus', title: 'Cinema Plus',
    title_custom: 'Cinema Plus', name_custom: 'Cinema Plus', enabled: true, channel: 311,
    sort: '311.0000', stream_id_custom: '311.uk', epg_channel_id: 78 })
  f.feeds[0].sort = '9.1250'
  const { approval, projected, metadata, native, review } = f.preview()
  assert.deepEqual(native.blocked, [310])
  assert.equal(review.custom_order, 1)
  assert.equal(metadata.checked, 1)
  assert.deepEqual(projected[310], [2, 3, 1])
  assert.deepEqual(f.sync(approval).applied, [311])
  assert.equal(f.feeds[0].sort, '9.1250')
})

test('a quality promotion may exchange standard primary and backup positions without a bulk sort write', () => {
  const f = editor()
  f.feeds[0].health.video.width = 1920
  const plan = f.ctx.channels.planLive
  f.ctx.channels.planLive = s => ({ ...plan(s), primary: 1, failovers: [2, 3], changed: [1, 2] })
  const { projected, metadata } = f.preview()
  assert.deepEqual(projected[310], [1, 2, 3])
  assert.equal(metadata.fields.sort.change, 2)
  assert.deepEqual(metadata.slots, [310])
  assert.deepEqual(f.batches, [])
})

test('changes to guide, group or editor values invalidate approval before a single service applies', () => {
  for (const edit of [f => f.g.id++, f => f.groups[1].sort_order++, f => { f.feeds[0].name_custom = 'Example Cinema HD' }]) {
    const f = fresh()
    const { approval } = f.preview()
    edit(f)
    assert.throws(() => f.sync(approval), /changed/)
    assert.deepEqual(f.applied, [])
    assert.equal(f.batches.length, 1)
    assert.equal(f.storage.revision, 1)
  }
})

test('a concurrent edit, changed guide or active scrubber stops a pending batch after live selection', () => {
  for (const mode of ['edit', 'guide', 'scrubbing']) {
    const f = fresh()
    const { approval } = f.preview()
    const get = f.ctx.playlists.get
    f.ctx.heartbeat = p => {
      if (p !== 99) return
      if (mode === 'edit') f.feeds[0].name_custom = 'Manual label'
      if (mode === 'guide') f.g.id++
      if (mode === 'scrubbing') f.ctx.playlists.get = id => ({ ...get(id), scrubbing: true })
    }
    assert.throws(() => f.sync(approval), /metadata was not confirmed/)
    assert.equal(f.batches.length, 1)
    assert.equal(f.storage.revision, 1)
    if (mode === 'edit') assert.equal(f.feeds[0].name_custom, 'Manual label')
  }
})

test('the host must confirm the dry run, write count and read-back before ownership can advance', () => {
  const invalid = fresh()
  invalid.ctx.channels.updateMany = () => ({ updated: 1, dry_run: false })
  assert.throws(invalid.preview, /Unconfirmed/)
  for (const updated of [0, 1]) {
    const f = fresh()
    const { approval } = f.preview()
    f.ctx.channels.updateMany = () => ({ updated, dry_run: false })
    assert.throws(() => f.sync(approval), /metadata was not confirmed/)
    assert.equal(f.storage.revision, 1)
  }
})

test('a new feed can leave its original provider group, but cannot be taken from a manually chosen one', () => {
  for (const manual of [true, false]) {
    const f = fresh()
    Object.assign(f.groups[0], { custom: false })
    f.feeds[1].failover_ids = [3]
    Object.assign(f.feeds[0], { channel: 4000, stream_id_custom: null, sort: null, group_id: 1,
      group_internal: manual ? 'Another Group' : f.groups[0].name })
    const { metadata, approval } = f.preview()
    assert.equal(metadata.fields.sort.change, 1)
    assert.equal(metadata.fields.group_id.change, manual ? 0 : 1)
    f.sync(approval)
    assert.equal(f.feeds[0].group_id, manual ? 1 : 2)
    assert.equal(f.feeds[0].epg_channel_id, f.g.id)
    assert.equal(f.feeds[0].sort, '310.0001')
    assert.equal(binding(f).managed.sort, '310.0001')
    assert.equal(binding(f).managed.group_id, manual ? undefined : 2)
    assert.equal(f.preview().metadata.updates, 0)
  }
})

test('native selection never resets manual XMLTV identifiers or cleared positions', () => {
  for (const [field, value, reason] of [
    ['stream_id_custom', 'personal.xmltv', 'custom_identifier'],
    ['stream_id_custom', null, 'custom_identifier'],
    ['sort', null, 'custom_order'],
  ]) {
    const f = editor()
    for (const feed of f.feeds) feed[field] = value
    f.ctx.channels.planLive = () => assert.fail('Manual placement must block the native writer')
    f.install()
    f.ctx.failure = (_, report) => report
    const result = f.preview()
    assert.deepEqual(result.native.blocked, [310])
    assert.equal(result.review[reason], 1)
    assert.deepEqual(result.projected[310], [2, 3, 1])
    assert.deepEqual(f.batches, [])
  }
})

test('an unsupported host stops a guarded sync before any live selection', () => {
  for (const revision of [undefined, null, '', 'invalid']) {
    const f = fresh()
    const { approval } = f.preview()
    const read = f.ctx.channels.get
    f.ctx.channels.get = (...args) => ({ ...read(...args), revision })
    assert.throws(() => f.sync(approval), /channel revisions/)
    assert.deepEqual(f.applied, [])
    assert.equal(f.batches.length, 1)
    assert.equal(f.storage.revision, 1)
  }
})

test('the revision used to apply metadata comes from the verified post-placement row', () => {
  const f = fresh()
  f.feeds[1].failover_ids = [3]
  Object.assign(f.feeds[0], { channel: 4000, stream_id_custom: null, sort: null })
  const tokens = []
  const write = f.ctx.channels.updateMany
  f.ctx.channels.updateMany = rows => {
    tokens.push(rows[0].if_revision)
    return write(rows)
  }
  const { approval } = f.preview()
  f.sync(approval)
  assert.equal(tokens.length, 2)
  assert.notEqual(tokens[0], tokens[1])
  assert.equal(f.feeds[0].channel, 310)
  assert.equal(JSON.stringify(f.storage).includes('if_revision'), false)
})

test('a stale final row cancels the whole metadata batch without retry or history changes', () => {
  const f = fresh()
  delete f.pack.history[310].confirmed[2]
  f.feeds[1].name_custom = null
  const { approval } = f.preview()
  const before = structuredClone(f.storage)
  const write = f.ctx.channels.updateMany
  let attempts = 0
  f.ctx.channels.updateMany = rows => {
    attempts++
    assert.equal(rows.length, 2)
    f.feeds.find(feed => feed.id === rows.at(-1).id).name_custom = 'My new name'
    return write(rows)
  }
  assert.throws(() => f.sync(approval), /metadata was not confirmed/)
  assert.equal(attempts, 1)
  assert.equal(f.batches.length, 1)
  assert.deepEqual(f.storage, before)
  assert.equal(f.feeds.filter(feed => feed.name_custom === 'My new name').length, 1)
  assert.equal(f.feeds.filter(feed => feed.name_custom === null).length, 1)
})
