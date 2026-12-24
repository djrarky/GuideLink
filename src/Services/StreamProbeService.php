<?php

namespace AppLocalPlugins\GuideLink\Services;

use App\Jobs\ProbeChannelStreamsChunk;
use App\Models\Channel;
use App\Models\Playlist;
use App\Plugins\Support\PluginExecutionContext;
use AppLocalPlugins\GuideLink\Support\MatchDecision;
use AppLocalPlugins\GuideLink\Support\RunProgress;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;

/** @phpstan-import-type MatchRow from ChannelMatcher */
final class StreamProbeService
{
    private const BATCH_SIZE = 30;

    /**
     * Schedule a single sequential native job after a successful sync. A
     * disabled duplicate may be a valid backup, so use the confirmed decisions
     * rather than channel visibility. Never probe inside a merge transaction.
     *
     * @param  array<int, MatchRow>  $matches
     * @return array<string, mixed>
     */
    public function schedule(Playlist $playlist, array $matches, int $days, PluginExecutionContext $context): array
    {
        $result = ['max_age_days' => $days, 'due' => 0, 'hidden_due' => 0, 'planned' => 0, 'queued' => 0];
        if ($days === 0) {
            return $result + ['status' => 'disabled'];
        }

        RunProgress::checkCancellation($context);
        $ids = array_column(array_filter($matches, fn (array $row): bool => MatchDecision::isConfirmed($row['decision'])), 'channel_id');
        $due = Channel::withoutEagerLoads()->where('playlist_id', $playlist->id)
            ->where('user_id', $playlist->user_id)->where('is_vod', false)->eligibleForProbe()
            ->whereIntegerInRaw('id', $ids)
            ->where(fn ($q) => $q->whereNull('last_scrubber_live')->orWhere('last_scrubber_live', true))
            ->where(fn ($q) => $q->whereNull('stream_stats_probed_at')->orWhere('stream_stats_probed_at', '<', now()->subDays($days)))
            ->orderBy('id')->pluck('enabled', 'id');
        $result['due'] = $due->count();
        $result['hidden_due'] = $due->reject()->count();
        if ($due->isEmpty()) {
            return $result + ['status' => 'current'];
        }

        // Rotate by ID so persistent failures at the front cannot starve the
        // remaining streams. Successful probes age out of this query.
        $key = "guidelink:stream-probes:{$playlist->id}";
        $cursor = (int) Cache::get($key.':cursor', 0);
        [$next, $wrapped] = $due->keys()->partition(fn (int $id): bool => $id > $cursor);
        $batch = $next->concat($wrapped)->take(self::BATCH_SIZE)->values()->all();
        $result['planned'] = count($batch);
        $result['channel_ids'] = $batch;
        if ($context->dryRun) {
            return $result + ['status' => 'preview'];
        }

        $driver = config('queue.connections.'.config('queue.default').'.driver');
        if (in_array($driver, ['sync', 'null'], true)) {
            $context->warning('Stream measurements require an asynchronous queue. No probes were queued.');

            return $result + ['status' => 'queue_unavailable'];
        }
        if (! Cache::add($key, true, now()->addHour())) {
            return $result + ['status' => 'throttled'];
        }

        try {
            Bus::dispatch(new ProbeChannelStreamsChunk($batch, $playlist->probe_timeout ?? 15));
        } catch (\Throwable $error) {
            Cache::forget($key);
            throw $error;
        }
        $result['queued'] = count($batch);
        Cache::put($key.':cursor', end($batch), now()->addDays(30));

        return $result + ['status' => 'queued'];
    }
}
