<?php

namespace AppLocalPlugins\GuideLink\Services;

use App\Models\Channel;
use App\Models\Playlist;
use App\Plugins\Support\PluginExecutionContext;
use AppLocalPlugins\GuideLink\Support\ChannelAttributes;
use AppLocalPlugins\GuideLink\Support\MatchDecision;
use Illuminate\Database\Eloquent\Collection;

/**
 * @phpstan-import-type SourceEntry from ParsedSourceLoader
 * @phpstan-import-type FailoverSummary from ChannelRepository
 */
class AvailabilityAnalyzer
{
    public function __construct(
        private readonly ChannelRepository $channels,
        private readonly ChannelMatcher $matcher,
    ) {}

    /**
     * @param  Collection<int, Channel>  $channels
     * @param  array<int, true>  $scrubberChannelIds
     * @param  array<int, FailoverSummary>|null  $failoverSummaries  Summaries from this report's loaded channels.
     * @param  array<int, array<string, mixed>>  $issues  Sparse failover findings by primary.
     * @return array<int, array<string, mixed>>
     */
    public function channelRows(Playlist $playlist, Collection $channels, array $scrubberChannelIds, ?array $failoverSummaries = null, array $issues = []): array
    {
        return $channels
            ->map(function (Channel $channel) use ($playlist, $scrubberChannelIds, $failoverSummaries, $issues): array {
                $failovers = $failoverSummaries[$channel->id] ?? $this->channels->failoverSummary($channel);
                $scrubberFlagged = isset($scrubberChannelIds[(int) $channel->id]);

                return [
                    ...ChannelAttributes::reportRow($playlist, $channel),
                    ...($issues[$channel->id] ?? []),
                    'enabled' => (bool) $channel->enabled,
                    'scrubber_flagged' => $scrubberFlagged,
                    'failover_total' => $failovers['total'],
                    'failover_enabled' => $failovers['enabled'],
                    'enabled_failovers' => implode(' | ', $failovers['enabled_titles']),
                    'status' => $this->channelStatus($channel, $scrubberFlagged, $failovers['enabled']),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $channelRows
     * @param  array<int, mixed>  $intentional  Attached backups and quarantines keyed by channel ID.
     * @return array<string, mixed>
     */
    public function summary(Playlist $playlist, array $channelRows, array $intentional = []): array
    {
        $statusCounts = array_count_values(array_map(
            fn (array $row): string => (string) $row['status'],
            $channelRows,
        ));

        $unexpected = 0;
        foreach ($channelRows as $row) {
            if ($row['status'] === 'disabled_no_fallback' && ! isset($intentional[$row['channel_id']])) {
                $unexpected++;
            }
        }

        return [
            'playlist' => [
                'id' => (int) $playlist->id,
                'uuid' => (string) $playlist->uuid,
                'name' => (string) $playlist->name,
            ],
            'availability' => [
                'total' => count($channelRows),
                'enabled' => $statusCounts['enabled'] ?? 0,
                'disabled' => count($channelRows) - ($statusCounts['enabled'] ?? 0),
                'primary_disabled_with_enabled_fallback' => $statusCounts['primary_disabled_with_enabled_fallback'] ?? 0,
                'scrubber_disabled_no_fallback' => $statusCounts['scrubber_disabled_no_fallback'] ?? 0,
                'disabled_no_fallback' => $statusCounts['disabled_no_fallback'] ?? 0,
                'unexplained_disabled_no_fallback' => $unexpected,
            ],
        ];
    }

    /**
     * @param  list<SourceEntry>  $sourceEntries
     * @param  Collection<int, Channel>  $channels
     * @param  array<int, true>  $scrubberChannelIds
     * @param  array<string, int|float>  $thresholds  Complete settings from ChannelMatcher::thresholds().
     * @param  array<string, mixed>  $rules
     * @param  array<int, object>  $quarantined  Restrictions keyed by channel ID.
     * @param  array<int, FailoverSummary>|null  $failoverSummaries  Summaries from this report's loaded channels.
     * @return array<int, array<string, mixed>>
     */
    public function sourceCoverageRows(
        Playlist $targetPlaylist,
        array $sourceEntries,
        Collection $channels,
        array $scrubberChannelIds,
        array $thresholds,
        array $rules,
        ?PluginExecutionContext $context = null,
        ?array $failoverSummaries = null,
        array $quarantined = [],
        ?ServiceIdentitySnapshot $identities = null,
    ): array {
        $matchesBySourceNumber = $this->matchesBySourceNumber($sourceEntries, $channels, $thresholds, $rules, $context, $quarantined, $identities);
        $rows = [];

        foreach ($sourceEntries as $source) {
            $sourceNumber = (int) $source['number'];
            $matches = $matchesBySourceNumber[$sourceNumber] ?? [];
            $confirmed = [];
            $review = [];
            foreach ($matches as $match) {
                if (MatchDecision::isConfirmed($match['decision'])) {
                    $confirmed[] = $match;
                } else {
                    $review[] = $match;
                }
            }
            $coverage = $this->coverageStats($confirmed, $scrubberChannelIds, $failoverSummaries);
            $status = $confirmed !== [] ? $this->sourceCoverageStatus($coverage)
                : ($review !== [] ? 'needs_review' : 'no_iptv_match');
            $bestMatch = $confirmed[0] ?? $review[0] ?? null;

            $rows[] = [
                'target_playlist_id' => (int) $targetPlaylist->id,
                'target_playlist_uuid' => (string) $targetPlaylist->uuid,
                'source_number' => $sourceNumber,
                'source_name' => $source['name'],
                'source_category' => $source['category'],
                'source_stream_id' => $source['stream_id'] ?? '',
                'status' => $status,
                'recommendation' => $this->sourceCoverageRecommendation($status),
                '_confirmed_ids' => array_map(fn (array $match): int => (int) $match['channel']->id, $confirmed),
                ...($review ? ['review_reasons' => $this->reviewReasons($review)] : []),
                'matched_channel_ids' => $this->joinedChannelField($confirmed, 'id'),
                'matched_channel_titles' => $this->joinedChannelField($confirmed, 'title'),
                'review_channel_ids' => $this->joinedChannelField($review, 'id'),
                'review_channel_titles' => $this->joinedChannelField($review, 'title'),
                'review_matches' => count($review),
                'enabled_matches' => $coverage['enabled'],
                'disabled_matches' => $coverage['disabled'],
                'scrubber_matches' => $coverage['scrubber'],
                'enabled_failovers' => count($coverage['failover_ids']),
                'failover_titles' => implode(' | ', $coverage['failover_titles']),
                'best_score' => $bestMatch['score'] ?? '',
                'best_decision' => $bestMatch['decision'] ?? '',
                'best_matched_on' => $bestMatch['matched_on'] ?? '',
            ];
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public function sourceCoverageSummary(array $rows): array
    {
        $statusCounts = array_count_values(array_map(
            fn (array $row): string => (string) $row['status'],
            $rows,
        ));
        $sourceTotal = count($rows);
        $enabled = $statusCounts['enabled_coverage'] ?? 0;

        return [
            'source_total' => $sourceTotal,
            'enabled_coverage' => $enabled,
            'disabled_only_with_enabled_fallback' => $statusCounts['disabled_only_with_enabled_fallback'] ?? 0,
            'scrubber_disabled_no_fallback' => $statusCounts['scrubber_disabled_no_fallback'] ?? 0,
            'disabled_only_no_fallback' => $statusCounts['disabled_only_no_fallback'] ?? 0,
            'no_iptv_match' => $statusCounts['no_iptv_match'] ?? 0,
            'needs_review' => $statusCounts['needs_review'] ?? 0,
            'coverage_percent' => $sourceTotal > 0 ? round(($enabled / $sourceTotal) * 100, 2) : 0.0,
        ];
    }

    private function channelStatus(Channel $channel, bool $scrubberFlagged, int $enabledFailovers): string
    {
        if ($channel->enabled) {
            return 'enabled';
        }

        if ($enabledFailovers > 0) {
            return 'primary_disabled_with_enabled_fallback';
        }

        if ($scrubberFlagged) {
            return 'scrubber_disabled_no_fallback';
        }

        return 'disabled_no_fallback';
    }

    /**
     * @param  list<SourceEntry>  $sourceEntries
     * @param  Collection<int, Channel>  $channels
     * @param  array<string, int|float>  $thresholds
     * @param  array<string, mixed>  $rules
     * @param  array<int, object>  $quarantined
     * @return array<int, array<int, array{channel: Channel, decision: string, score: int, matched_on: string, reason: string}>>
     */
    private function matchesBySourceNumber(array $sourceEntries, Collection $channels, array $thresholds, array $rules, ?PluginExecutionContext $context, array $quarantined, ?ServiceIdentitySnapshot $identities): array
    {
        $matches = [];

        $results = $this->matcher->playlistMatches($channels, $sourceEntries, $thresholds, $rules, $context, $quarantined, coverage: true, identities: $identities);
        foreach ($results as [$channel, $result]) {
            $source = $result['source'];
            if (! is_array($source) || ! isset($source['number'])) {
                continue;
            }

            $matches[(int) $source['number']][] = [
                'channel' => $channel,
                'decision' => (string) $result['decision'],
                'score' => (int) $result['score'],
                'matched_on' => (string) ($result['matched_on'] ?? ''),
                'reason' => $this->coverageReason($result),
            ];
        }

        foreach ($matches as &$sourceMatches) {
            usort($sourceMatches, fn (array $left, array $right): int => [
                (int) $right['channel']->enabled,
                $right['score'],
                -((int) $right['channel']->id),
            ] <=> [
                (int) $left['channel']->enabled,
                $left['score'],
                -((int) $left['channel']->id),
            ]);
        }

        return $matches;
    }

    /** @param  array<string, mixed>  $result */
    private function coverageReason(array $result): string
    {
        $reason = ($result['exclusion_reason'] ?? '') ?: $result['review_reason'];
        $query = $result['candidates'][0]['query'] ?? null;
        if ($reason !== ChannelMatcher::NUMBERED_SERVICE_MISMATCH || $query === null) {
            return $reason;
        }

        // Use the winning normalized query. Quality badges, guide positions
        // and a shared timeshift such as +1 are not service numbers.
        $name = preg_replace('/\+\p{Nd}*/u', '', $query) ?? $query;

        return preg_match('/\p{Nd}/u', $name) ? 'numbered_service_conflict' : 'missing_service_number';
    }

    /** @return array<string, list<int>> One explanation per distinct review reason. */
    private function reviewReasons(array $matches): array
    {
        $reasons = [];
        foreach ($matches as $match) {
            $reasons[$match['reason']][] = (int) $match['channel']->id;
        }

        return $reasons;
    }

    private function sourceCoverageStatus(array $coverage): string
    {
        return match (true) {
            $coverage['enabled'] > 0 => 'enabled_coverage',
            $coverage['failover_ids'] !== [] => 'disabled_only_with_enabled_fallback',
            $coverage['scrubber'] > 0 => 'scrubber_disabled_no_fallback',
            default => 'disabled_only_no_fallback',
        };
    }

    private function sourceCoverageRecommendation(string $status): string
    {
        return match ($status) {
            'enabled_coverage' => 'covered',
            'disabled_only_with_enabled_fallback' => 'review_disabled_primary',
            'scrubber_disabled_no_fallback' => 'review_scrubber_disablement',
            'disabled_only_no_fallback' => 'review_disabled_channel',
            'needs_review' => 'review_mapping',
            default => 'add_or_map_channel',
        };
    }

    /**
     * @param  array<int, array{channel: Channel, decision: string, score: int, matched_on: string, reason: string}>  $matches
     * @param  array<int, true>  $scrubberChannelIds
     * @param  array<int, FailoverSummary>|null  $failoverSummaries
     * @return array{enabled: int, disabled: int, scrubber: int, failover_titles: array<int, string>, failover_ids: array<int, int>}
     */
    private function coverageStats(array $matches, array $scrubberChannelIds, ?array $failoverSummaries): array
    {
        $coverage = [
            'enabled' => 0,
            'disabled' => 0,
            'scrubber' => 0,
            'failover_titles' => [],
            'failover_ids' => [],
        ];
        $failoverTitles = [];

        foreach ($matches as $match) {
            $channel = $match['channel'];
            $coverage[$channel->enabled ? 'enabled' : 'disabled']++;
            $coverage['scrubber'] += isset($scrubberChannelIds[(int) $channel->id]) ? 1 : 0;

            $failovers = $failoverSummaries[$channel->id] ?? $this->channels->failoverSummary($channel);
            foreach ($failovers['enabled_ids'] as $id) {
                $coverage['failover_ids'][$id] = $id;
            }
            foreach ($failovers['enabled_titles'] as $title) {
                $failoverTitles[$title] = $title;
            }
        }

        $coverage['failover_ids'] = array_values($coverage['failover_ids']);
        $coverage['failover_titles'] = array_values($failoverTitles);

        return $coverage;
    }

    /**
     * @param  array<int, array{channel: Channel, decision: string, score: int, matched_on: string, reason: string}>  $matches
     */
    private function joinedChannelField(array $matches, string $field): string
    {
        $values = [];

        foreach ($matches as $match) {
            $channel = $match['channel'];
            $values[] = match ($field) {
                'id' => (string) $channel->id,
                'title' => ChannelAttributes::title($channel),
                default => '',
            };
        }

        return implode(' | ', array_values(array_filter($values)));
    }
}
