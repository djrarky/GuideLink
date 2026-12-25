export interface Listing {
  number: number
  name: string
  category: string
  uhd?: boolean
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
  stream_id_custom: string | null
  provider_key: string
  title: string | null
  name: string | null
  title_custom: string | null
  name_custom: string | null
  enabled: boolean
  can_merge: boolean | null
  catchup: string | null
  last_scrubber_live: boolean | null
  video: { width: number | null, height: number | null } | null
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
  name: string
  sid: string
  confirmed: Record<number, { provider_key: string, provider_labels: string }>
}

export interface Baseline extends Target {
  version: 1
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
  held: number[]
}

export type Topology = Record<number, number[]>
export type Groups = Map<number, Feed[]>

interface Page<T> {
  id: number
  status: string
  synced: string | null
  channels: T[]
}
interface PageOptions { after_id: number, limit: number }

// Intentionally narrower than API 2. No mutating, job, network or logging methods.
export interface Context {
  dryRun: boolean
  files: { readJson(path: string): Baseline | null }
  epg: {
    channels(id: number, page: PageOptions): Page<GuideRow> & {
      processing: boolean, xmltv_date: string | null
    }
  }
  playlists: {
    liveChannels(id: number, page: PageOptions): Page<Feed> & Preferences & {
      syncing: boolean, scrubbing: boolean
    }
  }
  heartbeat(progress: number, message: string): void
  success(summary: string, data: unknown): unknown
  failure(summary: string): unknown
}
