import assert from 'node:assert/strict'
import test from 'node:test'
import { readFileSync } from 'node:fs'
import { runAction } from '../dist/sync/guidelink/plugin.js'
import { payload, incoming } from './fixture.mjs'
import { editor } from './editor.mjs'
import { response } from './tvcl.mjs'

const manifest = JSON.parse(readFileSync('dist/sync/guidelink/plugin.json'))
const actions = new Map(manifest.actions.map(a => [a.id, a]))

function setup(load = true) {
  const f = editor(false)
  const { ctx, cache } = f
  const requests = []
  ctx.settings = { transport: 'direct', min_channels: 4 }
  ctx.files = { readJson: () => assert.fail('PHP import'), read: () => assert.fail('Token read') }
  ctx.http = { get(url) {
    requests.push(url)
    return { status: 200, body: JSON.stringify(response()), headers: {} }
  } }
  ctx.store.delete = key => cache.delete(key)
  // Like the editor, pass null for every optional, unfilled field.
  const run = (name, values = {}) => {
    const action = actions.get(name)
    ctx.dryRun = action.dry_run
    const data = { ...payload, ...values }
    return runAction(name, Object.fromEntries(action.fields.map(({ id }) => [id, data[id] ?? null])), ctx)
  }
  if (load) run('load_regions')
  return { ...f, run, requests, view: () => run('view_profile'),
    create: values => run('create_profile', values), edit: values => run('edit_profile', values) }
}

test('native setup uses the sourced region list and never spends a request on save, view or preview', () => {
  const f = setup(false)
  const before = structuredClone(f.feeds)
  assert.throws(f.create, /Load Sky regions/)
  assert.equal(f.requests.length, 0)
  assert.deepEqual(f.run('load_regions').regions.map(r => [r.number, r.name]), [[2, 'Local'], [3, 'Other']])
  assert.equal(f.run('load_regions').from_cache, true)
  assert.throws(() => f.create({ region: 99 }), /Unknown Sky region/)
  assert.equal(f.storage.revision, 0)
  const profile = f.create({ profile_name: 'My Sky' })
  assert.equal(profile.channels, 5)
  assert.equal(profile.revision, 1)
  assert.equal(profile.needs_review, true)
  assert.equal(f.view().region_fields.itv, 'Local')
  assert.deepEqual(f.view().profile.thresholds, f.pack.profile.thresholds)
  assert.equal(f.view().profile.disable_other_groups, false)
  assert.equal(f.view().profile.bundled, true)
  assert.deepEqual(f.storage.value.targets['sky:9:8:2'].history, {})
  assert.throws(f.create, /already/)
  assert.deepEqual(f.preview().projected, { 310: [2, 3, 1] })
  assert.equal(f.run('refresh').changed, false)
  assert.equal(f.storage.revision, 1)
  assert.deepEqual(f.feeds, before)
  assert.deepEqual(f.applied, [])
  assert.equal(f.requests.length, 1)
})

test('an edit patches only supplied fields, clears explicitly and invalidates old approvals', () => {
  const f = setup()
  f.create({ bundled: 'no', include_group_prefixes: 'UK', preserve_groups: 'Private', disable_other_groups: 'yes' })
  const before = f.preview()
  const patch = { revision: '1', min_auto_score: '94', fuzzy_threshold: 91, preserve_groups: '-', profile_name: 'Local TV' }
  assert.equal(f.edit(patch).revision, 2)
  const { profile } = f.view()
  assert.equal(profile.name, 'Local TV')
  assert.equal(profile.thresholds.min_auto_score, 94)
  assert.equal(profile.thresholds.sort_floor, 81)
  assert.equal(profile.bundled, false)
  assert.equal(profile.disable_other_groups, true)
  assert.deepEqual(profile.include_group_prefixes, ['UK'])
  assert.deepEqual(profile.preserve_groups, [])
  assert.equal(f.edit({ ...patch, revision: 2 }).changed, false)
  assert.throws(() => f.edit(patch), /revision/)
  assert.throws(() => f.sync(before.approval), /plan changed/)
  assert.equal(f.applied.length, 0)
  assert.equal(f.storage.revision, 2)
})

