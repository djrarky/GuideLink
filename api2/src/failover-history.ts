import type { Feed, GuideRow, ServicePlan } from './contracts.ts'
import { digest } from './decisions.ts'
import { streamId } from './names.ts'
import { numberedGuide } from './sky.ts'

type Chains = Record<number, { service: string, backups: number[] }>
export interface Observation { revision: number, chains: Chains }

// Old profiles have no observations. Reject malformed evidence rather
// than reporting a loss from a partial or unrecognised snapshot.
export function validObservations(rows: Observation[], revision: number) {
  if (!Array.isArray(rows) || rows.length > 2) return false
  for (const row of rows) {
    if (!row || !Number.isSafeInteger(row.revision) || row.revision < 1 || row.revision > revision ||
        !row.chains || typeof row.chains !== 'object' || Array.isArray(row.chains)) return false
    revision = row.revision - 1
    for (const [id, chain] of Object.entries(row.chains)) {
      if (!/^[1-9]\d*$/.test(id) || !chain || !/^[a-f0-9]{64}$/.test(chain.service) ||
          !Array.isArray(chain.backups) || new Set(chain.backups).size !== chain.backups.length ||
          chain.backups.some(b => !Number.isSafeInteger(b) || b < 1 || b === Number(id))) return false
    }
  }
  return true
}

function serviceKey(guide: ReturnType<typeof numberedGuide>, number: number | null, stream: string, primary: number) {
  return digest([number, stream, guide.get(number ?? 0)?.serviceId ?? null, stream ? null : primary])
}

// Prepare alongside identity history so the state size check still precedes
// any writes. A sync publishes only after confirming every planned chain.
export function plannedChains(guide: GuideRow[], feeds: Feed[], plans: ServicePlan[]) {
  const slots = numberedGuide(guide)
  const chains: Chains = {}
  for (const feed of feeds) {
    if (feed.enabled) chains[feed.id] = {
      service: serviceKey(slots, feed.channel, streamId(feed), feed.id),
      backups: [...new Set(feed.failover_ids)].filter(id => id !== feed.id),
    }
  }
  for (const { selection, plan } of plans) {
    for (const id of [...selection.candidates, ...selection.hold]) delete chains[id]
    chains[plan.primary] = {
      service: serviceKey(slots, selection.channel, selection.stream_id, plan.primary),
      backups: plan.failovers,
    }
  }
  return chains
}

// A promoted backup may identify its former chain. A reused slot alone
// cannot. Stop at the first missing observation, even if older data exists.
export function previousCoverage(guide: GuideRow[], observations: Observation[]) {
  const slots = numberedGuide(guide)
  const history = observations.map(({ revision, chains }) => {
    const members = new Map<string, number>()
    for (const [primary, { service, backups }] of Object.entries(chains)) {
      members.set(service + ':' + primary, backups.length)
      for (const id of backups) {
        if (!chains[id]) members.set(service + ':' + id, backups.length)
      }
    }
    return { revision, members }
  })
  return (feed: Feed) => {
    const key = serviceKey(slots, feed.channel, streamId(feed), feed.id) + ':' + feed.id
    let prior
    for (const { revision, members } of history) {
      const backup_count = members.get(key)
      if (backup_count === undefined) break
      prior = { revision, backup_count }
      if (backup_count) break
    }
    return prior
  }
}
