<?php

namespace AppLocalPlugins\GuideLink\Services;

use App\Models\Channel;
use App\Models\Playlist;
use App\Plugins\Support\PluginExecutionContext;
use AppLocalPlugins\GuideLink\Support\ChannelAttributes;
use AppLocalPlugins\GuideLink\Support\SourceSettings;
use Illuminate\Support\Facades\DB;

/**
 * One compact run result per applied playlist. A check can see losses both
 * during the last sync and after it, without advancing either snapshot.
 */
final class FailoverHistory
{
    private array $scope;

    private array $serviceIds;

    public function __construct(array $payload, ServiceIdentitySnapshot $identities)
    {
        $this->scope = [
            ...SourceSettings::identity($payload),
            'mode' => $payload['source_mode'] ?? null,
            'source_playlist' => $payload['source_playlist_id'] ?? null,
            'guide' => $payload['guide_epg_id'] ?? null,
        ];
        $this->serviceIds = array_column($identities->services, 'service_id', 'channel_number');
    }

    public function record(Playlist $playlist, ChannelRepository $channels, RunResultRepository $results, PluginExecutionContext $context): void
    {
        if ($context->dryRun) {
            return;
        }

        // Re-read after native recovery. The matching inputs predate promotions.
        $groups = [];
        foreach ($channels->liveChannels($playlist, false) as $primary) {
            $groups[$primary->id] = [
                'service' => $this->serviceKey($primary),
                'backups' => array_keys($channels->validBackups($primary)),
            ];
        }
        $results->replaceRows($context, (int) $playlist->id, [[
            'status' => 'recorded', 'scope' => $this->scope, 'groups' => $groups,
        ]], 'failover_snapshot');
    }

    /** @return array<int, array<string, array<int, int>>> Latest first, keyed by run, service and member. */
    public function recent(Playlist $playlist, PluginExecutionContext $context): array
    {
        $rows = DB::table(RunResultRepository::TABLE.' as result')
            ->join('extension_plugin_runs as run', 'run.id', '=', 'result.extension_plugin_run_id')
            ->where('result.extension_plugin_id', $context->plugin->id)
            ->where('run.extension_plugin_id', $context->plugin->id)
            ->where('result.playlist_id', $playlist->id)
            ->where('result.result_type', 'failover_snapshot')
            ->where('run.status', 'completed')->where('run.dry_run', false)
            ->orderByDesc('run.id')->limit(2)->get(['run.id', 'result.details']);

        $history = [];
        foreach ($rows as $row) {
            $snapshot = json_decode($row->details, true);
            // Never reach through an intervening region or guide change.
            if (($snapshot['scope'] ?? null) != $this->scope || ! is_array($snapshot['groups'] ?? null)) {
                break;
            }
            $members = [];
            foreach ($snapshot['groups'] as $primaryId => $group) {
                if (! is_string($group['service'] ?? null) || ! is_array($group['backups'] ?? null)) {
                    break 2;
                }
                $service = $group['service'];
                $members[$service][$primaryId] = count($group['backups']);
                // Index the previous group once. A promoted backup can still
                // identify the service even if it is now the only feed.
                foreach ($group['backups'] as $backupId) {
                    if (! isset($snapshot['groups'][$backupId])) {
                        $members[$service][$backupId] = count($group['backups']);
                    }
                }
            }
            $history[$row->id] = $members;
        }

        return $history;
    }

    /**
     * A promoted backup must have belonged to the same service. Never infer
     * a loss from an unrelated stream reusing a playlist position.
     *
     * @return array{run_id: int, backup_count: int}|null
     */
    public function lastCoverage(Channel $primary, array $history): ?array
    {
        $key = $this->serviceKey($primary);
        $last = null;
        foreach ($history as $runId => $members) {
            $count = $members[$key][$primary->id] ?? null;
            if ($count === null) {
                break;
            }
            $last = ['run_id' => $runId, 'backup_count' => $count];
            if ($last['backup_count'] > 0) {
                break;
            }
        }

        return $last;
    }

    private function serviceKey(Channel $primary): string
    {
        $number = (string) $primary->channel;

        return hash('sha256', json_encode([
            $number, ChannelAttributes::streamId($primary), $this->serviceIds[(int) $number] ?? null,
            ChannelAttributes::streamId($primary) === '' ? $primary->id : null,
        ], JSON_THROW_ON_ERROR));
    }
}