test('moving region rekeys one profile atomically, shares the catalogue and refuses overwrites', () => {
  const f = setup()
  f.create({ aliases: '310.uk = Lantern Feature' })
  const changed = f.edit({ revision: 1, new_region: 3 })
  assert.equal(changed.region_fields.itv, 'Other')
  assert.equal(changed.aliases, 1)
  assert.throws(f.view, /create a native profile/)
  assert.equal(f.run('view_profile', { region: 3 }).revision, 2)
  f.create()
  const original = structuredClone(f.storage)
  assert.throws(() => f.edit({ revision: 3, new_region: 3 }), /already has a profile/)
  assert.throws(() => f.edit({ revision: 3, new_region: 999 }), /Unknown Sky region/)
  assert.deepEqual(f.storage, original)
  assert.equal(f.requests.length, 1)
  assert.equal(f.cache.size, 4)
})

test('custom alias replacement and removal affect actual matching without overriding disabled merging', () => {
  const f = setup()
  const extra = { ...f.feeds[1], id: 10 }
  incoming(extra, 'Lantern Feature')
  f.feeds.push(extra)
  f.create()
  assert.equal(f.preview().failovers, 2)
  const aliases = ['310.uk = Lantern Feature', '310.uk = Lantern Showcase']
  assert.equal(f.edit({ revision: 1, aliases: aliases.join('\n') }).aliases, 2)
  assert.deepEqual(f.view().aliases, aliases)
  assert.deepEqual(f.preview().projected[310], [2, 3, 1, 10])
  extra.can_merge = false
  assert.equal(f.preview().failovers, 2)
  extra.can_merge = true
  assert.equal(f.edit({ revision: 2, aliases: '-' }).aliases, 0)
  assert.equal(f.preview().failovers, 2)
  assert.deepEqual(f.view().aliases, [])
  assert.equal(f.requests.length, 1)
})

test('invalid profile input cannot publish a revision or take an existing alias from another service', () => {
  const f = setup()
  f.guide.push({ ...f.g, id: 78, name: 'Example One', display_name: 'Example One', channel_id: '101.uk',
    additional_display_names: ['101'], icon: null })
  f.create()
  for (const [values, reason] of [
    [{ aliases: '100.uk = No Such Channel' }, /missing/],
    [{ aliases: '310.uk = Example One' }, /conflicting/],
    [{ aliases: '310.uk = Night +1' }, /time shift/],
    [{ aliases: '310.uk = Night\n101.uk = NIGHT HD' }, /duplicate/],
    [{ aliases: 'bad row' }, /XMLTV/],
    [{ aliases: '310.uk = HD' }, /Empty/],
    [{ min_auto_score: -1 }, /whole number/],
    [{ bundled: 'false' }, /Yes or No/],
    [{ preserve_channel_title_regex: '[' }, /regular expression/],
    [{ revision: null }, /revision/],
  ]) assert.throws(() => f.edit({ revision: 1, ...values }), reason)
  assert.equal(f.storage.revision, 1)
  assert.deepEqual(f.view().aliases, [])
})

test('first manual sync records only confirmed evidence, and changed profiles pause scheduled writes', () => {
  const f = setup()
  f.create()
  const scheduled = () => {
    f.ctx.trigger = 'schedule'
    f.ctx.settings = { ...f.ctx.settings, schedule_enabled: true, schedule_mode: 'apply',
      schedule_region: 2, schedule_playlist_id: 9, schedule_epg_id: 8 }
    f.ctx.dryRun = false
    try { return runAction('scheduled_sync', { source: 'schedule' }, f.ctx) }
    finally { f.ctx.trigger = 'manual' }
  }
  assert.throws(scheduled, /reviewed sync/)
  assert.equal(f.applied.length, 0)
  f.feeds[0].title_custom = 'Example Cinema HD'
  f.sync(f.preview().approval)
  const view = f.view()
  assert.equal(view.needs_review, false)
  const record = f.storage.value.targets['sky:9:8:2']
  assert.equal(record.history[310].confirmed[1].managed.title_custom, undefined)
  const history = structuredClone(record.history)
  scheduled()
  f.edit({ revision: view.revision, profile_name: 'Revised' })
  assert.deepEqual(f.storage.value.targets['sky:9:8:2'].history, history)
  assert.throws(scheduled, /reviewed sync/)
  assert.equal(f.feeds[0].title_custom, 'Example Cinema HD')
})

