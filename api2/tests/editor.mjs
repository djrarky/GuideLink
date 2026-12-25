import assert from 'node:assert/strict'
import { runAction } from '../dist/sync/guidelink/plugin.js'
import { syncFixture, payload } from './fixture.mjs'

const version = '1'.repeat(64)

export function editor(autoImport = true) {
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
  return { ...f, preview, sync, applied, storage, cache, install }
}
