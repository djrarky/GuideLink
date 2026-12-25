import { sha256 } from '@noble/hashes/sha2.js'
import { bytesToHex } from '@noble/hashes/utils.js'
import type { Feed, Identity, Listing } from './contracts.ts'

// The PHP baseline digests json_encode([title, name]). Match its slash
// escaping and UTF-16 escapes, including both halves of a surrogate pair.
export function labelDigest(feed: Pick<Feed, 'title' | 'name'>) {
  const ascii = JSON.stringify([feed.title ?? '', feed.name ?? ''])
    .replaceAll('/', '\\/')
    .replace(/[^\x00-\x7f]/g, unit => '\\u' + unit.charCodeAt(0).toString(16).padStart(4, '0'))
  return bytesToHex(sha256(Uint8Array.from(ascii, c => c.charCodeAt(0))))
}

type Service = Listing & { stream: string, serviceId?: string }

export function verify(feed: Feed, slot: Service | undefined, prior: Identity | undefined) {
  if (!slot || !prior || !slot.serviceId || slot.serviceId !== prior.sid) return 'service'
  if (feed.stream_id_custom !== slot.stream || slot.stream !== prior.stream_id) return 'stream'
  if (prior.name !== slot.name || feed.title_custom !== slot.name || feed.name_custom !== slot.name)
    return 'name'
  const binding = prior.confirmed[feed.id]
  if (!binding || !/^[a-f0-9]{64}$/.test(feed.provider_key) || binding.provider_key !== feed.provider_key)
    return 'provider'
  if (binding.provider_labels !== labelDigest(feed)) return 'provider_labels'
  return null
}
