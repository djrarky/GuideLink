import type { Baseline, Context, SyncBaseline, Target } from './contracts.ts'
import { thresholdKeys } from './contracts.ts'

function id(value: unknown) {
  const number = typeof value === 'string' && /^\d+$/.test(value) ? Number(value) : value
  if (typeof number !== 'number' || !Number.isSafeInteger(number) || number < 1)
    throw new Error('Choose a playlist, an imported guide and a positive Sky region number')
  return number
}

// Missing quarantine settings must never look like a request to release
// existing holds. JSON from the previous editor has no runtime type checks.
function validBaseline(pack: Baseline | SyncBaseline) {
  if (!pack.history || typeof pack.history !== 'object' || Array.isArray(pack.history)) return false
  if (pack.version === 2) return Array.isArray(pack.held)
  const { profile, held } = pack
  if (!held || typeof held !== 'object' || Array.isArray(held) ||
      Object.entries(held).some(([key, value]) => !/^[1-9]\d*$/.test(key) || typeof value !== 'boolean')) return false
  if (!profile?.thresholds || !thresholdKeys.every(key => Number.isFinite(profile.thresholds[key])) ||
      typeof profile.disable_other_groups !== 'boolean' || typeof profile.include_managed_groups !== 'boolean' ||
      typeof profile.bundled !== 'boolean' || !Array.isArray(profile.aliases)) return false
  const offset = profile.thresholds.sort_floor_offset
  if (offset !== undefined && (!Number.isInteger(offset) || offset < 0 || offset > 100)) return false
  const strings = (list: string[]) => Array.isArray(list) && list.every(item => typeof item === 'string')
  return [profile.include_group_prefixes, profile.exclude_group_regex, profile.preserve_groups,
    profile.preserve_group_name_regex, profile.preserve_channel_title_regex].every(strings) &&
    profile.aliases.every(row => typeof row?.target_stream_id === 'string' && strings(row.aliases))
}

export function targetOf(payload: Record<keyof Target, unknown>): Target {
  return { region: id(payload.region), playlist_id: id(payload.playlist_id), epg_id: id(payload.epg_id) }
}

export function fromFile(ctx: Context, target: Target) {
  const path = ['sky', target.region, target.playlist_id, target.epg_id].join('-') + '.json'
  return () => {
    const pack = ctx.files.readJson(path)
    // A migration requires evidence. Only native setup starts unobserved.
    if (pack && !Object.keys(pack.history ?? {}).length) throw new Error('Missing or mismatched GuideLink baseline')
    return pack
  }
}

export function validate(pack: Baseline | SyncBaseline | null, target: Target) {
  const { region, playlist_id, epg_id } = target
  if (pack && pack.version !== 2 && pack.version !== 3)
    throw new Error('Export a version 3 baseline for sync or a version 2 baseline for assignment checks')
  if (!pack || pack.region !== region || pack.playlist_id !== playlist_id ||
      pack.epg_id !== epg_id || !validBaseline(pack))
    throw new Error('Missing or mismatched GuideLink baseline')
  return pack
}
