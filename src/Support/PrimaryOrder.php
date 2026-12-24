<?php

namespace AppLocalPlugins\GuideLink\Support;

/**
 * Native merges break equal scores with channels.sort (decimal, four places).
 * Keep that hint local to one managed service. Never renumber a channel or
 * try to order feeds belonging to another playlist.
 */
final class PrimaryOrder
{
    /**
     * @param  list<array<string, mixed>>  $matches
     * @param  array<string, mixed>  $config
     * @return array<int, int> Channel ID => shared guide position
     */
    public static function positions(array $matches, array $config): array
    {
        if (! $config['deactivate_failover'] || $config['merge_key'] !== 'stream_id' || count($config['playlist_ids']) !== 1) {
            return [];
        }

        $groups = [];
        foreach ($matches as $match) {
            $key = trim((string) $match['source_stream_id']);
            if ($key !== '' && MatchDecision::isConfirmed($match['decision'])) {
                $groups[$key][$match['channel_id']] = (int) $match['source_number'];
            }
        }

        $positions = [];
        foreach ($groups as $group) {
            if (count($group) > 1 && count(array_unique($group)) === 1) {
                $positions += $group;
            }
        }

        return $positions;
    }

    public static function sort(int $position, bool $primary): int|string
    {
        return $primary ? $position : $position.'.0001';
    }
}
