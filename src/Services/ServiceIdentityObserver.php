<?php

namespace AppLocalPlugins\GuideLink\Services;

use App\Models\Playlist;
use App\Plugins\Support\PluginExecutionContext;
use AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support\SkyServiceIds;
use AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support\SkyServiceIndex;
use AppLocalPlugins\GuideLink\Support\MatchDecision;
use AppLocalPlugins\GuideLink\Support\Options;
use AppLocalPlugins\GuideLink\Support\ProfileDefaults;
use AppLocalPlugins\GuideLink\Support\RunCancelled;
use AppLocalPlugins\GuideLink\Support\RunProgress;
use AppLocalPlugins\GuideLink\Support\SourceSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Read the baseline before matching and advance it only after successful sync.
 *
 * @phpstan-import-type MatchRow from ChannelMatcher
 * @phpstan-import-type WritePlanRow from WritePlanBuilder
 * @phpstan-import-type SourceEntry from ParsedSourceLoader
 */
final class ServiceIdentityObserver
{
    public const TABLE = 'plugin_guidelink_service_identities';

    public function __construct(private readonly SkyServiceIndex $index = new SkyServiceIndex) {}

    /** @param  list<SourceEntry>  $entries */
    public function prepare(
        Playlist $playlist, array $payload, array $guide, array $entries, PluginExecutionContext $context,
    ): ServiceIdentitySnapshot {
        $source = SourceSettings::identity($payload);
        $mode = strtolower(Options::string($payload, [], 'source_mode', ProfileDefaults::SOURCE_MODE_SCRAPER_CACHE));
        if ($mode !== ProfileDefaults::SOURCE_MODE_SCRAPER_CACHE || $source['country'] !== 'uk' || $source['provider'] !== 'sky') {
            return new ServiceIdentitySnapshot(['status' => 'unsupported']);
        }
        if ($guide['importing'] ?? false) {
            return new ServiceIdentitySnapshot(['status' => 'importing']);
        }

        $scope = [
            'extension_plugin_id' => (int) $context->plugin->id,
            'playlist_id' => (int) $playlist->id,
            'guide_epg_id' => $guide['epg']['id'],
            'region' => $source['region'],
        ];

        try {
            $index = $this->index->ids($guide, $source['region']);
            $logos = SkyServiceIds::extract($guide['map'], $guide['icons']);
            $ids = $index ?? $logos;
            $counts = [
                'numbered' => count($guide['map']), 'identified' => count($ids),
                'identity_source' => $index !== null ? 'sky.services.json' : 'logo',
            ];
            if ($index !== null && array_diff_assoc($logos, $index)) {
                return new ServiceIdentitySnapshot($counts + ['status' => 'conflict']);
            }
            // Never interpret broken, missing or duplicate IDs as removals.
            if (! $ids || count($ids) !== count($guide['map']) || array_diff_key($ids, $guide['labels'])) {
                return new ServiceIdentitySnapshot($counts + ['status' => $ids ? 'incomplete' : 'unavailable']);
            }

            $services = $this->services($ids, $guide, $entries);
            $previous = Schema::hasTable(self::TABLE) ? $this->previous($scope) : [];
            if ($previous && max(array_column($previous, 'last_run_id')) > $context->run->id) {
                return new ServiceIdentitySnapshot($counts + ['status' => 'superseded']);
            }

            return new ServiceIdentitySnapshot($counts, $scope, $services, $previous);
        } catch (RunCancelled $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $context->warning('Service identity lookup failed. Using ordinary matching.', [
                ...$scope, 'exception' => $exception::class,
            ]);

            return new ServiceIdentitySnapshot(['status' => 'failed']);
        }
    }

