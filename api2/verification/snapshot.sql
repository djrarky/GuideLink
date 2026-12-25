-- Run against an isolated Rust editor after the first GuideLink sync.
-- Capture links in playback order, including links owned by inactive channels.
\set ON_ERROR_STOP on
BEGIN TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY;
WITH feeds AS (
    SELECT id, user_id, channel, enabled, can_merge, sort, stream_id_custom
    FROM channels WHERE playlist_id = :'playlist_id'::bigint AND is_vod IS NOT TRUE
), links AS (
    SELECT f.id, f.user_id, f.channel_id, f.channel_failover_id, f.sort,
           f.auto_merge_playlist_id, f.origin_unknown, f.regex_matched,
           a.channel IS DISTINCT FROM b.channel OR
           a.stream_id_custom IS DISTINCT FROM b.stream_id_custom AS cross_service
    FROM channel_failovers f
    LEFT JOIN feeds a ON a.id = f.channel_id
    LEFT JOIN feeds b ON b.id = f.channel_failover_id
    WHERE a.id IS NOT NULL OR b.id IS NOT NULL
), holds AS (
    SELECT h.channel_id, h.user_id, h.extension_plugin_id
    FROM extension_plugin_channel_holds h JOIN feeds c ON c.id = h.channel_id
)
SELECT json_build_object(
    'playlist', :'playlist_id'::bigint,
    'channels', (SELECT json_agg(to_jsonb(c) - 'stream_id_custom' ORDER BY id) FROM feeds c),
    'links', COALESCE((SELECT json_agg(f ORDER BY channel_id, sort, id) FROM links f), '[]'),
    'holds', COALESCE((SELECT json_agg(h ORDER BY channel_id) FROM holds h), '[]')
);
COMMIT;
