export interface Listing {
  number: number
  name: string
  category: string
  uhd?: boolean
  aliases?: string[]
}

export interface GuideRow {
  id: number
  channel_id: string
  display_name: string | null
  name: string
  additional_display_names: string[] | null
  icon: string | null
}

export interface Feed {
  id: number
  channel: number | null
  stream_id: string | null
  group_id: number | null
  epg_channel_id: number | null
  group: string | null
  group_internal: string | null
  logo_type: string | null
  sort: number | string | null
  stream_id_custom: string | null
  playlist_id: number
  is_vod: false
  fingerprint: string
  title: string | null
  name: string | null
  title_custom: string | null
  name_custom: string | null
  enabled: boolean
  can_merge: boolean | null
  held_by_this_plugin?: boolean
  failed_in_retained_logs?: boolean
  catchup: string | null
  health: {
    live: boolean | null
    probed_at: string | null
    video: { width: number | null, height: number | null } | null
  }
  failover_ids: number[]
}

export interface Preferences {
  check_resolution: boolean
  prefer_catchup_as_primary: boolean
  deactivate_failovers: boolean
}

export interface Target {
  region: number
  playlist_id: number
  epg_id: number
}

export interface Identity {
  stream_id: string
  name: string | null
  sid: string
  missing?: boolean
  confirmed: Record<number, {
    fingerprint: string | null
    provider_labels: string | null
    managed?: Partial<Pick<Feed, 'title_custom' | 'name_custom' | 'channel' | 'group_id' | 'epg_channel_id' | 'stream_id_custom' | 'sort' | 'logo_type'>>
  }>
}

interface Snapshot extends Target {
  source: {
    metadata: {
      provider: string
      provider_source: string
      region: string
      region_fields: Record<string, string | number>
    }
    entries: Listing[]
  }
  history: Record<number, Identity>
}

export interface Group {
  id: number
  playlist_id: number
  name: string
  is_vod: boolean
  enabled: boolean
  custom: boolean
  is_merged: boolean
  parent_id: number | null
  sort_order: number | string | null
}
export const thresholdKeys = [
  'fuzzy_threshold', 'min_auto_score', 'min_auto_margin', 'sort_floor', 'min_alias_words', 'min_alias_chars',
  'min_set_tokens', 'min_ratio_len_ratio', 'min_ratio_score', 'min_partial_len_ratio', 'min_partial_len',
  'min_partial_ratio_score', 'max_short_token_len', 'min_token_similarity',
] as const
export type Thresholds = Record<typeof thresholdKeys[number], number> & { sort_floor_offset?: number }
export interface Profile {
  name?: string
  include_managed_groups: boolean
  disable_other_groups: boolean
  include_group_prefixes: string[]
  exclude_group_regex: string[]
  preserve_groups: string[]
  preserve_group_name_regex: string[]
  preserve_channel_title_regex: string[]
  thresholds: Thresholds
  bundled: boolean
  aliases: { target_stream_id: string, aliases: string[] }[]
}
export interface Baseline extends Snapshot { version: 2, held: number[] }
export interface SyncBaseline extends Snapshot {
  version: 3
  profile: Profile
  // Presence means held. The value is the merge preference before quarantine.
  held: Record<number, boolean>
}
export interface Selection {
  playlist_id: number
  channel: number
  stream_id: string
  candidates: number[]
  hold: number[]
}

export type Topology = Record<number, number[]>
export type Groups = Map<number, Feed[]>

interface Status {
  id: number
  status: string
  synced: string | null
}
interface PageOptions { after_id: number, limit: number }

export interface LivePlan {
  primary: number
  failovers: number[]
  links_changed: boolean
  applied: boolean
  changed: number[]
  revision: string
}

export interface ServicePlan {
  selection: Selection
  plan: LivePlan
}

// Neither preview entrypoint can call the write API.
export interface Context {
  dryRun: boolean
  files: { readJson(path: string): Baseline | SyncBaseline | null }
  epgs: {
    channels(id: number, page: PageOptions): Status & {
      processing: boolean, xmltv_date: string | null, channels: GuideRow[]
    }
  }
  playlists: {
    get(id: number): (Status & {
      syncing: boolean, scrubbing: boolean, auto_merge: Preferences
    }) | null
  }
  groups: { list(filter: PageOptions & { playlist_id: number, is_vod: false }): Group[] }
  channels: {
    planLive?(selection: Selection): LivePlan
    list(filter: PageOptions & {
      playlist_id: number, is_vod: false
      with: ['health', 'failovers'] | ['health', 'failovers', 'holds', 'scrubber_history'?]
    }): Feed[]
  }
  heartbeat(progress: number, message: string): void
  success(summary: string, data: unknown): unknown
  failure(summary: string, data?: unknown): unknown
}
