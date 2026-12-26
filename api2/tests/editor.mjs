import { createHash } from 'node:crypto'
import assert from 'node:assert/strict'
import { runAction } from '../dist/sync/guidelink/plugin.js'
import { syncFixture, payload } from './fixture.mjs'

export function editor(autoImport = true) {
  const f = syncFixture()
  const { ctx, feeds } = f
  const applied = []
  for (const feed of feeds) feed.held_by_this_plugin = false
  for (const group of f.groups) Object.assign(group, {
    custom: true, enabled: true, is_merged: false, parent_id: null, sort_order: group.id === 2 ? 1 : 2,
  })
  ctx.channels.get = (id, options) => {
    assert.deepEqual(options.with, ['holds', 'revision'])
    const feed = feeds.find(f => f.id === id)
    return feed ? { ...structuredClone(feed), revision: revision(feed) } : null
  }
  const revision = feed => createHash('sha256').update(JSON.stringify(feed)).digest('hex')
  const batches = []
  ctx.channels.updateMany = rows => {
    const changes = rows.map(({ if_revision, ...patch }) => {
      if (if_revision !== revision(feeds.find(f => f.id === patch.id))) throw new Error('Stale channel')
      return patch
    })
    batches.push({ dryRun: ctx.dryRun, changes: structuredClone(changes) })
    if (!ctx.dryRun)
      for (const patch of changes) Object.assign(feeds.find(f => f.id === patch.id), patch)
    return { updated: ctx.dryRun ? 0 : changes.length, dry_run: ctx.dryRun }
  }
  ctx.trigger = 'manual'
  ctx.expectedExtras = ['health', 'failovers', 'holds']
  ctx.channels.planLive = ({ candidates, hold, channel, stream_id }) => {
    const primary = feeds.find(c => candidates.includes(c.id) && c.enabled)
    const first = primary?.id ?? candidates[0]
    const order = [...new Set([...(primary?.failover_ids ?? []), ...candidates])]
    const failovers = order.filter(id => id !== first && candidates.includes(id))
    const changed = [...hold, ...candidates.filter(id => {
      const feed = feeds.find(f => f.id === id)
      return feed.held_by_this_plugin || feed.enabled !== (id === first) || feed.channel !== channel ||
        feed.stream_id_custom !== stream_id || Number(feed.sort) !== channel + (id === first ? 0 : 0.0001)
    })]
    const members = feeds.filter(f => candidates.includes(f.id) || hold.includes(f.id))
    const revision = createHash('sha256').update(JSON.stringify(members)).digest('hex')
    return { primary: first, failovers, changed, links_changed: true, applied: false, revision }
  }
  ctx.channels.applyLive = (selection, revision) => {
    const plan = ctx.channels.planLive(selection)
    assert.equal(revision, plan.revision)
    for (const id of plan.changed) {
      const feed = feeds.find(f => f.id === id)
      const enabled = id === plan.primary
      if (selection.hold.includes(id))
        Object.assign(feed, { can_merge: false, enabled: false, held_by_this_plugin: true })
      else Object.assign(feed, {
        channel: selection.channel, stream_id_custom: selection.stream_id,
        can_merge: true, enabled, held_by_this_plugin: false, sort: selection.channel + (enabled ? '.0000' : '.0001'),
      })
    }
    applied.push(selection)
    return { ...plan, applied: true }
  }
  const storage = { revision: 0, value: null }
  const cache = new Map()
  ctx.user = { id: 12 }
  ctx.locks = { acquire: () => true }
  ctx.state = {
    read: () => structuredClone(storage),
    replace(revision, value) {
      assert.equal(ctx.dryRun, false)
      assert.equal(revision, storage.revision)
      storage.value = structuredClone(value)
      return { revision: ++storage.revision, dry_run: false }
    },
  }
  ctx.store = {
    get: k => structuredClone(cache.get(k) ?? null),
    set(k, value) {
      assert.equal(ctx.dryRun, false)
      cache.set(k, structuredClone(value))
      return { saved: 1, dry_run: false }
    },
  }
  const install = () => {
    ctx.dryRun = false
    return runAction('import_baseline', payload, ctx)
  }
  const preview = () => {
    if (autoImport && !storage.revision) install()
    ctx.dryRun = true
    return runAction('preview', payload, ctx)
  }
  const sync = approval => {
    ctx.dryRun = false
    return runAction('sync', { ...payload, approval }, ctx)
  }
  return { ...f, batches, preview, sync, applied, storage, cache, install }
}
