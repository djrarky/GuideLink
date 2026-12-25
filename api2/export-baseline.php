<?php

// Run from the PHP editor root with a private output file. Only the parsed Sky
// lineup, matching settings and identity evidence cross the version boundary.
use App\Listeners\SyncListener;
use App\Models\Epg;
use App\Models\Playlist;
use App\Models\Plugin;
use AppLocalPlugins\GuideLink\Services\AliasSetRepository;
use AppLocalPlugins\GuideLink\Services\ChannelMatcher;
use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;
use AppLocalPlugins\GuideLink\Support\ProfileSettings;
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

// Export inputs, never the results of a previous match. The bundled aliases
// ship with the preview. Custom aliases must belong to the selected guide.
function matchingProfile(Plugin $plugin, array $settings, int $epgId): array
{
    if (! $plugin->isTrusted() || ! $plugin->hasVerifiedIntegrity()) {
        throw new RuntimeException('GuideLink must be trusted and verified.');
    }
    if (! class_exists(AppLocalPlugins\GuideLink\Plugin::class, false)) {
        require_once $plugin->path.'/Plugin.php';
        new AppLocalPlugins\GuideLink\Plugin;
    }
    $profile = array_intersect_key(ProfileSettings::fromPayload($settings), array_flip([
        'include_group_prefixes', 'exclude_group_regex', 'preserve_groups',
        'preserve_group_name_regex', 'preserve_channel_title_regex',
        'include_managed_groups', 'disable_other_groups',
    ]));
    $profile['thresholds'] = (new ChannelMatcher(new CountryRulesRepository))->thresholds($settings, []);
    $profile['bundled'] = false;
    $profile['aliases'] = [];
    $ids = AliasSetRepository::setIds($settings['alias_set_ids'] ?? []);
    $custom = [];
    foreach ($ids as $id) {
        $set = DB::table('plugin_guidelink_alias_sets')->where('extension_plugin_id', $plugin->id)
            ->where('id', $id)->where('country', 'uk')->where('enabled', true)->sole();
        if ($set->bundle_id === 'sky-uk') {
            $profile['bundled'] = true;
        } elseif (! $set->bundle_id && (int) $set->guide_epg_id === $epgId) {
            $custom[] = $id;
        } else {
            throw new RuntimeException('Unsupported alias bundle or reference guide.');
        }
    }
    if ($custom) {
        $rows = DB::table('plugin_guidelink_aliases')->where('extension_plugin_id', $plugin->id)
            ->where('enabled', true)->orderBy('id')->get(['alias_set_ids', 'aliases', 'target_stream_id']);
        foreach ($rows as $row) {
            if (array_intersect($custom, AliasSetRepository::setIds($row->alias_set_ids))) {
                $profile['aliases'][] = [
                    'target_stream_id' => $row->target_stream_id,
                    'aliases' => decode($row->aliases),
                ];
            }
        }
    }

    return $profile;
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
    $entries = array_map(fn ($entry) => array_intersect_key($entry, array_flip(['number', 'name', 'category', 'uhd', 'aliases'])), $cache['entries']);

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
                'managed' => (object) array_intersect_key($binding['managed'] ?? [], array_flip([
                    'title_custom', 'name_custom', 'channel', 'group_id', 'stream_id_custom', 'sort', 'logo_type',
                ])),
                'provider_labels' => $binding['provider_labels'] ?? null,
            ];
        }
        $history[$row->channel_number] = [
            'stream_id' => $row->stream_id, 'sid' => (string) $row->service_id,
            'name' => $row->source_name, 'missing' => $row->missing_since !== null, 'confirmed' => (object) $confirmed,
        ];
    }
    if (! $history) {
        throw new RuntimeException('No successful service identity baseline for this target.');
    }

    $holds = DB::table('plugin_guidelink_quarantines')->where($owner)
        ->orderBy('channel_id')->pluck('original_can_merge', 'channel_id')->all();

    return [
        'version' => 3, 'playlist_id' => $playlistId, 'epg_id' => $epgId, 'region' => $region,
        'source' => compact('metadata', 'entries'), 'history' => $history,
        'profile' => matchingProfile($plugin, $settings, $epgId),
        'held' => (object) $holds,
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
