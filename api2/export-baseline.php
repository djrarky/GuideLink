<?php

// Run from the PHP editor root with a private output file. Only the parsed Sky
// lineup, historical fingerprints and quarantine IDs cross the version boundary.
use App\Listeners\SyncListener;
use App\Models\Epg;
use App\Models\Playlist;
use App\Models\Plugin;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli' || $argc !== 5 || ! is_file('bootstrap/app.php')) {
    file_put_contents('php://stderr', "Run from the PHP editor root with playlist ID, EPG ID, region and parsed cache path.\n");
    exit(1);
}

function positiveId(string $value): int
{
    return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        ?: throw new InvalidArgumentException('Expected positive IDs and region number.');
}

function decode(string $value): array
{
    return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
}

// Confirm the original UUID-based binding before translating it to API 2.1.
// A changed or missing provider feed must go to review, even at the same slot.
function fingerprint(object $channel, string $expected): ?string
{
    $old = json_encode([$channel->uuid, $channel->source_id, $channel->stream_id], JSON_THROW_ON_ERROR);
    if (! hash_equals($expected, hash('sha256', $old))) {
        return null;
    }

    $identity = [(int) $channel->id, $channel->source_id, $channel->stream_id];
    $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS;

    return hash('sha256', json_encode($identity, $flags));
}

function baseline(int $playlistId, int $epgId, int $region, string $path): array
{
    $plugin = Plugin::where('plugin_id', 'guidelink')->firstOrFail();
    $playlist = Playlist::findOrFail($playlistId);
    $guide = Epg::findOrFail($epgId);
    if ($plugin->hasActiveRuns() || $guide->processing || $playlist->isProcessing()
        || $playlist->syncRuns()->whereIn('status', ['pending', 'queued', 'running'])->exists()
        || $playlist->channelScrubbers()->where(fn ($q) => $q->where('processing', true)->orWhere('status', 'processing'))->exists()) {
        throw new RuntimeException('Wait for plugin runs, imports and scrubbers to finish.');
    }

    $owner = ['extension_plugin_id' => $plugin->id, 'playlist_id' => $playlistId];
    $link = DB::table('plugin_guidelink_links')->where($owner)->where('enabled', true)->sole();
    $profile = DB::table('plugin_guidelink_profiles')->where('extension_plugin_id', $plugin->id)
        ->where('id', $link->extension_plugin_profile_id)->where('enabled', true)->sole();
    $settings = decode($profile->settings);
    if ($settings['provider'] !== 'sky' || (int) $settings['region'] !== $region || (int) $settings['guide_epg_id'] !== $epgId) {
        throw new RuntimeException('The active profile does not match this guide and region.');
    }
    $native = SyncListener::getMergeJob($playlist, 'live');
    if (! $native || $native->weightedConfig || ! $native->deactivateFailoverChannels
        || $native->playlists->pluck('playlist_failover_id')->all() !== [$playlistId]) {
        throw new RuntimeException('This preview supports a single playlist with unweighted live ranking.');
    }

    if (! str_starts_with($path, '/') || ! is_file($path)) {
        throw new RuntimeException('Supply an absolute local path to the parsed cache.');
    }
    $cache = decode(file_get_contents($path));
    $metadata = array_intersect_key($cache['metadata'], array_flip(['provider', 'provider_source', 'region', 'region_fields']));
    if ($metadata['provider'] !== 'sky' || $metadata['provider_source'] !== 'tvchannellists'
        || (int) $metadata['region'] !== $region || empty($cache['entries'])) {
        throw new RuntimeException('The parsed source does not match this region.');
    }
    $entries = array_map(fn ($entry) => array_intersect_key($entry, array_flip(['number', 'name', 'category', 'uhd'])), $cache['entries']);

    $history = [];
    $identities = DB::table('plugin_guidelink_service_identities')->where($owner)
        ->where('guide_epg_id', $epgId)->where('region', (string) $region)->orderBy('channel_number')->get();
    $channels = DB::table('channels')->where('playlist_id', $playlistId)->where('is_vod', false)
        ->get(['id', 'uuid', 'source_id', 'stream_id'])->keyBy('id');
    foreach ($identities as $row) {
        $confirmed = [];
        foreach (decode($row->confirmed_streams) as $id => $binding) {
            $channel = $channels->get($id);
            $confirmed[$id] = [
                'fingerprint' => $channel ? fingerprint($channel, $binding['provider_key'] ?? '') : null,
                'provider_labels' => $binding['provider_labels'] ?? null,
            ];
        }
        $history[$row->channel_number] = [
            'stream_id' => $row->stream_id, 'sid' => (string) $row->service_id,
            'name' => $row->source_name, 'confirmed' => (object) $confirmed,
        ];
    }
    if (! $history) {
        throw new RuntimeException('No successful service identity baseline for this target.');
    }

    return [
        'version' => 2, 'playlist_id' => $playlistId, 'epg_id' => $epgId, 'region' => $region,
        'source' => compact('metadata', 'entries'), 'history' => $history,
        'held' => DB::table('plugin_guidelink_quarantines')->where($owner)->orderBy('channel_id')->pluck('channel_id'),
    ];
}

try {
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    DB::beginTransaction();
    try {
        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $snapshot = baseline(positiveId($argv[1]), positiveId($argv[2]), positiveId($argv[3]), $argv[4]);
        $output = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } finally {
        DB::rollBack();
    }
    echo $output, PHP_EOL;
} catch (Throwable $error) {
    file_put_contents('php://stderr', 'Baseline export failed. Check the selected profile and that the editor is idle. (' . get_class($error) . ')' . PHP_EOL);
    exit(1);
}
