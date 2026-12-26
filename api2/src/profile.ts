import type { Profile, Target } from './contracts.ts'
import { targetOf, validate } from './baseline.ts'
import { idlePlaylist, readGuide } from './plugin.ts'
import { lookupKey, markers, normalize } from './names.ts'
import { regionalSource, type RefreshContext } from './refresh.ts'
import { SkySource, type Service } from './sky.ts'
import { openTarget } from './storage.ts'

// Same starting values as ProfileDefaults and ChannelMatcher in GuideLink PHP.
// Edits always start from the saved profile, including imported tuning.
const defaults: Profile = {
  include_managed_groups: true, disable_other_groups: false, bundled: true,
  include_group_prefixes: [], exclude_group_regex: [], preserve_groups: [],
  preserve_group_name_regex: [], preserve_channel_title_regex: [], aliases: [],
  thresholds: {
    fuzzy_threshold: 90, min_auto_score: 90, min_auto_margin: 12, sort_floor: 80,
    min_alias_words: 2, min_alias_chars: 4, min_set_tokens: 2, min_ratio_len_ratio: 0.7,
    min_ratio_score: 90, min_partial_len_ratio: 0.65, min_partial_len: 5, min_partial_ratio_score: 80,
    max_short_token_len: 2, min_token_similarity: 60,
  },
}

type Form = Target & Record<string, unknown>
const lists = ['include_group_prefixes', 'exclude_group_regex', 'preserve_groups',
  'preserve_group_name_regex', 'preserve_channel_title_regex'] as const

// The editor sends null for blank action fields. Blank means keep, including
// when a future manifest adds a field to an already installed profile.
const blank = (v: unknown) => v == null || v === ''

function lines(value: unknown) {
  if (typeof value !== 'string' || !value.trim() || value.length > 16384) throw new Error('Invalid profile list')
  if (value.trim() === '-') return []
  const items = value.split(/\r?\n/).map(item => item.trim()).filter(Boolean)
  if (items.length > 256 || items.some(item => item.length > 256 || /[\x00-\x1f]/.test(item)))
    throw new Error('Too many or invalid profile entries')
  return items
}

function aliases(value: unknown) {
  const groups = new Map<string, string[]>()
  const seen = new Set<string>()
  for (const line of lines(value)) {
    const pair = /^([^\s=]+)\s*=\s*(.+)$/.exec(line)
    if (!pair) throw new Error('Use one XMLTV ID = alias per line')
    const id = pair[1]!, alias = pair[2]!
    const key = lookupKey(alias)
    if (!key || seen.has(key)) throw new Error('Empty or duplicate custom alias')
    seen.add(key)
    const group = groups.get(id) ?? []
    group.push(alias)
    groups.set(id, group)
  }
  return Array.from(groups, ([target_stream_id, aliases]) => ({ target_stream_id, aliases }))
}

function settings(form: Form, current = defaults): Profile {
  const result = { ...current, thresholds: { ...current.thresholds } }
  if (!blank(form.profile_name)) {
    if (typeof form.profile_name !== 'string' || !form.profile_name.trim() || form.profile_name.length > 80)
      throw new Error('Invalid profile name')
    result.name = form.profile_name.trim()
  }
  for (const key of ['bundled', 'include_managed_groups', 'disable_other_groups'] as const) {
    const value = form[key]
    if (blank(value)) continue
    if (value !== 'yes' && value !== 'no') throw new Error('Choose Yes or No for ' + key)
    result[key] = value === 'yes'
  }
  for (const key of lists) {
    if (blank(form[key])) continue
    const items = lines(form[key])
    if (key.endsWith('_regex')) {
      try { for (const pattern of items) new RegExp(pattern, 'iu') }
      catch { throw new Error('Invalid regular expression in ' + key) }
    }
    result[key] = items
  }
  for (const key of ['fuzzy_threshold', 'min_auto_score', 'min_auto_margin'] as const) {
    const raw = form[key]
    if (blank(raw)) continue
    const n = typeof raw === 'string' && /^\d+$/.test(raw) ? Number(raw) : raw
    if (typeof n !== 'number' || !Number.isInteger(n) || n < 0 || n > 100)
      throw new Error('Expected a whole number from 0 to 100 for ' + key)
    if (key === 'fuzzy_threshold') {
      const offset = current.thresholds.sort_floor_offset ??
        (current.thresholds.fuzzy_threshold - current.thresholds.sort_floor)
      if (n < offset) result.thresholds.sort_floor_offset = offset
      result.thresholds.sort_floor = Math.max(0, n - offset)
    }
    result.thresholds[key] = n
  }
  if (!blank(form.aliases)) result.aliases = aliases(form.aliases)
  return result
}

// SkySource already checks competing owners. For a newly supplied alias
// also require a real target now, and never route a +1 label to the base.
function verifyAliases(profile: Profile, lineup: Map<number, Service>) {
  const slots = new Map([...lineup.values()].filter(s => s.stream).map(s => [s.stream, s]))
  for (const row of profile.aliases) {
    const slot = slots.get(row.target_stream_id)
    if (!slot) throw new Error('Custom alias target is missing from this region and guide')
    const shift = markers(normalize(slot.name)).shifts
    if (row.aliases.some(name => markers(normalize(name)).shifts !== shift))
      throw new Error('Custom alias has a different time shift')
  }
}

export function profileAction(ctx: RefreshContext, action: 'create_profile' | 'view_profile' | 'edit_profile', form: Form) {
  const target = targetOf(form)
  const create = action === 'create_profile'
  const state = openTarget(ctx, target, create)
  const previous = create ? undefined : state.load()
  if (previous) validate(previous, target)
  if (action === 'view_profile' && previous) {
    const { aliases, ...profile } = previous.profile
    state.unchanged()
    return ctx.success('Sky region ' + target.region + ', revision ' + state.revision + '.', {
      ...target, revision: state.revision, needs_review: state.needsReview, profile,
      region_fields: previous.source.metadata.region_fields,
      aliases: aliases.flatMap(row => row.aliases.map(name => row.target_stream_id + ' = ' + name)),
    })
  }
  if (!create && form.revision !== state.revision && form.revision !== String(state.revision))
    throw new Error('Profile revision changed. Run View profile again.')
  const playlist = JSON.stringify(idlePlaylist(ctx, target.playlist_id))
  const guide = readGuide(ctx, target.epg_id)
  const region = !create && !blank(form.new_region) ? targetOf({ ...target, region: form.new_region }).region : target.region
  const source = previous && region === target.region ? previous.source : regionalSource(ctx, region, guide.guide)
  const profile = settings(form, previous?.profile)
  const lineup = new SkySource(source).channelsForRegion(region, guide.guide, profile)
  if (!blank(form.aliases) || region !== target.region) verifyAliases(profile, lineup)
  if (playlist !== JSON.stringify(idlePlaylist(ctx, target.playlist_id)) ||
      JSON.stringify(guide) !== JSON.stringify(readGuide(ctx, target.epg_id)))
    throw new Error('Playlist or guide changed during profile setup')
  state.writer()
  const revision = state.saveProfile(region, profile, source)
  const changed = revision !== state.revision
  const status = !changed ? 'Unchanged' : create ? 'Created' : 'Updated'
  return ctx.success(status + ' Sky profile for region ' + region + ', revision ' + revision + '. Preview before applying.', {
    ...target, region, revision, changed, needs_review: changed || state.needsReview, region_fields: source.metadata.region_fields,
    channels: source.entries.length, aliases: profile.aliases.reduce((n, row) => n + row.aliases.length, 0),
  })
}
