<?php

namespace AppLocalPlugins\GuideLink\Tests\Feature\Persistence;

require_once dirname(__DIR__).'/PluginFeatureTestCase.php';

use App\Models\Channel;
use App\Models\Epg;
use App\Models\EpgChannel;
use App\Models\Playlist;
use App\Plugins\Support\PluginExecutionContext;
use AppLocalPlugins\GuideLink\Services\GuideMapService;
use AppLocalPlugins\GuideLink\Services\RunResultRepository;
use AppLocalPlugins\GuideLink\Services\ServiceIdentityObserver;
use AppLocalPlugins\GuideLink\Services\SourceCacheService;
use AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support\SkyServiceIds;
use AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support\SkyServiceIndex;
use AppLocalPlugins\GuideLink\Support\RunCancelled;
use AppLocalPlugins\GuideLink\Tests\Feature\PluginFeatureTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class ServiceIdentityTest extends PluginFeatureTestCase
{
    use RefreshDatabase;

    private const LOGO = 'https://d2n0069hmnqmmx.cloudfront.net/epgdata/1.0/newchanlogos/512/512/skychb';

    private const INDEX = 'http://epg:8855/guide/sky.services.json';

    private const DATE = '20261224152921 +0000';

    private function importedGuide(Epg $epg): array
    {
        $epg->forceFill(['url' => 'http://epg:8855/guide/sky.xml'])->saveQuietly();
        Storage::disk('local')->put($epg->file_path, '<tv date="'.self::DATE.'"></tv>');

        return [
            'version' => 1, 'region' => 7, 'bouquet' => 4101, 'xmltv_date' => self::DATE,
            'services' => [
                '407.uk' => ['service_id' => '3835', 'name' => 'SkySp F1 HD', 'source' => 'hawk'],
                '0407.uk' => ['service_id' => '9991', 'name' => 'Radio', 'source' => 'atlantis'],
            ],
        ];
    }

    public function test_matching_json_works_without_logo_and_preview_preserves_the_baseline(): void
    {
        Bus::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        [$apply, $playlist, $epg] = $this->setupSky();
        $index = $this->importedGuide($epg);
        EpgChannel::where('epg_id', $epg->id)->update(['icon' => null]);
        Http::fake([self::INDEX => Http::response($index)]);

        $run = $this->runGuideLinkAction('apply_sync_playlist', ['playlist_id' => $playlist->id], $apply);
        $this->assertTrue($run->success, $run->summary);
        $this->assertSame('sky.services.json', $run->data['service_identities']['identity_source']);
        $this->assertSame('3835', DB::table(ServiceIdentityObserver::TABLE)->sole()->service_id);

        $preview = new PluginExecutionContext($apply->plugin, $apply->run, 'test', true, null, $apply->user, []);
        EpgChannel::where('epg_id', $epg->id)->update(['icon' => self::LOGO.'3835.png', 'name' => 'SkySp DartsHD']);
        $run = $this->runGuideLinkAction('sync_playlist', ['playlist_id' => $playlist->id], $preview);
        $this->assertSame('logo', $run->data['service_identities']['identity_source']);
        $this->assertSame(['renamed' => 1], $run->data['service_identities']['changes']);
        $this->assertSame('SkySp F1 HD', DB::table(ServiceIdentityObserver::TABLE)->sole()->guide_name);
    }

    public function test_verified_sid_relabels_a_managed_feed_from_the_listing_and_preview_is_read_only(): void
    {
        Bus::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        [$apply, $playlist, $epg, $channel] = $this->setupSky();
        $payload = ['playlist_id' => $playlist->id];
        $channel->forceFill([
            'name' => 'UK: SKY SPORTS DARTS HD', 'title' => 'UK: SKY SPORTS DARTS HD',
            'name_custom' => null, 'title_custom' => null,
        ])->saveQuietly();
        $cache = new SourceCacheService;
        $config = $cache->config(['region' => '7', 'min_channels' => 1], []);
        $listing = fn (string $name) => $cache->writeLastGood($config, [
            ['number' => 407, 'name' => $name, 'category' => 'Sports', 'aliases' => []],
        ], ['channel_count' => 1]);
        $listing('Sky Sports Darts');
        EpgChannel::where('epg_id', $epg->id)->update(['name' => 'SkySp DartsHD']);
        $baseline = $this->runGuideLinkAction('apply_sync_playlist', $payload, $apply);
        $this->assertTrue($baseline->success, $baseline->summary);
        $this->assertSame('Sky Sports Darts', $channel->refresh()->title_custom);
        $before = DB::table(ServiceIdentityObserver::TABLE)->sole();
        $this->assertStringNotContainsString('UK: SKY SPORTS DARTS HD', $before->confirmed_streams);

        // The provider continues to call it Darts. Sky and the listing revert.
        $listing('Sky Sports F1');
        EpgChannel::where('epg_id', $epg->id)->update(['name' => 'SkySp F1 HD', 'icon' => null]);
        $index = $this->importedGuide($epg);
        Http::fake([self::INDEX => fn () => Http::response($index)]);
        $preview = new PluginExecutionContext($apply->plugin, $apply->run, 'test', true, null, $apply->user, []);
        $plan = $this->runGuideLinkAction('sync_playlist', $payload, $preview);
        $this->assertTrue($plan->success, $plan->summary);
        $this->assertSame('sky.services.json', $plan->data['service_identities']['identity_source']);
        $this->assertSame(1, $plan->data['totals']['matched']);
        $this->assertSame('Sky Sports Darts', $channel->refresh()->title_custom);
        $this->assertEquals($before, DB::table(ServiceIdentityObserver::TABLE)->sole());
        $this->assertDatabaseHas(RunResultRepository::TABLE, [
            'result_type' => 'sync_match', 'channel_id' => $channel->id, 'reason' => 'sky_sid:3835',
        ]);
        Http::assertSentCount(1);

        $sync = $this->runGuideLinkAction('apply_sync_playlist', $payload, $apply);
        $this->assertTrue($sync->success, $sync->summary);
        $this->assertSame('Sky Sports F1', $channel->refresh()->title_custom);
        $this->assertSame('Sky Sports F1', $channel->name_custom);
        $this->assertSame('407.uk', $channel->stream_id_custom);
        $again = $this->runGuideLinkAction('apply_sync_playlist', $payload, $apply);
        $this->assertSame(0, $again->data['totals']['channels_written']);
        $this->assertSame(1, $again->data['service_identities']['confirmed_streams']);
        Http::assertSentCount(3);
    }

    public function test_invalid_or_unavailable_index_uses_the_whole_logo_set_and_conflicts_do_not_advance_history(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        [$apply, $playlist, $epg] = $this->setupSky();
        $index = $this->importedGuide($epg);
        $guide = (new GuideMapService)->resolve(['guide_epg_id' => $epg->id], $apply);
        $sequence = Http::fakeSequence(self::INDEX);
        $sequence->pushStatus(404)->push('not json')->push(str_repeat(' ', 262145).json_encode($index))
            ->push(['xmltv_date' => '20261225152921 +0000'] + $index)
            ->push(['region' => 8] + $index)->push(['version' => 2] + $index)
            ->push(['services' => []] + $index)->pushFailedConnection();
        $conflict = $index;
        $conflict['services']['407.uk']['service_id'] = '8888';
        $sequence->push($conflict);
        $observe = fn () => $this->observe(
            $playlist, ['region' => '7'], $guide, [], [], [], $apply, new RunResultRepository,
        );
        for ($i = 0; $i < 8; $i++) {
            $result = $observe();
            $this->assertSame('logo', $result['identity_source']);
            $this->assertSame('recorded', $result['status']);
        }
        $before = DB::table(ServiceIdentityObserver::TABLE)->sole();
        $this->travel(1)->hour();
        $this->assertSame('conflict', $observe()['status']);
        $this->assertEquals($before, DB::table(ServiceIdentityObserver::TABLE)->sole());
        Http::assertSequencesAreEmpty();
    }

    public function test_companion_is_fetched_once_per_import_even_on_failure_and_never_for_unsafe_or_legacy_urls(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        [$apply, , $epg] = $this->setupSky();
        $index = $this->importedGuide($epg);
        $guide = (new GuideMapService)->resolve(['guide_epg_id' => $epg->id], $apply);
        $reader = new SkyServiceIndex;
        $url = $epg->url;
        Http::fakeSequence(self::INDEX)->push($index)->pushStatus(503);
        foreach ([$url.'?token=private', 'http://user:pass@epg/sky.xml', 'file:///sky.xml', 'http://epg/other.xml'] as $other) {
            $epg->forceFill(['url' => $other])->saveQuietly();
            $this->assertNull($reader->ids($guide, '7'));
        }
        $epg->forceFill(['url' => $url])->saveQuietly();
        Storage::disk('local')->put($epg->file_path, '<tv></tv>');
        $this->assertNull($reader->ids($guide, '7'));
        Http::assertNothingSent();
        $this->importedGuide($epg);
        $this->assertSame([407 => '3835'], $reader->ids($guide, '7'));
        $this->assertSame([407 => '3835'], $reader->ids($guide, '7'));
        Storage::disk('local')->put($epg->file_path, '<tv date="20261225152921 +0000"></tv>');
        $this->assertNull($reader->ids($guide, '7'));
        $this->assertNull($reader->ids($guide, '7'));
        Http::assertSentCount(2);
    }

    public function test_json_requires_unique_ids_and_the_complete_imported_tv_map(): void
    {
        $map = [306 => '306.uk', 857 => '857.uk'];
        $labels = [306 => 'Film', 857 => 'Sports'];
        $film = ['service_id' => '4014', 'name' => 'Film'];
        $sports = ['service_id' => '7202', 'name' => 'Sports'];
        $services = ['306.uk' => $film, '857.uk' => $sports];
        $this->assertSame([306 => '4014', 857 => '7202'], SkyServiceIds::fromIndex($services, $map, $labels));
        foreach ([
            ['306.uk' => $film], $services + ['858.uk' => ['service_id' => '7201', 'name' => 'UHD']],
            ['857.uk' => ['service_id' => '4014'] + $sports] + $services,
            ['306.uk' => ['service_id' => '0'] + $film] + $services,
            ['306.uk' => null] + $services,
            ['306.uk' => ['name' => 'Old label'] + $film] + $services,
        ] as $invalid) {
            $this->assertNull(SkyServiceIds::fromIndex($invalid, $map, $labels));
        }
    }

    public function test_only_unambiguous_numbered_sky_icons_are_recognised(): void
    {
        $icons = [
            306 => self::LOGO.'4014.png?size=512',
            310 => self::LOGO.'4016.png',
            311 => self::LOGO.'4016.png',
            312 => self::LOGO.'4017.png/other',
            313 => 'https://example.org/skychb4018.png',
            314 => self::LOGO.'4019.png',
            315 => self::LOGO.'0.png',
            857 => str_replace('512/512', '0/0', self::LOGO).'7202.png',
        ];
        $map = [];
        foreach ($icons as $number => $icon) {
            $map[$number] = $number.'.uk';
        }
        $map[314] = '0314.uk';
        $this->assertSame([306 => '4014', 857 => '7202'], SkyServiceIds::extract($map, $icons));
    }

    public function test_sync_reports_a_rename_against_the_last_apply_without_changing_the_match(): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        Storage::fake('local');
        [$apply, $playlist, $epg, $channel] = $this->setupSky();
        $preview = new PluginExecutionContext($apply->plugin, $apply->run, 'test', true, null, $apply->user, []);
        $payload = ['playlist_id' => $playlist->id];
        $first = $this->runGuideLinkAction('sync_playlist', $payload, $preview);
        $this->assertTrue($first->success, $first->summary);
        $this->assertTrue($first->data['service_identities']['initial']);
        $this->assertDatabaseCount(ServiceIdentityObserver::TABLE, 0);

        $baseline = $this->runGuideLinkAction('apply_sync_playlist', $payload, $apply);
        $this->assertTrue($baseline->success, $baseline->summary);
        $this->assertSame('recorded', $baseline->data['service_identities']['status']);
        $this->assertSame(1, $baseline->data['service_identities']['confirmed_streams']);
        $before = DB::table(ServiceIdentityObserver::TABLE)->sole();
        $this->assertSame('3835', $before->service_id);
        $this->assertSame('407.uk', $before->stream_id);
        $this->assertSame('Sky Sports F1', $before->source_name);
        $this->assertStringNotContainsString('private-id', $before->confirmed_streams);
        $managed = json_decode($before->confirmed_streams, true)[$channel->id]['managed'];
        $this->assertSame('407.uk', $managed['stream_id_custom']);
        $this->assertArrayNotHasKey('sort', $managed);

        $channelBefore = $channel->refresh()->getAttributes();
        EpgChannel::where('epg_id', $epg->id)->update(['name' => 'SkySp DartsHD']);
        $this->travel(1)->day();
        $next = $this->runGuideLinkAction('sync_playlist', $payload, $preview);
        $this->assertTrue($next->success, $next->summary);
        $this->assertSame(['renamed' => 1], $next->data['service_identities']['changes']);
        $this->assertSame(1, $next->data['totals']['matched']);
        $this->assertEquals($before, DB::table(ServiceIdentityObserver::TABLE)->sole());
        $this->assertSame($channelBefore, $channel->refresh()->getAttributes());
        $row = DB::table(RunResultRepository::TABLE)->where('result_type', 'service_identity')->sole();
        $details = json_decode($row->details, true);
        $this->assertSame('SkySp F1 HD', $details['before']['guide_name']);
        $this->assertSame('SkySp DartsHD', $details['after']['guide_name']);
        $this->assertSame(['same_service' => 1], $details['previous_streams']);
        $this->assertArrayNotHasKey('confirmed_streams', $details['before']);

        $saved = $this->runGuideLinkAction('apply_sync_playlist', $payload, $apply);
        $this->assertSame(['renamed' => 1], $saved->data['service_identities']['changes']);
        $after = DB::table(ServiceIdentityObserver::TABLE)->sole();
        $this->assertSame($before->created_at, $after->created_at);
        $this->assertSame($before->confirmed_streams, $after->confirmed_streams);
        $this->assertNotSame($before->last_seen_at, $after->last_seen_at);
        $repeat = $this->runGuideLinkAction('sync_playlist', $payload, $preview);
        $this->assertSame([], $repeat->data['service_identities']['changes']);
        Http::assertNothingSent();
    }

    public function test_guide_observations_preserve_non_alphabetic_names_and_do_not_add_matching_aliases(): void
    {
        [$context] = $this->context();
        $id = $this->guideEpgId($context);
        EpgChannel::where('epg_id', $id)->update([
            'channel_id' => '205.uk', 'name' => '5+1', 'display_name' => '205', 'icon' => self::LOGO.'1839.png',
        ]);
        $maps = new GuideMapService;
        $first = $maps->resolve(['guide_epg_id' => $id], $context);
        $this->assertSame('5+1', $first['labels'][205]);
        $this->assertArrayNotHasKey(205, $first['aliases']);
        DB::table('epg_channels')->where('epg_id', $id)->update(['icon' => self::LOGO.'7777.png']);
        $next = $maps->resolve(['guide_epg_id' => $id], $context);
        $this->assertSame(self::LOGO.'7777.png', $next['icons'][205]);
    }

    public function test_moves_replacements_absences_and_returns_are_distinct_and_idempotent(): void
    {
        [$context, $playlist] = $this->context(true, false);
        $epg = $this->guideEpgId($context);
        $observe = fn (array $slots, string $region = '7') => $this->record($context, $playlist, $epg, $slots, $region);
        $initial = [306 => '4014', 407 => '3835', 768 => '1011', 857 => '7202'];
        $this->assertTrue($observe($initial)['initial']);
        $this->assertDatabaseCount(ServiceIdentityObserver::TABLE, 4);
        $this->assertSame([], $observe($initial)['changes']);
        $before = DB::table(ServiceIdentityObserver::TABLE)->orderBy('id')->get();
        $this->travel(1)->day();
        $this->assertSame('incomplete', $observe([306 => '4014', 407 => '3835', 857 => '3835'])['status']);
        $this->assertSame('unavailable', $observe([306 => 'invalid'])['status']);
        $this->assertEquals($before, DB::table(ServiceIdentityObserver::TABLE)->orderBy('id')->get());

        $new = [307 => '4014', 407 => '7000', 857 => '7202'];
        $this->assertEquals(['moved' => 1, 'replaced' => 1, 'missing' => 1], $observe($new)['changes']);
        $this->assertSame(2, DB::table(ServiceIdentityObserver::TABLE)->whereNotNull('missing_since')->count());
        $this->assertSame([], $observe($new)['changes']);
        $this->assertSame(['returned' => 1], $observe($new + [768 => '1011'])['changes']);
        $this->assertSame(5, DB::table(ServiceIdentityObserver::TABLE)->count());
        $this->assertTrue($observe($initial, '8')['initial']);
        $this->assertSame(9, DB::table(ServiceIdentityObserver::TABLE)->count());
        $this->assertSame([], $observe($new + [768 => '1011'])['changes']);

        $other = Playlist::factory()->for($context->user)->createQuietly();
        $this->assertTrue($this->record($context, $other, $epg, $initial)['initial']);
        $this->assertTrue($this->record($context, $playlist, $this->guideEpgId($context), $initial)['initial']);
    }

    public function test_a_failed_observation_or_cancellation_rolls_back_the_baseline(): void
    {
        [$context, $playlist] = $this->context(true, false);
        $epg = $this->guideEpgId($context);
        $this->record($context, $playlist, $epg, [306 => '4014']);
        $before = DB::table(ServiceIdentityObserver::TABLE)->sole();
        foreach ([false, true] as $cancel) {
            $sink = new class($cancel) extends RunResultRepository
            {
                public function __construct(private bool $cancel) {}

                public function replaceRows(PluginExecutionContext $context, int $playlistId, array $rows, string $resultType): array
                {
                    throw $this->cancel ? new RunCancelled : new \RuntimeException('sensitive details');
                }
            };
            try {
                $result = $this->record($context, $playlist, $epg, [307 => '4014'], results: $sink);
                $this->assertFalse($cancel);
                $this->assertSame('failed', $result['status']);
                $this->assertStringNotContainsString('sensitive details', $context->run->logs()->get()->toJson());
            } catch (RunCancelled) {
                $this->assertTrue($cancel);
            }
            $this->assertEquals($before, DB::table(ServiceIdentityObserver::TABLE)->sole());
        }
    }

    public function test_native_playlist_source_and_older_runs_cannot_replace_the_baseline(): void
    {
        [$context, $playlist] = $this->context(true, false);
        $epg = $this->guideEpgId($context);
        $result = $this->observe($playlist, ['source_mode' => 'native_playlist'],
            [], [], [], [], $context, new RunResultRepository);
        $this->assertSame('unsupported', $result['status']);
        $importing = $this->observe($playlist, [],
            ['importing' => true], [], [], [], $context, new RunResultRepository);
        $this->assertSame('importing', $importing['status']);
        $this->assertDatabaseCount(ServiceIdentityObserver::TABLE, 0);
        $this->record($context, $playlist, $epg, [306 => '4014']);
        DB::table(ServiceIdentityObserver::TABLE)->update(['last_run_id' => $context->run->id + 1]);
        $this->assertSame('superseded', $this->record($context, $playlist, $epg, [307 => '4014'])['status']);
        $this->assertSame(306, DB::table(ServiceIdentityObserver::TABLE)->sole()->channel_number);
    }

    public function test_listing_changes_explain_provider_reuse_edits_and_conflicts_without_approving_any_feed(): void
    {
        [$context, $playlist] = $this->context(true, false);
        $guide = [
            'epg' => ['id' => $this->guideEpgId($context)], 'map' => [302 => '302.uk'],
            'labels' => [302 => 'Sky Christmas HD'], 'icons' => [302 => self::LOGO.'4020.png'],
        ];
        $match = [
            'channel_uuid' => null, 'decision' => 'fingerprint', 'source_number' => 302,
            'source_stream_id' => '302.uk', '_decision_state' => ['source_id' => 'original'],
        ];
        $matches = $writes = [];
        foreach ([1, 2, 3] as $id) {
            $matches[$id] = ['channel_id' => $id] + $match;
            $writes[] = ['channel_id' => $id, 'native_changes' => ['title_custom' => 'Sky Cinema Christmas']];
        }
        $observe = fn (string $name, array $rows, array $plan) => $this->observe(
            $playlist, ['region' => '7'], $guide, [['number' => 302, 'name' => $name]],
            $rows, $plan, $context, new RunResultRepository,
        );
        $this->assertSame(3, $observe('Sky Cinema Christmas', $matches, $writes)['confirmed_streams']);
        $matches[1]['decision'] = 'needs_review';
        $matches[1]['exclusion_reason'] = 'provider_conflict';
        $matches[1]['_decision_state']['title_custom'] = 'Sky Cinema Christmas';
        $matches[2]['_decision_state']['source_id'] = 'reused';
        $matches[3]['_decision_state']['title_custom'] = 'Other label';
        $next = $observe('Sky Cinema Select', $matches, []);
        $this->assertSame(['listing_changed' => 1], $next['changes']);
        $this->assertSame(2, $next['confirmed_streams']);
        $event = DB::table(RunResultRepository::TABLE)->where('result_type', 'service_identity')->sole();
        $details = json_decode($event->details, true);
        $this->assertEquals(['needs_review' => 1, 'provider_key_changed' => 1, 'same_service' => 1], $details['previous_streams']);
        $this->assertSame(['provider_conflict' => 1], $details['review_reasons']);
        $this->assertSame(1, $details['streams_with_changed_metadata']);
        $bindings = json_decode(DB::table(ServiceIdentityObserver::TABLE)->sole()->confirmed_streams, true);
        $this->assertArrayNotHasKey(1, $bindings);
        $this->assertSame([], $bindings[2]['managed']);
    }

    private function observe(
        Playlist $playlist, array $payload, array $guide, array $entries, array $matches, array $writes,
        PluginExecutionContext $context, RunResultRepository $results,
    ): array {
        $observer = new ServiceIdentityObserver;
        $snapshot = $observer->prepare($playlist, $payload, $guide, $entries, $context);

        return $observer->observe($snapshot, $matches, $writes, $context, $results);
    }

    private function record(
        PluginExecutionContext $context, Playlist $playlist, int $epg, array $slots,
        string $region = '7', ?RunResultRepository $results = null,
    ): array {
        $guide = ['epg' => ['id' => $epg]];
        foreach ($slots as $number => $sid) {
            $guide['map'][$number] = $number.'.uk';
            $guide['labels'][$number] = 'Service '.$sid;
            $guide['icons'][$number] = self::LOGO.$sid.'.png';
        }

        return $this->observe($playlist, ['region' => $region], $guide, [], [], [],
            $context, $results ?? new RunResultRepository);
    }

    private function setupSky(): array
    {
        [$apply, $playlist] = $this->context(applyPluginSchema: true, dryRun: false);
        $epg = Epg::factory()->for($apply->user)->createQuietly();
        EpgChannel::factory()->createQuietly([
            'epg_id' => $epg->id, 'user_id' => $apply->user->id, 'channel_id' => '407.uk',
            'display_name' => '407', 'name' => 'SkySp F1 HD', 'icon' => self::LOGO.'3835.png',
        ]);
        $settings = ['guide_epg_id' => $epg->id, 'source_mode' => 'scraper_cache', 'region' => '7', 'min_channels' => 1];
        $this->assignProfile($apply, $playlist, $settings);
        $cache = new SourceCacheService;
        $cache->writeLastGood($cache->config($settings, []), [
            ['number' => 407, 'name' => 'Sky Sports F1', 'category' => 'Sports', 'aliases' => []],
        ], ['channel_count' => 1]);
        $channel = Channel::factory()->createQuietly([
            'playlist_id' => $playlist->id, 'user_id' => $apply->user->id, 'group_id' => null,
            'name' => 'Sky Sports F1', 'title' => 'Sky Sports F1', 'stream_id' => 'private-id',
            'stream_id_custom' => null, 'enabled' => true, 'can_merge' => true,
            'last_scrubber_live' => true, 'is_vod' => false,
        ]);

        return [$apply, $playlist, $epg, $channel];
    }
}
