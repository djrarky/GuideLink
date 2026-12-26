import assert from 'node:assert/strict'
import { runAction } from '../dist/guidelink-preview/plugin.js'
import { labelDigest } from '../src/identity.ts'

export const payload = { region: 2, playlist_id: 9, epg_id: 8 }
export const logo = id => 'https://d2n0069hmnqmmx.cloudfront.net/epgdata/1.0/newchanlogos/512/512/skychb' + id + '.png'

export function fixture() {
  const name = 'Example Cinema'
  const slot = { name, number: 310, category: 'Movies' }
  const g = { id: 77, name, display_name: name, channel_id: '310.uk', additional_display_names: ['310'], icon: logo(31) }
  const guide = [g]
  const feeds = [1, 2, 3].map(id => ({
    id, name, title: name, title_custom: name, name_custom: name,
    playlist_id: payload.playlist_id, is_vod: false, channel: 310, stream_id_custom: '310.uk', fingerprint: String(id).repeat(64),
    sort: id === 2 ? '310.0000' : '310.0001', epg_channel_id: g.id,
    enabled: id === 2, can_merge: true, failover_ids: id === 2 ? [3, 1] : [],
    catchup: '1', health: { live: true, probed_at: null, video: { width: 1280, height: 720 } },
  }))
  const prefs = { prefer_catchup_as_primary: true, check_resolution: true, deactivate_failovers: true }
  const pack = {
    ...payload, version: 2, held: [],
    history: {},
    source: {
      metadata: { provider: 'sky', provider_source: 'tvchannellists', region: '2', region_fields: { num: 2, itv: 'Local' } },
      entries: [slot],
    },
  }
  function bind() {
    pack.history[310] = {
      name: slot.name, sid: '31', stream_id: '310.uk',
      confirmed: Object.fromEntries(feeds.map(c => [c.id, {
        fingerprint: c.fingerprint, provider_labels: labelDigest(c),
      }])),
    }
  }
  bind()
  // Force one row per page. The adapter has to keep going after a short page.
  const page = (rows, after) => rows.filter(c => c.id > after).slice(0, 1)
  const ctx = {
    dryRun: true,
    heartbeat() {},
    files: { readJson(key) { assert.equal(key, 'sky-2-9-8.json'); return pack } },
    playlists: { get: id => ({ id, syncing: false, scrubbing: false, auto_merge: { ...prefs } }) },
    channels: { list: p => {
      assert.equal(p.playlist_id, payload.playlist_id)
      assert.equal(p.is_vod, false)
      const extras = ctx.expectedExtras ?? ['health', 'failovers']
      const rows = structuredClone(page(feeds, p.after_id))
      if (p.with.includes('scrubber_history')) {
        assert.deepEqual(p.with, [...extras, 'scrubber_history'])
        for (const row of rows) row.failed_in_retained_logs = ctx.failed?.has(row.id) ?? false
      } else assert.deepEqual(p.with, extras)
      return rows
    } },
    epgs: { channels: (id, p) => ({ id, processing: false, channels: structuredClone(page(guide, p.after_id)) }) },
    success: (_, data) => data,
    failure: message => { throw new Error(message) },
  }
  return { pack, slot, g, guide, feeds, prefs, ctx, bind, run: () => runAction('preview', payload, ctx) }
}

// Synthetic stream data with the default PHP thresholds. Force short group
// pages too so a profile cannot silently exclude feeds on the second page.
export function syncFixture() {
  const data = fixture()
  const { ctx, pack, feeds } = data
  pack.version = 3
  pack.held = {}
  pack.profile = {
    include_managed_groups: true, disable_other_groups: true, include_group_prefixes: [],
    exclude_group_regex: [], preserve_groups: [], preserve_group_name_regex: [], preserve_channel_title_regex: [],
    aliases: [], bundled: false,
    thresholds: {
      fuzzy_threshold: 90, min_auto_score: 90, min_auto_margin: 12, sort_floor: 80,
      min_alias_words: 2, min_alias_chars: 4, min_set_tokens: 2, min_ratio_len_ratio: 0.7,
      min_ratio_score: 90, min_partial_len_ratio: 0.65, min_partial_len: 5, min_partial_ratio_score: 80,
      max_short_token_len: 2, min_token_similarity: 60,
    },
  }
  const groups = ['General', 'Movies'].map((name, i) => ({
    id: i + 1, name, playlist_id: payload.playlist_id, is_vod: false,
  }))
  ctx.groups = { list: ({ playlist_id, is_vod, after_id }) => {
    assert.equal(playlist_id, payload.playlist_id)
    assert.equal(is_vod, false)
    return structuredClone(groups.filter(g => g.id > after_id).slice(0, 1))
  } }
  for (const f of feeds) Object.assign(f, { group_id: 2, stream_id: 'original.uk' })
  function add(number, name, extra = {}) {
    pack.source.entries.push({ number, name, category: 'Movies', ...extra })
    data.guide.push({ id: 77 + data.guide.length, display_name: name, name, channel_id: number + '.uk',
      additional_display_names: [String(number)], icon: logo(number) })
  }
  return { ...data, groups, add }
}

export function incoming(feed, label) {
  Object.assign(feed, { title: label, name: label, channel: null, stream_id_custom: null,
    name_custom: null, title_custom: null, sort: null, epg_channel_id: null, enabled: false, failover_ids: [] })
}
