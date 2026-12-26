import type { Feed, GuideRow, Identity, ServicePlan, SyncBaseline } from './contracts.ts'
import type { Patch } from './metadata.ts'
import { channelSort } from './services.ts'
import { labelDigest } from './identity.ts'
import { numberedGuide } from './sky.ts'

const hash = /^[a-f0-9]{64}$/
const number = /^[1-9]\d*$/
const managedFields = new Set(['channel', 'stream_id_custom', 'title_custom', 'name_custom', 'group_id', 'epg_channel_id', 'sort', 'logo_type'])

export function validHistory(history: SyncBaseline['history'], allowEmpty = false) {
  const ids = new Set<string>()
  if (!history || typeof history !== 'object' || Array.isArray(history) || (!allowEmpty && !Object.keys(history).length)) return false
  for (const [slot, row] of Object.entries(history)) {
    if (!number.test(slot) || !row || typeof row.sid !== 'string' || !number.test(row.sid) || ids.has(row.sid) ||
        typeof row.stream_id !== 'string' || !row.stream_id || !(row.name === null || typeof row.name === 'string') ||
        !(row.missing === undefined || typeof row.missing === 'boolean') ||
        !row.confirmed || typeof row.confirmed !== 'object' || Array.isArray(row.confirmed)) return false
    ids.add(row.sid)
    for (const [id, binding] of Object.entries(row.confirmed)) {
      if (!number.test(id) || !binding || (binding.fingerprint !== null && !hash.test(binding.fingerprint)) ||
          (binding.provider_labels !== null && !hash.test(binding.provider_labels)) ||
          (binding.managed !== undefined && (!binding.managed || typeof binding.managed !== 'object' ||
            Array.isArray(binding.managed) || Object.keys(binding.managed).some(k => !managedFields.has(k))))) return false
    }
  }
  return true
}

// An observation can retain evidence or record actual changes. A value
// that happens to agree with the source never grants write permission.
function binding(feed: Feed, { selection, plan }: ServicePlan, patch?: Patch, previous?: Identity) {
  if (!hash.test(feed.fingerprint)) throw new Error('Missing confirmed provider identity')
  const prior = previous?.confirmed[feed.id]
  const managed = { ...(prior?.fingerprint === feed.fingerprint ? prior.managed : {}) }
  for (const field of Object.keys(managed) as (keyof typeof managed)[]) {
    if (field === 'sort' && managed.sort != null && feed.sort != null && Number(managed.sort) === Number(feed.sort)) continue
    if (managed[field] !== feed[field]) delete managed[field]
  }
  if (plan.changed.includes(feed.id)) {
    if (feed.channel !== selection.channel) managed.channel = selection.channel
    if (feed.stream_id_custom !== selection.stream_id) managed.stream_id_custom = selection.stream_id
    const sort = channelSort(selection.channel, feed.id === plan.primary)
    if (Number(feed.sort) !== Number(sort)) managed.sort = sort
  }
  if (patch) {
    const { id, ...changes } = patch
    Object.assign(managed, changes)
  }
  return { fingerprint: feed.fingerprint, provider_labels: labelDigest(feed), managed }
}

type HistoryPlan = { status: 'verified', history: SyncBaseline['history'] } | { status: 'deferred' }

// Build a candidate observation in memory. Only a completed sync may publish
// it. Missing service IDs are not evidence that a channel disappeared.
export function nextHistory(pack: SyncBaseline, guide: GuideRow[], feeds: Feed[],
                            names: Record<number, string>, plans: ServicePlan[], patches: Patch[]): HistoryPlan {
  const slots = numberedGuide(guide)
  if (!slots.size || [...slots.values()].some(s => !s.serviceId)) return { status: 'deferred' }
  const inventory = new Map(feeds.map(c => [c.id, c]))
  const writes = new Map(patches.map(p => [p.id, p]))
  const next = { ...pack.history }
  for (const service of plans) {
    const { selection } = service
    const n = selection.channel
    const slot = slots.get(n)
    if (!slot?.serviceId || slot.stream !== selection.stream_id || !names[n]) return { status: 'deferred' }
    const old = pack.history[n]
    const same = old && !old.missing && old.sid === slot.serviceId && old.stream_id === slot.stream
    const confirmed: Identity['confirmed'] = {}
    for (const id of selection.candidates) {
      confirmed[id] = binding(inventory.get(id)!, service, writes.get(id), same ? old : undefined)
    }
    // Keep the old label only while a binding still owns both old fields.
    const retainsLabel = same && old.name && Object.values(confirmed).some(({ managed }) =>
      managed?.title_custom === old.name && managed?.name_custom === old.name)
    const name = retainsLabel ? old.name : names[n]
    next[n] = { sid: slot.serviceId, stream_id: slot.stream, name, confirmed, missing: false }
  }
  // A moved SID must not be present at two positions. Defer an ambiguous
  // observation rather than losing an unselected service's previous evidence.
  return validHistory(next) ? { status: 'verified', history: next } : { status: 'deferred' }
}
