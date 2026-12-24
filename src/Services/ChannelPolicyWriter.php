<?php

namespace AppLocalPlugins\GuideLink\Services;

use App\Models\Channel;
use App\Models\Playlist;
use App\Plugins\Support\PluginExecutionContext;
use AppLocalPlugins\GuideLink\Support\RunCancelled;
use AppLocalPlugins\GuideLink\Support\SyncDeferred;
use Illuminate\Support\Facades\DB;

/**
 * A regional primary and its generic fallback depend on each other's health.
 * Hold the candidate rows through quarantine, primary selection and link updates.
 *
 * @phpstan-import-type MatchRow from ChannelMatcher
 */
final class ChannelPolicyWriter
{
    public function __construct(private readonly GuideLinkServices $services) {}

    /**
     * @param  list<MatchRow>  $matches
     * @return array{array, ?array} Quarantine and recovery reports.
     */
    public function apply(
        Playlist $playlist, PluginExecutionContext $context, array $matches,
        array $quarantinePlan, array $writePlan, array $positions,
    ): array {
        $health = array_column($matches, '_regional_health', 'channel_id');
        $apply = function () use ($playlist, $context, $matches, $quarantinePlan, $writePlan, $positions): array {
            $holds = $this->services->channelQuarantine()->apply($playlist, $quarantinePlan, $context, $writePlan);
            $recovery = null;
            if (! $holds['aborted'] && $holds['failed'] === 0) {
                $recovery = $this->services->matchedChannelRecovery()->apply($playlist, $matches, $writePlan, $context, $positions);
            }

            return [$holds, $recovery];
        };

        PlaylistSyncGuard::assertIdle($playlist->fresh());
        if ($health === []) {
            return $apply();
        }

        ksort($health);

        return DB::transaction(function () use ($playlist, $health, $apply): array {
            $this->checkHealth($playlist, $health);
            [$holds, $recovery] = $apply();
            // Both services also report failures without throwing. Never commit
            // the old primary's removal if recovery was cancelled or failed.
            foreach (array_filter([$holds, $recovery]) as $report) {
                if ($report['aborted']) {
                    throw new RunCancelled('Channel policy cancelled. Quarantine and recovery rolled back.');
                }
                if ($report['failed'] > 0) {
                    throw new \RuntimeException('Quarantine and recovery rolled back. '.implode(' ', $report['errors']));
                }
            }
            $this->checkHealth($playlist, $health);

            return [$holds, $recovery];
        });
    }

    /** @param array<int, bool|null> $expected */
    private function checkHealth(Playlist $playlist, array $expected): void
    {
        $current = Channel::withoutEagerLoads()->where('playlist_id', $playlist->id)
            ->where('user_id', $playlist->user_id)->where('is_vod', false)
            ->whereKey(array_keys($expected))->orderBy('id')->lockForUpdate()
            ->get(['id', 'last_scrubber_live'])->pluck('last_scrubber_live', 'id')->all();
        if ($current !== $expected) {
            throw new SyncDeferred('Regional channel health changed during sync. Primary and backup changes rolled back.');
        }
    }
}
