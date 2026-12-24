<?php

namespace AppLocalPlugins\GuideLink\Actions;

use App\Plugins\Support\PluginActionResult;
use App\Plugins\Support\PluginExecutionContext;
use AppLocalPlugins\GuideLink\Services\FailoverHistory;
use AppLocalPlugins\GuideLink\Services\FailoverReport;
use AppLocalPlugins\GuideLink\Support\Options;
use AppLocalPlugins\GuideLink\Support\ProfileDefaults;
use AppLocalPlugins\GuideLink\Support\ProfileSettings;
use Illuminate\Support\Str;

class AvailabilityReportAction extends GuideLinkAction
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(array $payload, PluginExecutionContext $context): PluginActionResult
    {
        return $this->services->playlistBatchRunner()->runResolved(
            $payload,
            $context,
            'availability',
            'Availability report',
            fn (array $runPayload): PluginActionResult => $this->handleSingle($runPayload, $context),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function handleSingle(array $payload, PluginExecutionContext $context): PluginActionResult
    {
        $countryRules = $this->services->countryRules();
        $playlistResolver = $this->services->playlistResolver();
        $channelRepository = $this->services->channelRepository();
        $parsedSourceLoader = $this->services->parsedSourceLoader();
        $guideMaps = $this->services->guideMaps();
        $matcher = $this->services->channelMatcher($countryRules);
        $analyzer = $this->services->availabilityAnalyzer($channelRepository, $matcher);
        $runResults = $this->services->runResults();

        $context->checkpoint(5, 'Preparing availability report.', log: true);

        $playlist = $playlistResolver->target($payload, $context);
        $rules = $countryRules->resolve($payload, []);
        $includeScrubberLogs = Options::bool($payload, [], 'include_scrubber_logs', ProfileDefaults::bool('include_scrubber_logs'));

        $context->checkpoint(20, 'Loading live channels and scrubber history.', [
            'playlist_id' => $playlist->id,
        ], log: true);

        $channels = $channelRepository->liveChannels($playlist, true);
        $scrubberChannelIds = $channelRepository->scrubberChannelIds($playlist, $includeScrubberLogs);

        $context->checkpoint(45, 'Classifying channel availability.', [
            'channels' => $channels->count(),
            'scrubber_channels' => count($scrubberChannelIds),
        ]);

        $failoverSummaries = $channelRepository->failoverSummaries($channels);
        $quarantined = $this->services->channelQuarantine()->states($playlist, $context);
        $sourceCoverageRows = null;
        $guide = $guideMaps->resolve($payload, $context);
        $sourceEntries = $parsedSourceLoader->entries($payload, $context, $guide['map'], $guide['aliases']);

        $identities = $this->services->serviceIdentities()->prepare($playlist, $payload, $guide, $sourceEntries, $context);
        if ($sourceEntries !== []) {
            $context->checkpoint(60, 'Checking canonical scraper source coverage.');

            $scope = $this->services->scopeFilter($countryRules);
            $included = $scope->split($playlist, $channels, $scope->scopePayload($payload, $sourceEntries), [], $rules)['included'];
            $sourceCoverageRows = $analyzer->sourceCoverageRows(
                $playlist,
                $sourceEntries,
                $included,
                $scrubberChannelIds,
                $matcher->thresholds($payload, []),
                $rules,
                $context,
                $failoverSummaries,
                $quarantined,
                $identities,
            );
        }

        $history = new FailoverHistory($payload, $identities);
        $report = (new FailoverReport($channelRepository, $history))->build(
            $channels, $sourceCoverageRows ?? [], $history->recent($playlist, $context), ProfileSettings::probeMaxAgeDays($payload),
        );
        $channelRows = $analyzer->channelRows($playlist, $channels, $scrubberChannelIds, $failoverSummaries, $report['issues']);
        $summary = [
            ...$analyzer->summary($playlist, $channelRows, $quarantined + $report['backups']),
            'source_coverage' => $sourceCoverageRows === null ? null : $analyzer->sourceCoverageSummary($sourceCoverageRows),
            'failover' => $report['summary'],
        ];

        $unexpected = $summary['availability']['unexplained_disabled_no_fallback'];
        if ($unexpected > 0) {
            $context->warning('Disabled live channels without enabled failover coverage were found.', [
                'channels' => $unexpected,
            ]);
        }

        $context->checkpoint(75, 'Saving availability run results.');

        $resultDetails = $runResults->replaceAvailability(
            $context,
            (int) $playlist->id,
            $channelRows,
            $sourceCoverageRows,
        );

        $context->checkpoint(100, 'Availability report completed.', [
            'availability' => $summary['availability'],
            'source_coverage' => $summary['source_coverage'],
            'run_results' => $resultDetails,
        ], log: true);

        $loss = $summary['failover']['baseline_runs'] === []
            ? 'No sync baseline yet.'
            : $summary['failover']['lost_last_backup'].' lost their last backup.';

        return PluginActionResult::success(
            "Availability report completed for {$playlist->name}: {$summary['availability']['enabled']} enabled, {$summary['availability']['disabled']} disabled. "
            ."{$summary['failover']['without_backup']} without backups, {$summary['failover']['failed_backups']} failed backups, "
            ."{$summary['failover']['stale_measurements']} stale and {$summary['failover']['missing_measurements']} missing measurements. {$loss}"
            .$this->candidateSummary($summary['failover']['backup_candidate_counts']),
            [
                ...$summary,
                'totals' => $summary['availability'],
                'run_results' => $resultDetails,
                'progress' => 100,
            ],
        );
    }

    /** @param  array<string, int>  $counts */
    private function candidateSummary(array $counts): string
    {
        $parts = [];
        foreach ($counts as $reason => $count) {
            $parts[] = $count.' '.Str::plural(FailoverReport::CANDIDATE_LABELS[$reason], $count);
        }

        return $parts === [] ? '' : ' Backup review found '.implode(', ', $parts).'.';
    }
}