    /**
     * @param  list<MatchRow>  $matches
     * @param  list<WritePlanRow>  $writes
     * @return array<string, mixed>
     */
    public function observe(
        ServiceIdentitySnapshot $snapshot, array $matches, array $writes,
        PluginExecutionContext $context, RunResultRepository $results,
    ): array {
        $counts = $snapshot->summary;
        if (isset($counts['status'])) {
            return $counts;
        }
        $scope = $snapshot->scope;
        $services = $snapshot->services;
        try {
            $matches = array_column($matches, null, 'channel_id');
            $writes = array_column($writes, 'native_changes', 'channel_id');
            $installed = Schema::hasTable(self::TABLE);
            if (! $installed && ! $context->dryRun) {
                throw new \RuntimeException('Missing service identity schema.');
            }

            return DB::transaction(function () use ($scope, $services, $counts, $matches, $writes, $installed, $context, $results): array {
                RunProgress::checkCancellation($context);
                if (! $context->dryRun) {
                    // Serialize even the first observation, when there is no SID row to lock.
                    DB::table('playlists')->where('id', $scope['playlist_id'])->lockForUpdate()->firstOrFail(['id']);
                }
                $previous = $installed ? $this->previous($scope) : [];
                if (! $context->dryRun && $previous && max(array_column($previous, 'last_run_id')) > $context->run->id) {
                    return $counts + ['status' => 'superseded'];
                }

                $streams = $this->confirmedStreams($matches, $writes, $services, $previous);
                $changes = (new ServiceIdentityComparison)->changes($previous, $services, $matches, $streams);
                if (! $context->dryRun) {
                    $this->save($scope, $services, $streams, $previous, (int) $context->run->id);
                }
                $results->replaceRows($context, $scope['playlist_id'], $changes, 'service_identity');
                RunProgress::checkCancellation($context);

                return $counts + [
                    'status' => $context->dryRun ? 'preview' : 'recorded',
                    'initial' => $previous === [],
                    'confirmed_streams' => array_sum(array_map('count', $streams)),
                    'changes' => array_count_values(array_column($changes, 'status')),
                ];
            });
        } catch (RunCancelled $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // SQL exceptions can contain the entire batch of channel metadata.
            $context->warning('Service identity observation failed. The previous baseline was retained.', [
                ...$scope, 'exception' => $exception::class,
            ]);

            return ['status' => 'failed'];
        }
    }

    /** The listing and the EPG can adopt seasonal names on different days. */
    private function services(array $ids, array $guide, array $entries): array
    {
        $listings = array_column($entries, null, 'number');
        $services = [];
        foreach ($ids as $number => $sid) {
            $listing = $listings[$number] ?? null;
            $services[$sid] = [
                'service_id' => $sid,
                'channel_number' => $number,
                'stream_id' => $guide['map'][$number],
                'guide_name' => $guide['labels'][$number],
                'source_name' => empty($listing['guide_only']) ? ($listing['name'] ?? null) : null,
            ];
        }

        return $services;
    }

    private function previous(array $scope): array
    {
        $previous = [];
        foreach (DB::table(self::TABLE)->where($scope)->orderBy('channel_number')->get() as $row) {
            $row->confirmed_streams = json_decode($row->confirmed_streams, true, flags: JSON_THROW_ON_ERROR);
            $previous[$row->service_id] = (array) $row;
        }

        return $previous;
    }

    /** Only claim fields from successful writes. Pre-existing custom labels may be manual edits. */
    private function confirmedStreams(array $matches, array $writes, array $services, array $previous): array
    {
        $byNumber = array_column($services, 'service_id', 'channel_number');
        $streams = [];
        foreach ($matches as $id => $match) {
            $sid = $byNumber[$match['source_number']] ?? null;
            if (! MatchDecision::isConfirmed($match['decision']) || $sid === null
                || $match['source_stream_id'] !== $services[$sid]['stream_id']) {
                continue;
            }

            $key = ServiceIdentityComparison::providerKey($match['channel_uuid'], $match['_decision_state']);
            $prior = $previous[$sid]['confirmed_streams'][$id] ?? null;
            $managed = ($prior['provider_key'] ?? null) === $key
                && $previous[$sid]['missing_since'] === null
                && $previous[$sid]['stream_id'] === $services[$sid]['stream_id']
                ? $prior['managed'] : [];
            $streams[$sid][$id] = [
                'provider_key' => $key,
                'provider_labels' => ServiceIdentityComparison::providerLabels($match['_decision_state']),
                'managed' => array_intersect_key(($writes[$id] ?? []) + $managed, [
                    'channel' => true, 'stream_id_custom' => true, 'title_custom' => true, 'name_custom' => true,
                ]),
            ];
        }

        return $streams;
    }

    private function save(array $scope, array $services, array $streams, array $previous, int $runId): void
    {
        $now = now();
        $rows = [];
        foreach ($services as $sid => $service) {
            $rows[] = $scope + $service + [
                'confirmed_streams' => json_encode($streams[$sid] ?? [], JSON_THROW_ON_ERROR),
                'last_run_id' => $runId, 'last_seen_at' => $now, 'missing_since' => null,
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table(self::TABLE)->upsert($chunk, [...array_keys($scope), 'service_id'], [
                'channel_number', 'stream_id', 'guide_name', 'source_name', 'confirmed_streams',
                'last_run_id', 'last_seen_at', 'missing_since', 'updated_at',
            ]);
        }

        $missing = array_keys(array_diff_key($previous, $services));
        if ($missing) {
            DB::table(self::TABLE)->where($scope)->whereIn('service_id', $missing)->whereNull('missing_since')
                ->update(['missing_since' => $now, 'updated_at' => $now]);
        }
    }
}
