<?php

namespace AppLocalPlugins\GuideLink\Services;

use App\Enums\Status;
use App\Jobs\ExecutePluginInvocation;
use App\Models\Playlist;
use App\Plugins\Support\PluginActionResult;
use App\Plugins\Support\PluginExecutionContext;
use AppLocalPlugins\GuideLink\Support\Options;
use AppLocalPlugins\GuideLink\Support\SyncDeferred;
use Cron\CronExpression;
use Illuminate\Support\Facades\Bus;

/** Keep native imports and health scans separate from GuideLink writes. */
final class PlaylistSyncGuard
{
    private const RETRY_MINUTES = 30;

    public static function assertIdle(Playlist $playlist): void
    {
        // The importer sets status before the per-stream flags. Its post-import
        // phases can also outlive both, until the native sync run finishes.
        if ($playlist->status === Status::Processing || $playlist->isProcessing()
            || $playlist->syncRuns()->whereIn('status', ['pending', 'queued', 'running'])->exists()) {
            throw new SyncDeferred('A playlist import is active.');
        }
        if ($playlist->channelScrubbers()->where(fn ($query) => $query
            ->where('processing', true)->orWhere('status', 'processing'))->exists()) {
            throw new SyncDeferred('A channel scrubber is active.');
        }
    }

    private static function applySchedule(PluginExecutionContext $context): ?string
    {
        $settings = $context->settings;
        if ($context->trigger !== 'schedule' || $context->dryRun
            || ! Options::bool([], $settings, 'sync_schedule_enabled', false)
            || ($settings['sync_schedule_mode'] ?? '') !== 'apply') {
            return null;
        }
        $cron = Options::string([], $settings, 'sync_cron');

        return CronExpression::isValidExpression($cron) ? $cron : null;
    }

    public static function retryAllowed(array $payload, PluginExecutionContext $context): bool
    {
        $cron = self::applySchedule($context);

        return $cron !== null && $cron === ($payload['deferred_cron'] ?? null)
            && now()->timestamp < ($payload['deferred_expires'] ?? 0);
    }

    /** Re-resolve assignments on the worker. Never queue credentials or a saved plan. */
    public static function defer(int $playlistId, string $reason, array $payload, PluginExecutionContext $context): PluginActionResult
    {
        $data = ['playlist_id' => $playlistId, 'skipped' => true, 'reason' => $reason];
        $cron = self::applySchedule($context);
        $now = now();
        $retry = $now->copy()->addMinutes(self::RETRY_MINUTES);
        $next = $cron ? (new CronExpression($cron))->getNextRunDate($now) : null;
        if ($next !== null && $next > $retry && ! isset($payload['deferred_playlist_id'])) {
            Bus::dispatch((new ExecutePluginInvocation(
                $context->plugin->id, 'action', 'apply_sync_playlist',
                [
                    'assigned_playlists' => true, 'deferred_playlist_id' => $playlistId,
                    'deferred_cron' => $cron, 'deferred_expires' => $next->getTimestamp(),
                ],
                ['trigger' => 'schedule', 'dry_run' => false],
            ))->delay($retry));

            return PluginActionResult::success('Sync deferred. '.$reason.' One retry queued for '.$retry->toDateTimeString().'.',
                $data + ['retry_at' => $retry->toIso8601String()]);
        }

        return PluginActionResult::success('Sync skipped. '.$reason.' Run again when the playlist is idle.', $data);
    }
}
