<?php

namespace AppLocalPlugins\GuideLink\Services;

use App\Models\Channel;
use Illuminate\Database\Eloquent\Collection;

/** Count attached backups independently of visibility. Persist exceptions only. */
final class FailoverReport
{
    public const CANDIDATE_LABELS = [
        'numbered_service_conflict' => 'numbered service conflict',
        'region_unverified' => 'unverified regional feed',
        'missing_service_number' => 'missing service number',
        'other' => 'other candidate',
    ];

    public function __construct(
        private readonly ChannelRepository $channels,
        private readonly FailoverHistory $history,
    ) {}

    /**
     * @param  Collection<int, Channel>  $channels
     * @param  list<array<string, mixed>>  $coverage
     * @return array{issues: array<int, array<string, mixed>>, backups: array<int, true>, summary: array<string, mixed>}
     */
    public function build(Collection $channels, array $coverage, array $snapshots, int $days): array
    {
        $reviews = [];
        foreach ($coverage as $source) {
            if ($source['review_matches'] > 0) {
                foreach ($source['_confirmed_ids'] as $id) {
                    $reviews[$id] = $source;
                }
            }
        }

        $summary = [
            'baseline_runs' => array_keys($snapshots), 'max_age_days' => $days,
            'primaries' => 0, 'without_backup' => 0, 'one_backup' => 0, 'multiple_backups' => 0,
            'lost_last_backup' => 0, 'uncompared_without_backup' => 0, 'without_backup_with_candidates' => 0,
            'failed_primaries' => 0, 'unchecked_primaries' => 0, 'all_backups_failed' => 0,
            'attachments' => 0, 'hidden_attachments' => 0, 'stale_primaries' => 0,
        ];
        $issues = $backups = $streams = $uncovered = [];
        $failed = $unchecked = $stale = $missing = [];
        $cutoff = $days > 0 ? now()->subDays($days)->startOfSecond() : null;
        foreach ($channels as $primary) {
            if (! $primary->enabled) {
                continue;
            }
            $id = (int) $primary->id;
            $attached = $this->channels->validBackups($primary);
            $count = count($attached);
            $summary['primaries']++;
            $summary['attachments'] += $count;
            $bucket = match ($count) {
                0 => 'without_backup', 1 => 'one_backup', default => 'multiple_backups',
            };
            $summary[$bucket]++;

            $details = [];
            if ($count === 0) {
                $prior = $this->history->lastCoverage($primary, $snapshots);
                if ($prior === null) {
                    $summary['uncompared_without_backup']++;
                } elseif ($prior['backup_count'] > 0) {
                    $summary['lost_last_backup']++;
                    $details['last_coverage'] = $prior;
                }
                if (isset($reviews[$id])) {
                    $summary['without_backup_with_candidates']++;
                    $number = $reviews[$id]['source_number'];
                    $details['source_number'] = $number;
                    // Several enabled primaries can refer to the same source.
                    $uncovered[$number] = $reviews[$id]['review_reasons'];
                }
            }

            foreach ($attached as $backupId => $backup) {
                $backups[$backupId] = true;
                $summary['hidden_attachments'] += (int) ! $backup->enabled;
                if ($backup->last_scrubber_live === false) {
                    $details['failed_backups'][] = $backupId;
                    $failed[$backupId] = true;
                } elseif ($backup->last_scrubber_live === null) {
                    $details['unchecked_backups'][] = $backupId;
                    $unchecked[$backupId] = true;
                }
            }
            $allFailed = $count > 0 && count($details['failed_backups'] ?? []) === $count;
            $summary['all_backups_failed'] += (int) $allFailed;
            if ($primary->last_scrubber_live !== true) {
                $details['primary_health'] = $primary->last_scrubber_live === false ? 'failed' : 'unchecked';
                $summary[$details['primary_health'].'_primaries']++;
            }
            foreach ([$id => $primary] + $attached as $streamId => $stream) {
                $streams[$streamId] = true;
                $probed = $stream->stream_stats_probed_at;
                if ($probed === null) {
                    $details['missing_measurements'][] = $streamId;
                    $missing[$streamId] = true;
                } elseif ($cutoff !== null && $probed->lt($cutoff)) {
                    $details['stale_measurements'][] = $streamId;
                    $stale[$streamId] = true;
                }
            }
            $summary['stale_primaries'] += (int) isset($stale[$id]);

            $reason = $this->reason($details, $count, $allFailed);
            if ($reason !== null) {
                $issues[$id] = ['recommendation' => $reason, ...$details];
            }
        }

        // Shared backups can have multiple attachments but count only once
        // towards the number of streams needing a check or measurement.
        return [
            'issues' => $issues,
            'backups' => $backups,
            'summary' => $summary + [
                'backup_candidate_counts' => $this->candidateCounts($uncovered),
                'distinct_backups' => count($backups),
                'failed_backups' => count($failed), 'unchecked_backups' => count($unchecked),
                'distinct_streams' => count($streams), 'missing_measurements' => count($missing),
                'stale_measurements' => count($stale), 'stale_backups' => count(array_intersect_key($stale, $backups)),
            ],
        ];
    }

    /**
     * @param  array<int, array<string, list<int>>>  $uncovered
     * @return array<string, int>
     */
    private function candidateCounts(array $uncovered): array
    {
        $counts = array_fill_keys(array_keys(self::CANDIDATE_LABELS), 0);
        foreach ($uncovered as $reasons) {
            foreach ($reasons as $reason => $ids) {
                $counts[isset($counts[$reason]) ? $reason : 'other'] += count($ids);
            }
        }

        return array_filter($counts);
    }

    /** The Results table shows one reason. Preserve concurrent issues in details. */
    private function reason(array $details, int $count, bool $allFailed): ?string
    {
        return match (true) {
            isset($details['last_coverage']) => 'lost_last_backup',
            ($details['primary_health'] ?? '') === 'failed' => 'primary_failed',
            $count === 0 => isset($details['source_number']) ? 'no_backup_review_candidates' : 'no_backup',
            $allFailed => 'all_backups_failed',
            isset($details['failed_backups']) => 'backup_failed',
            isset($details['unchecked_backups']) => 'backup_unchecked',
            isset($details['primary_health']) => 'primary_unchecked',
            isset($details['stale_measurements']) || isset($details['missing_measurements']) => 'review_measurements',
            default => null,
        };
    }
}
