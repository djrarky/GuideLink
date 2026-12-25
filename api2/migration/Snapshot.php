<?php

declare(strict_types=1);

namespace GuideLink\Migration;

use PDO;
use RuntimeException;

/** Only deliberate, operator-facing errors may reach stderr. */
final class Refused extends RuntimeException {}

function encode(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
}

function digest(mixed $value): string
{
    return hash('sha256', encode($value));
}

function positiveId(mixed $value): int
{
    if (is_bool($value) || ! is_scalar($value) || is_float($value)
        || ! filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
        throw new Refused('Expected a positive integer ID.');
    }

    return (int) $value;
}

function one(PDO $db, string $sql, array $params = []): array
{
    $query = $db->prepare($sql);
    $query->execute($params);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== 1) {
        throw new Refused('Missing or ambiguous installation, playlist or active Sky profile.');
    }

    return $rows[0];
}

/** Read the legacy tables again after the in-place upgrade. An export alone never grants a hold. */
final class Snapshot
{
    public static function read(PDO $db, int $plugin, int $playlist, int $region): array
    {
        $scope = one($db, <<<'SQL'
            SELECT p.user_id, p.uuid, p.status, p.processing, l.id AS link_id, g.id AS profile_id,
                   g.settings::json->>'region' AS region, g.settings::json->>'provider' AS provider,
                   g.settings::json->>'guide_epg_id' AS epg
            FROM playlists p JOIN users u ON u.id = p.user_id
            JOIN plugin_guidelink_links l ON l.playlist_id = p.id AND l.enabled
            JOIN plugin_guidelink_profiles g ON g.id = l.extension_plugin_profile_id
                AND g.extension_plugin_id = l.extension_plugin_id AND g.enabled
            WHERE l.extension_plugin_id = ? AND p.id = ?
            SQL, [$plugin, $playlist]);
        if ($scope['provider'] !== 'sky' || $scope['region'] !== (string) $region || ! $scope['uuid']) {
            throw new Refused('The active Sky region or playlist identity does not match.');
        }
        self::requireIdle($db, $scope, $playlist);
        $user = positiveId($scope['user_id']);
        $identity = [
            'plugin' => $plugin, 'playlist' => $playlist, 'user' => $user, 'region' => $region,
            'playlist_key' => digest($scope['uuid']), 'link' => $scope['link_id'],
            'profile' => $scope['profile_id'], 'epg' => positiveId($scope['epg']),
        ];

        // Keep both directions. A disabled feed can still play through a failover link.
        $query = $db->prepare(<<<'SQL'
            SELECT q.id, q.channel_id, q.original_can_merge, q.created_at, q.updated_at,
                   c.user_id, c.playlist_id, c.created_at AS channel_created, c.updated_at AS channel_updated, c.uuid, ids.copies,
                   c.source_id, c.stream_id, c.is_vod, c.is_aio_failover_clone, c.aio_integration_id,
                   c.enabled, c.can_merge,
                   EXISTS (SELECT 1 FROM channel_failovers f WHERE f.channel_id = q.channel_id) OR
                   EXISTS (SELECT 1 FROM channel_failovers f WHERE f.channel_failover_id = q.channel_id) AS linked
            FROM plugin_guidelink_quarantines q LEFT JOIN channels c ON c.id = q.channel_id
            LEFT JOIN (
                SELECT source_id, count(*) AS copies FROM channels
                WHERE playlist_id = ? AND is_vod IS FALSE GROUP BY source_id
            ) ids ON ids.source_id = c.source_id
            WHERE q.extension_plugin_id = ? AND q.playlist_id = ? ORDER BY q.channel_id
            SQL);
        $query->execute([$playlist, $plugin, $playlist]);
        $holds = [];
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            $id = positiveId($row['channel_id']);
            if (isset($holds[$id])) {
                throw new Refused('Duplicate legacy hold.');
            }
            $holds[$id] = [
                'record' => positiveId($row['id']),
                'generation' => digest([$row['created_at'], $row['updated_at'], $row['channel_created'], $row['channel_updated'], $row['uuid']]),
                'fingerprint' => digest([$id, $row['source_id'], $row['stream_id']]),
                'original_can_merge' => $row['original_can_merge'],
                'skip' => self::reason($row, $playlist, $user),
            ];
        }
        if (! $holds) {
            throw new Refused('No legacy quarantine rows for this selection.');
        }

        $inventory = one($db, <<<'SQL'
            SELECT count(*) AS live, count(*) FILTER (WHERE c.can_merge IS NOT TRUE AND q.id IS NULL) AS unowned_disabled
            FROM channels c LEFT JOIN plugin_guidelink_quarantines q
                ON q.channel_id = c.id AND q.playlist_id = c.playlist_id AND q.extension_plugin_id = ?
            WHERE c.playlist_id = ? AND c.is_vod IS FALSE
            SQL, [$plugin, $playlist]);

        return compact('identity', 'inventory', 'holds');
    }

    private static function requireIdle(PDO $db, array $scope, int $playlist): void
    {
        $flags = json_decode($scope['processing'] ?? 'null', true, 512, JSON_THROW_ON_ERROR);
        $busy = one($db, <<<'SQL'
            SELECT EXISTS (SELECT 1 FROM sync_runs WHERE playlist_id = ? AND status IN ('pending','queued','running'))
                OR EXISTS (SELECT 1 FROM channel_scrubbers WHERE playlist_id = ? AND (processing OR status = 'processing'))
                OR EXISTS (SELECT 1 FROM extension_plugin_runs WHERE status IN ('pending','queued','running')) AS busy
            SQL, [$playlist, $playlist]);
        if ($scope['status'] === 'processing' || in_array(true, (array) $flags, true) || $busy['busy']) {
            throw new Refused('Wait for imports, scrubbers and plugin jobs to finish.');
        }
    }

    private static function reason(array $row, int $playlist, int $user): ?string
    {
        return match (true) {
            $row['original_can_merge'] !== true => 'originally_disabled',
            $row['playlist_id'] !== $playlist || $row['user_id'] !== $user => 'wrong_scope_or_missing',
            $row['is_vod'] !== false || $row['is_aio_failover_clone'] !== false
                || $row['aio_integration_id'] !== null => 'unsupported_channel',
            // IPTV feeds often have no guide ID. Keep that exact value in the fingerprint.
            ! $row['created_at'] || ! $row['updated_at'] || ! $row['channel_created'] || ! $row['channel_updated']
                || trim((string) $row['source_id']) === '' => 'missing_identity',
            $row['copies'] !== 1 => 'ambiguous_provider_id',
            $row['channel_created'] > $row['created_at'] => 'recreated_channel',
            $row['enabled'] !== false || $row['can_merge'] !== false => 'flags_changed',
            $row['linked'] => 'linked',
            default => null,
        };
    }
}