test('an expired catalogue still permits ordinary edits, never an implicit download', () => {
  const f = setup()
  f.create()
  f.cache.delete('tvcl:sky-q:v1')
  f.edit({ revision: 1, profile_name: 'Local' })
  assert.throws(() => f.edit({ revision: 2, new_region: 3 }), /Load Sky regions/)
  assert.throws(() => f.run('load_regions'), /24 hours/)
  assert.equal(f.requests.length, 1)
  assert.equal(f.view().profile.name, 'Local')
})

test('profile actions require a manual run, the correct dry-run flag and stable inputs', () => {
  const f = setup(false)
  for (const name of ['load_regions', 'create_profile', 'edit_profile', 'view_profile']) {
    f.ctx.trigger = 'schedule'
    assert.throws(() => f.run(name), /manual/)
    f.ctx.trigger = 'manual'
    f.ctx.dryRun = !actions.get(name).dry_run
    assert.throws(() => runAction(name, payload, f.ctx), /manual/)
  }
  f.ctx.locks.acquire = () => false
  assert.throws(f.create, /in progress/)
  assert.throws(() => f.run('load_regions'), /in progress/)
  f.ctx.locks.acquire = () => true
  f.run('load_regions')
  const read = f.ctx.epgs.channels
  let calls = 0
  f.ctx.epgs.channels = (...args) => {
    if (++calls === 3) f.g.name = 'Interrupted'
    return read(...args)
  }
  assert.throws(f.create, /changed during/)
  assert.equal(f.storage.revision, 0)
  assert.equal(f.requests.length, 1)
})

test('an imported profile remains editable without reopening PHP files or replacing ownership evidence', () => {
  const f = editor(false)
  f.pack.profile.thresholds.min_alias_chars = 7
  f.pack.profile.thresholds.sort_floor_offset = 12
  f.pack.profile.thresholds.sort_floor = 78
  f.pack.profile.aliases = [{ target_stream_id: '310.uk', aliases: ['Cinema Special'] }]
  f.pack.history[310].confirmed[2].managed = { name_custom: 'Example Cinema' }
  f.install()
  f.ctx.files.readJson = () => assert.fail('Reopened migrated baseline')
  const edit = (revision, fuzzy_threshold) =>
    runAction('edit_profile', { ...payload, revision, fuzzy_threshold }, f.ctx)
  edit(1, 5)
  edit(2, 90)
  const saved = f.storage.value.targets['sky:9:8:2']
  assert.deepEqual(saved.history, f.pack.history)
  assert.deepEqual(saved.profile, f.pack.profile)
  assert.equal(f.cache.size, 1)
  assert.deepEqual(f.applied, [])
})

test('a failed region move leaves the previous profile and its lineup readable', () => {
  const f = setup()
  f.create()
  const original = f.view()
  const save = f.ctx.state.replace
  f.ctx.state.replace = () => { throw new Error('Lost revision') }
  assert.throws(() => f.edit({ new_region: 3, revision: 1 }), /Lost revision/)
  assert.deepEqual(f.view(), original)
  assert.equal(f.preview().state_revision, 1)
  f.ctx.state.replace = save
  assert.equal(f.edit({ new_region: 3, revision: 1 }).revision, 2)
  assert.equal(f.requests.length, 1)
})

test('an empty service history is only valid for a native profile awaiting its first reviewed sync', () => {
  const f = editor(false)
  f.pack.history = {}
  assert.throws(f.install, /baseline/)
  assert.equal(f.storage.revision, 0)
  const initial = setup()
  initial.create()
  delete initial.storage.value.targets['sky:9:8:2'].needsReview
  assert.throws(initial.preview, /identity history/)
})

test('a failed region download leaves state empty and enforces the shared request reservation', () => {
  const f = setup(false)
  f.ctx.http.get = () => { f.requests.push(1); throw new Error('untrusted error') }
  assert.throws(() => f.run('load_regions'), /download failed/)
  assert.throws(() => f.run('load_regions'), /24 hours/)
  assert.throws(f.create, /Load Sky regions/)
  assert.equal(f.requests.length, 1)
  assert.equal(f.storage.revision, 0)
})

test('Check Channels works on a new native profile before first sync and leaves review pending', () => {
  const f = setup()
  f.create()
  const before = structuredClone(f.storage)
  const report = f.run('check_channels')
  assert.equal(report.failover.primaries, 1)
  assert.deepEqual(report.failover.baseline_revisions, [])
  assert.equal(f.requests.length, 1)
  assert.deepEqual(f.storage, before)
  assert.equal(f.view().needs_review, true)
})
