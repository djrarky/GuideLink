<?php

namespace AppLocalPlugins\GuideLink\Tests\Feature\Actions;

require_once dirname(__DIR__).'/PluginFeatureTestCase.php';

use App\Enums\ChannelLogoType;
use App\Jobs\MergeChannels;
use App\Jobs\ProbeChannelStreamsChunk;
use App\Jobs\ProcessM3uImportChunk;
use App\Jobs\ProcessM3uImportComplete;
use App\Listeners\SyncListener;
use App\Models\Channel;
use App\Models\ChannelFailover;
use App\Models\EpgChannel;
use App\Models\EpgMap;
use App\Models\Group;
use App\Models\Job;
use App\Models\Playlist;
use App\Plugins\Support\PluginActionResult;
use App\Plugins\Support\PluginExecutionContext;
use App\Services\LogoService;
use App\Settings\GeneralSettings;
use AppLocalPlugins\GuideLink\Services\ChannelQuarantineService;
use AppLocalPlugins\GuideLink\Services\ChannelRepository;
use AppLocalPlugins\GuideLink\Services\ProfileRepository;
use AppLocalPlugins\GuideLink\Services\RunResultRepository;
use AppLocalPlugins\GuideLink\Services\SourceCacheService;
use AppLocalPlugins\GuideLink\Support\ChannelAttributes;
use AppLocalPlugins\GuideLink\Tests\Feature\PluginFeatureTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

class SyncStabilityTest extends PluginFeatureTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Http::preventStrayRequests();
        Storage::fake('local');
    }

    public function test_managed_groups_survive_native_import_cleanup_and_repeated_sync(): void
    {
        [$context, $playlist] = $this->configured();
        $channel = $this->channel($playlist);
        $backup = $this->channel($playlist, ['enabled' => false]);
        $first = $this->sync($context, $playlist);
        $groupId = $channel->refresh()->group_id;
        $this->assertTrue((bool) Group::findOrFail($groupId)->custom);
        $this->assertSame($groupId, $backup->refresh()->group_id);
        $this->assertFalse($backup->enabled);
        $this->assertSame(2, $first->data['writes']['channels_written']);
        $this->assertSame(1, $first->data['matching']['total_enabled_live_channels']);
        $this->assertSame(2, $first->data['matching']['total_live_channels']);

        // Exercise the host cleanup that removed v0.1.0's groups after every import.
        Channel::where('playlist_id', $playlist->id)->update(['import_batch_no' => 'next-import']);
        $cleanup = new ProcessM3uImportComplete(
            $context->user->id, $playlist->id, 'next-import', now(), runningVodImport: false,
        );
        $cleanup->invalidateImport = false;
        $cleanup->handle(app(GeneralSettings::class));
        $this->assertNotNull(Group::find($groupId));
        $this->assertSame($groupId, $channel->refresh()->group_id);
        $this->assertFalse($backup->refresh()->enabled);

        // The fake bus cannot complete the native merge queued by import cleanup.
        $this->assertTrue($this->sync($context, $playlist)->data['skipped']);
        $playlist->syncRuns()->where('status', 'running')->sole()->update(['status' => 'completed', 'finished_at' => now()]);
        $again = $this->sync($context, $playlist);
        $this->assertSame(0, $again->data['writes']['channels_written']);
        $this->assertSame(0, $again->data['writes']['groups_created']);
        $this->assertSame(0, $again->data['writes']['groups_updated']);
        $this->assertSame($groupId, $backup->refresh()->group_id);
    }

    public function test_matching_reads_omit_failovers_while_availability_retains_failover_details(): void
    {
        [$context, $playlist] = $this->configured();
        $primary = $this->channel($playlist);
        $backup = $this->channel($playlist, ['enabled' => false]);
        ChannelFailover::create(['user_id' => $context->user->id, 'channel_id' => $primary->id, 'channel_failover_id' => $backup->id]);

        DB::enableQueryLog();
        try {
            (new ChannelRepository)->liveChannels($playlist, true, includeFailovers: false);
            $failoverQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'channel_failovers'));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertSame([], $failoverQueries);

        $repository = new ChannelRepository;
        $channels = $repository->liveChannels($playlist, true);
        $master = $channels->find($primary->id);
        $this->assertTrue($master->relationLoaded('group'));
        $this->assertTrue($master->relationLoaded('failovers'));
        $this->assertSame(['total' => 1, 'enabled' => 0, 'enabled_ids' => [], 'enabled_titles' => []], $repository->failoverSummary($master));
    }

    public function test_projected_reads_keep_identity_write_guards_and_failover_names_without_large_metadata(): void
    {
        [$context, $playlist] = $this->configured();
        $group = $this->group($playlist, 'Original group');
        $group->delete();
        $primary = $this->channel($playlist, [
            'group_id' => $group->id, 'group_internal' => 'Provider group',
            'name_custom' => 'Custom name', 'title_custom' => 'Custom title',
            'stream_id_custom' => 'custom.id', 'sort' => 12.5, 'can_merge' => false,
            'stream_stats' => ['large' => str_repeat('x', 10000)],
        ]);
        $backup = $this->channel($playlist, ['title_custom' => 'Backup title', 'enabled' => true]);
        ChannelFailover::create(['user_id' => $context->user->id, 'channel_id' => $primary->id, 'channel_failover_id' => $backup->id, 'metadata' => ['large' => str_repeat('x', 10000)]]);
        $legacy = $this->channel($playlist, ['group_id' => null, 'group_internal' => null, 'group' => 'Legacy group']);
        $repository = new ChannelRepository;
        $projected = $repository->liveChannels($playlist, true);
        foreach ([$primary, $legacy] as $original) {
            $full = Channel::with(['group' => fn ($query) => $query->withTrashed(), 'failovers.channelFailover'])->findOrFail($original->id);
            $read = $projected->find($original->id);
            $this->assertEquals(ChannelAttributes::decisionState($full), ChannelAttributes::decisionState($read));
            $this->assertEquals(ChannelAttributes::nativeMetadata($full), ChannelAttributes::nativeMetadata($read));
            $this->assertSame(ChannelAttributes::reportRow($playlist, $full), ChannelAttributes::reportRow($playlist, $read));
            $this->assertSame($repository->failoverSummary($full), $repository->failoverSummary($read));
            $this->assertArrayNotHasKey('stream_stats', $read->getAttributes());
            $this->assertArrayNotHasKey('url', $read->getAttributes());
        }
        $read = $projected->find($primary->id);
        $this->assertSame(['Backup title'], $repository->failoverSummary($read)['enabled_titles']);
        $this->assertArrayNotHasKey('metadata', $read->failovers->first()->getAttributes());
        $this->assertArrayNotHasKey('url', $read->failovers->first()->channelFailover->getAttributes());
        $this->assertSame('Legacy group', ChannelAttributes::groupName($projected->find($legacy->id)));
    }

    public function test_checks_compare_completed_syncs_without_writing_a_baseline_or_rebuilding_links(): void
    {
        [$context, $playlist] = $this->configured();
        $primary = $this->channel($playlist, ['last_scrubber_live' => true]);
        $backup = $this->channel($playlist, ['enabled' => false, 'last_scrubber_live' => true]);
        $snapshots = DB::table(RunResultRepository::TABLE)->where('result_type', 'failover_snapshot');
        $this->sync($this->previewContext($context), $playlist);
        $this->assertSame(0, $snapshots->count());
        $this->sync($context, $playlist);
        $this->assertSame(1, $snapshots->count());
        $first = $context->run->id;
        $this->assertTrue($primary->refresh()->enabled);
        $this->assertFalse($backup->refresh()->enabled);
        $this->assertStringNotContainsString('BBC One', $snapshots->value('details'));

        $check = function () use ($context, $playlist): array {
            $run = $context->plugin->runs()->create([
                'action' => 'availability_report', 'dry_run' => true, 'status' => 'running',
                'invocation_type' => 'action', 'trigger' => 'test',
            ]);
            $report = new PluginExecutionContext($context->plugin, $run, 'test', true, null, $context->user, []);
            $result = $this->runGuideLinkAction('availability_report', ['playlist_id' => $playlist->id], $report);
            $this->assertTrue($result->success, $result->summary);
            $this->assertSame(['availability' => 2, 'source_coverage' => 1], $result->data['run_results']['by_type']);

            return $result->data['failover'];
        };
        $this->assertSame([], $check()['baseline_runs']);
        $context->run->update(['status' => 'completed']);
        $this->assertSame(1, $check()['hidden_attachments']);
        ChannelFailover::where('channel_id', $primary->id)->delete();
        $this->assertSame(1, $check()['lost_last_backup']);
        $this->assertDatabaseHas(RunResultRepository::TABLE, [
            'result_type' => 'availability', 'channel_id' => $primary->id, 'reason' => 'lost_last_backup',
        ]);
        $this->assertDatabaseCount('channel_failovers', 0);
        $this->assertSame(1, $snapshots->count());

        // A promotion still identifies the original group. Reusing its slot does not.
        $primary->updateQuietly(['enabled' => false]);
        $backup->updateQuietly(['enabled' => true]);
        $this->assertSame(1, $check()['lost_last_backup']);
        $backup->updateQuietly(['stream_id_custom' => 'different']);
        $this->assertSame(0, $check()['lost_last_backup']);
        $backup->updateQuietly(['stream_id_custom' => 'bbc.one', 'enabled' => false]);
        $primary->updateQuietly(['enabled' => true]);

        // A loss during an apply remains visible until a second clean sync.
        $backup->updateQuietly([
            'title' => 'Other service', 'name' => 'Other service', 'title_custom' => null,
            'name_custom' => null, 'stream_id_custom' => null, 'channel' => null,
        ]);
        foreach (['failed', 'completed', 'completed'] as $index => $status) {
            $run = $context->plugin->runs()->create([
                'action' => 'apply_sync_playlist', 'dry_run' => false, 'status' => 'running',
                'invocation_type' => 'action', 'trigger' => 'test',
            ]);
            $this->sync(new PluginExecutionContext($context->plugin, $run, 'test', false, null, $context->user, []), $playlist);
            $run->update(['status' => $status]);
            $comparison = $check();
            $this->assertSame($index === 2 ? 0 : 1, $comparison['lost_last_backup'], json_encode($comparison));
            if ($index === 0) {
                $this->assertSame([$first], $comparison['baseline_runs']);
            }
        }
        $this->settings(['region' => 'different']);
        $this->assertSame([], $check()['baseline_runs']);
    }

    public function test_check_channels_reports_saved_health_and_age_once_per_stream_with_sparse_results(): void
    {
        $this->freezeTime();
        [$context, $playlist] = $this->configured(['stream_probe_max_age_days' => 30]);
        $primary = $this->channel($playlist, ['last_scrubber_live' => true, 'stream_stats_probed_at' => now()->subDays(30)]);
        $second = $this->channel($playlist, ['last_scrubber_live' => false, 'stream_stats_probed_at' => now()->subDays(31)]);
        $solo = $this->channel($playlist, ['last_scrubber_live' => true, 'stream_stats_probed_at' => now()]);
        $failed = $this->channel($playlist, ['enabled' => false, 'last_scrubber_live' => false, 'stream_stats_probed_at' => now()->subDays(40)]);
        $unchecked = $this->channel($playlist, ['enabled' => false, 'last_scrubber_live' => null, 'stream_stats_probed_at' => null]);
        $hidden = $this->channel($playlist, ['enabled' => false, 'last_scrubber_live' => true, 'stream_stats_probed_at' => now()]);
        foreach ([[$primary, $failed], [$primary, $unchecked], [$primary, $hidden], [$second, $failed]] as [$owner, $backup]) {
            ChannelFailover::create(['user_id' => $context->user->id, 'channel_id' => $owner->id, 'channel_failover_id' => $backup->id]);
        }
        $report = $this->runGuideLinkAction('availability_report', ['playlist_id' => $playlist->id], $this->previewContext($context));
        $this->assertTrue($report->success, $report->summary);
        $stats = $report->data['failover'];
        foreach ([
            'primaries' => 3, 'without_backup' => 1, 'one_backup' => 1, 'multiple_backups' => 1,
            'uncompared_without_backup' => 1, 'lost_last_backup' => 0, 'hidden_attachments' => 4,
            'distinct_backups' => 3, 'failed_backups' => 1, 'unchecked_backups' => 1, 'failed_primaries' => 1,
            'all_backups_failed' => 1, 'distinct_streams' => 6, 'stale_measurements' => 2, 'stale_backups' => 1,
            'stale_primaries' => 1, 'missing_measurements' => 1,
        ] as $key => $expected) {
            $this->assertSame($expected, $stats[$key], $key);
        }
        $this->assertSame(0, $report->data['availability']['unexplained_disabled_no_fallback']);
        $rows = DB::table(RunResultRepository::TABLE)->where('result_type', 'availability')->pluck('details', 'channel_id');
        $this->assertCount(6, $rows);
        $details = json_decode($rows[$primary->id], true);
        $this->assertSame([$failed->id], $details['failed_backups']);
        $this->assertSame([$failed->id], $details['stale_measurements']);
        $this->assertSame([$unchecked->id], $details['unchecked_backups']);
        $this->assertSame([$unchecked->id], $details['missing_measurements']);
        $this->assertSame('no_backup', json_decode($rows[$solo->id], true)['recommendation']);
        $this->assertArrayNotHasKey('recommendation', json_decode($rows[$hidden->id], true));
        $this->assertStringNotContainsString('stream_stats', $rows[$primary->id]);
        $this->assertDatabaseCount('channel_failovers', 4);
        $this->assertFalse($failed->refresh()->enabled);
        $this->settings(['stream_probe_max_age_days' => 0]);
        $again = $this->runGuideLinkAction('availability_report', ['playlist_id' => $playlist->id], $this->previewContext($context));
        $this->assertSame(0, $again->data['failover']['stale_measurements']);
        Bus::assertNotDispatched(ProbeChannelStreamsChunk::class);
        Http::assertNothingSent();
    }

    public function test_upgrade_restores_legacy_groups_and_repairs_disabled_backups_without_enabling_them(): void
    {
        [$context, $playlist] = $this->configured();
        $legacy = $this->group($playlist, 'Entertainment', ['custom' => false, 'sort_order' => 1]);
        $older = $this->group($playlist, 'Entertainment', ['custom' => false, 'sort_order' => 2]);
        $primary = $this->channel($playlist, ['group_id' => $legacy->id]);
        $backup = $this->channel($playlist, ['group_id' => $older->id, 'enabled' => false, 'can_merge' => false]);
        $legacy->delete();
        $older->delete();
        $before = $backup->refresh()->getAttributes();

        $preview = $this->sync($this->previewContext($context), $playlist);
        $this->assertSame(1, $preview->data['writes']['groups_to_update']);
        $this->assertTrue($legacy->refresh()->trashed());
        $this->assertSame($before, $backup->refresh()->getAttributes());

        $result = $this->sync($context, $playlist);
        $this->assertSame(0, $result->data['writes']['groups_created']);
        $this->assertFalse($legacy->refresh()->trashed());
        $this->assertTrue((bool) $legacy->custom);
        $this->assertSame($legacy->id, $primary->refresh()->group_id);
        $this->assertSame($legacy->id, $backup->refresh()->group_id);
        $this->assertFalse($backup->enabled);
        $this->assertTrue((bool) $backup->can_merge);
        $this->assertTrue($older->refresh()->trashed());
        $this->assertSame(0, $this->sync($context, $playlist)->data['writes']['channels_written']);
    }

    public function test_provider_groups_are_not_adopted_even_when_their_names_match_a_category(): void
    {
        [$context, $playlist] = $this->configured();
        $provider = $this->group($playlist, 'Entertainment', ['import_batch_no' => 'provider', 'source_group_id' => 55]);
        $prefixed = $this->group($playlist, 'UK| Entertainment ᴴᴰ');
        $merged = $this->group($playlist, 'Entertainment', ['is_merged' => true]);
        $deleted = $this->group($playlist, 'Entertainment', ['custom' => true]);
        $deleted->delete();
        $channel = $this->channel($playlist, ['group_id' => $provider->id]);
        $before = $provider->getAttributes();
        $this->sync($context, $playlist);
        $this->assertNotSame($provider->id, $channel->refresh()->group_id);
        $this->assertSame($before, $provider->refresh()->getAttributes());
        $this->assertTrue((bool) Group::findOrFail($channel->group_id)->custom);
        $this->assertFalse((bool) $prefixed->refresh()->custom);
        $this->assertFalse((bool) $merged->refresh()->custom);
        $this->assertTrue($deleted->refresh()->trashed());
    }

    public function test_quarantine_covers_scope_exclusions_and_unmatched_managed_channels_but_preserves_explicit_exceptions(): void
    {
        [$context, $playlist] = $this->configured([
            'disable_other_groups' => true, 'include_group_prefixes' => ['UK|'],
            'exclude_group_regex' => ['Blocked'], 'preserve_groups' => ['Private'],
            'preserve_channel_title_regex' => ['Keep this'],
        ]);
        $matched = $this->channel($playlist);
        $excluded = [];
        foreach ([
            ['UK| 24/7', 'Some show'], ['UK| GENERAL', 'SERIES 123'],
            ['UK| GENERAL', '##### A heading #####'], ['US| GENERAL', 'Foreign channel'],
            ['UK| Blocked', 'Blocked channel'], ['Entertainment', 'Zebra Boutique'],
        ] as [$group, $title]) {
            $excluded[] = $this->channel($playlist, [
                'group_id' => $this->group($playlist, $group)->id, 'title' => $title, 'name' => $title,
            ]);
        }
        $preserved = [
            $this->channel($playlist, ['group_id' => $this->group($playlist, 'Private')->id, 'title' => 'Private show']),
            $this->channel($playlist, ['group_id' => $this->group($playlist, 'US| Blocked')->id, 'title' => 'Keep this']),
        ];
        $before = array_map(fn (Channel $channel): array => $channel->refresh()->getAttributes(), $preserved);
        $preview = $this->sync($this->previewContext($context), $playlist);
        $this->assertSame(6, $preview->data['quarantine']['to_disable']);
        $this->assertDatabaseCount(ChannelQuarantineService::TABLE, 0);
        foreach ($excluded as $channel) {
            $this->assertTrue($channel->refresh()->enabled);
        }
        $details = DB::table(RunResultRepository::TABLE)->where('channel_id', $excluded[0]->id)->value('details');
        $this->assertSame('quarantine', json_decode($details, true)['quarantine_plan']['action']);

        $result = $this->sync($context, $playlist);
        $this->assertSame(6, $result->data['writes']['unmanaged_channels_disabled']);
        foreach ($excluded as $channel) {
            $this->assertFalse($channel->refresh()->enabled);
            $this->assertFalse((bool) $channel->can_merge);
        }
        $this->assertTrue($matched->refresh()->enabled);
        $this->assertSame($before, array_map(fn (Channel $channel): array => $channel->refresh()->getAttributes(), $preserved));
        $again = $this->sync($context, $playlist);
        $this->assertSame(0, $again->data['quarantine']['planned']);
        $this->assertSame(0, $again->data['writes']['channels_written']);
        $this->assertSame(0, $again->data['writes']['unmanaged_channels_disabled']);
    }

    public function test_quarantine_blocks_native_merge_recovery_and_restores_the_original_merge_preference(): void
    {
        [$context, $playlist] = $this->configured(['disable_other_groups' => true]);
        $primary = $this->channel($playlist, ['name' => 'Zebra Boutique', 'title' => 'Zebra Boutique', 'stream_id' => 'unmatched']);
        $backup = $this->channel($playlist, ['name' => 'Zebra Boutique', 'title' => 'Zebra Boutique', 'stream_id' => 'unmatched', 'enabled' => false, 'can_merge' => false]);
        ChannelFailover::create(['user_id' => $context->user->id, 'channel_id' => $primary->id, 'channel_failover_id' => $backup->id]);
        $this->sync($context, $playlist);
        (new MergeChannels(
            $context->user, collect(), $playlist->id, forceCompleteRemerge: true,
            deactivateFailoverChannels: true, scrubberAwareMasterSelection: true,
        ))->handle();
        $this->assertFalse($primary->refresh()->enabled);
        $this->assertFalse($backup->refresh()->enabled);

        $this->settings(['disable_other_groups' => false]);
        $this->sync($context, $playlist);
        $this->assertTrue((bool) $primary->refresh()->can_merge);
        $this->assertFalse($primary->enabled);
        $this->assertFalse((bool) $backup->refresh()->can_merge);
        $this->assertFalse($backup->enabled);
        $this->assertDatabaseCount(ChannelQuarantineService::TABLE, 0);
    }

    public function test_quarantined_channel_recovers_when_it_matches_later_even_after_manual_disable(): void
    {
        [$context, $playlist] = $this->configured(['disable_other_groups' => true]);
        $channel = $this->channel($playlist, ['name' => 'Zebra Boutique', 'title' => 'Zebra Boutique', 'can_merge' => false]);
        $this->sync($context, $playlist);
        $this->assertFalse((bool) $channel->refresh()->can_merge);
        $channel->forceFill(['title' => 'BBC One', 'name' => 'BBC One'])->saveQuietly();
        $this->sync($context, $playlist);
        $this->assertTrue((bool) $channel->refresh()->can_merge);
        $this->assertTrue($channel->enabled);
        $this->assertSame('bbc.one', $channel->stream_id_custom);
        $this->assertDatabaseCount(ChannelQuarantineService::TABLE, 0);
    }

    public function test_disabled_matches_recover_to_one_primary_and_native_backups_without_repeat_writes(): void
    {
        [$context, $playlist] = $this->configured();
        $primary = $this->channel($playlist, ['enabled' => false, 'can_merge' => false, 'last_scrubber_live' => true]);
        $backup = $this->channel($playlist, ['enabled' => false, 'can_merge' => false, 'last_scrubber_live' => true]);
        $dead = $this->channel($playlist, ['enabled' => true, 'last_scrubber_live' => false]);
        $before = $primary->getAttributes();
        $preview = $this->sync($this->previewContext($context), $playlist);
        $this->assertSame(3, $preview->data['matched_recovery']['candidates']);
        $this->assertSame($before, $primary->refresh()->getAttributes());
        $this->assertDatabaseCount('channel_failovers', 0);

        $result = $this->sync($context, $playlist);
        $this->assertTrue($primary->refresh()->enabled);
        $this->assertTrue((bool) $primary->can_merge);
        $this->assertFalse($backup->refresh()->enabled);
        $this->assertTrue((bool) $backup->can_merge);
        $this->assertFalse($dead->refresh()->enabled);
        $this->assertSame(1, $result->data['matched_recovery']['enabled']);
        $this->assertSame(1, $result->data['matched_recovery']['disabled']);
        $this->assertDatabaseHas('channel_failovers', ['channel_id' => $primary->id, 'channel_failover_id' => $backup->id]);
        $this->assertDatabaseHas('channel_failovers', ['channel_id' => $primary->id, 'channel_failover_id' => $dead->id]);
        $before = [$primary->getAttributes(), $backup->getAttributes(), $dead->getAttributes()];
        $again = $this->sync($context, $playlist);
        $this->assertSame(0, $again->data['matched_recovery']['enabled']);
        $this->assertSame(0, $again->data['matched_recovery']['disabled']);
        $this->assertSame(0, $again->data['matched_recovery']['merge_restored']);
        $this->assertSame($before, [$primary->refresh()->getAttributes(), $backup->refresh()->getAttributes(), $dead->refresh()->getAttributes()]);
    }

    public function test_a_dead_standalone_match_stays_off_until_a_later_probe_succeeds(): void
    {
        [$context, $playlist] = $this->configured();
        $channel = $this->channel($playlist, ['enabled' => false, 'last_scrubber_live' => false]);
        $this->sync($context, $playlist);
        $this->assertFalse($channel->refresh()->enabled);
        $channel->forceFill(['last_scrubber_live' => true])->saveQuietly();
        $this->sync($context, $playlist);
        $this->assertTrue($channel->refresh()->enabled);
    }

    public function test_recovery_uses_native_quality_ranking_and_keeps_identical_urls_hidden(): void
    {
        [$context, $playlist] = $this->configured();
        $low = $this->channel($playlist, ['enabled' => true, 'stream_stats' => [
            ['stream' => ['codec_type' => 'video', 'width' => 1280, 'height' => 720]],
        ]]);
        $high = $this->channel($playlist, ['enabled' => false, 'can_merge' => false, 'stream_stats' => [
            ['stream' => ['codec_type' => 'video', 'width' => 1920, 'height' => 1080]],
        ]]);
        $duplicate = $this->channel($playlist, ['url' => $high->url, 'enabled' => true]);
        $this->sync($context, $playlist);
        $this->assertTrue($high->refresh()->enabled);
        $this->assertFalse($low->refresh()->enabled);
        $this->assertFalse($duplicate->refresh()->enabled);
        $this->assertDatabaseHas('channel_failovers', ['channel_id' => $high->id, 'channel_failover_id' => $low->id]);
        $this->assertDatabaseMissing('channel_failovers', ['channel_id' => $high->id, 'channel_failover_id' => $duplicate->id]);
    }

    public function test_an_equal_lower_id_backup_cannot_displace_the_primary_during_sync_or_native_rebuild(): void
    {
        // The retired profile field must never suppress live stream ordering.
        [$context, $playlist] = $this->configured(['auto_merge_merge_key' => 'tmdb_id']);
        $video = fn (int $width, int $height): array => [['stream' => compact('width', 'height') + ['codec_type' => 'video']]];
        $common = ['channel' => 101, 'sort' => 101, 'catchup' => '1', 'last_scrubber_live' => true,
            'stream_id_custom' => 'bbc.one', 'stream_stats' => $video(1920, 1080)];
        $backup = $this->channel($playlist, [...$common, 'enabled' => false]);
        $primary = $this->channel($playlist, $common);
        $this->sync($this->previewContext($context), $playlist);
        $this->assertEquals(101, $backup->refresh()->sort);
        $this->sync($context, $playlist);
        $this->assertArrayNotHasKey('merge_key', $playlist->refresh()->auto_merge_config);

        $rebuild = function (Channel $winner, Channel $other) use ($playlist): void {
            $this->assertEquals(101, $winner->refresh()->sort);
            $this->assertEquals(101.0001, $other->refresh()->sort);
            $this->assertEquals(101, $other->channel);
            $job = SyncListener::getMergeJob($playlist->fresh());
            $job->forceCompleteRemerge = true;
            $job->handle();
            $this->assertTrue($winner->refresh()->enabled);
            $this->assertFalse($other->refresh()->enabled);
            $this->assertDatabaseHas('channel_failovers', ['channel_id' => $winner->id, 'channel_failover_id' => $other->id]);
        };
        $rebuild($primary, $backup);
        $this->assertSame(0, $this->sync($context, $playlist)->data['writes']['channels_written']);

        // Equal catch-up, better video. The new winner keeps the tie-break
        // even if the old feed catches up before the next native rebuild.
        $backup->forceFill(['stream_stats' => $video(3840, 2160)])->saveQuietly();
        $this->sync($context, $playlist);
        $primary->forceFill(['stream_stats' => $video(3840, 2160)])->saveQuietly();
        $rebuild($backup, $primary);
        $backup->forceFill(['last_scrubber_live' => false])->saveQuietly();
        $this->sync($context, $playlist);
        $rebuild($primary, $backup);
    }

    public function test_visible_duplicates_keep_the_normal_sort_and_existing_master_on_ties(): void
    {
        [$context, $playlist] = $this->configured(['auto_merge_deactivate_failover' => false]);
        $backup = $this->channel($playlist);
        $primary = $this->channel($playlist);
        ChannelFailover::create(['user_id' => $context->user->id, 'channel_id' => $primary->id, 'channel_failover_id' => $backup->id]);
        $this->sync($context, $playlist);
        $this->assertEquals(101, $primary->refresh()->sort);
        $this->assertEquals(101, $backup->refresh()->sort);
        $this->assertTrue($backup->enabled);
        $this->assertDatabaseHas('channel_failovers', ['channel_id' => $primary->id, 'channel_failover_id' => $backup->id]);
    }

    public function test_refresh_keeps_catchup_ahead_of_a_higher_resolution_backup(): void
    {
        [$context, $playlist] = $this->configured([
            'stream_probe_max_age_days' => 30,
            'auto_merge_check_resolution' => true,
            'auto_merge_prefer_catchup_as_primary' => true,
            'auto_merge_exclude_disabled_groups' => false,
        ]);
        $video = fn (int $width, int $height): array => [['stream' => compact('width', 'height') + ['codec_type' => 'video']]];
        $uhd = $this->channel($playlist, ['catchup' => null, 'stream_stats' => $video(3840, 2160), 'stream_stats_probed_at' => now()]);
        $hd = $this->channel($playlist, ['catchup' => '1', 'stream_stats' => $video(1920, 1080), 'stream_stats_probed_at' => now(), 'enabled' => false]);
        $this->sync($context, $playlist);
        $this->assertTrue($hd->refresh()->enabled);
        $this->assertFalse($uhd->refresh()->enabled);
        $this->assertTrue($playlist->refresh()->auto_merge_config['prefer_catchup_as_primary']);
        $this->assertDatabaseHas('channel_failovers', ['channel_id' => $hd->id, 'channel_failover_id' => $uhd->id]);
    }

    public function test_measurement_refresh_is_opt_in_and_only_queues_confirmed_due_streams_after_apply(): void
    {
        config(['queue.default' => 'database']);
        [$context, $playlist] = $this->configured();
        $due = ['probe_enabled' => true, 'stream_stats_probed_at' => now()->subDays(31)];
        $primary = $this->channel($playlist, $due);
        $backup = $this->channel($playlist, [...$due, 'stream_stats_probed_at' => null, 'enabled' => false]);
        $this->channel($playlist, [...$due, 'stream_stats_probed_at' => now()]);
        $this->channel($playlist, [...$due, 'probe_enabled' => false]);
        $this->channel($playlist, [...$due, 'last_scrubber_live' => false]);
        $this->channel($playlist, [...$due, 'name' => 'Unknown', 'title' => 'Unknown']);
        $this->assertSame('disabled', $this->sync($context, $playlist)->data['stream_probes']['status']);
        $this->settings(['stream_probe_max_age_days' => 30]);
        $preview = $this->sync($this->previewContext($context), $playlist)->data['stream_probes'];
        $this->assertSame(2, $preview['due']);
        $this->assertSame(1, $preview['hidden_due']);
        $this->assertSame(0, $preview['queued']);
        Bus::assertNotDispatched(ProbeChannelStreamsChunk::class);
        $result = $this->sync($context, $playlist)->data['stream_probes'];
        $this->assertSame(2, $result['queued']);
        Bus::assertDispatched(ProbeChannelStreamsChunk::class, fn ($job) => $job->channelIds === [$primary->id, $backup->id]);
        $this->assertSame('throttled', $this->sync($context, $playlist)->data['stream_probes']['status']);
        Bus::assertDispatchedTimes(ProbeChannelStreamsChunk::class, 1);
    }

    public function test_measurement_refresh_rotates_bounded_batches_even_when_old_probes_fail(): void
    {
        [$context, $playlist] = $this->configured(['stream_probe_max_age_days' => 30]);
        $ids = [];
        for ($i = 0; $i < 32; $i++) {
            $ids[] = $this->channel($playlist, ['probe_enabled' => true, 'stream_stats_probed_at' => null])->id;
        }
        config(['queue.default' => 'sync']);
        $this->assertSame('queue_unavailable', $this->sync($context, $playlist)->data['stream_probes']['status']);
        Bus::assertNotDispatched(ProbeChannelStreamsChunk::class);
        config(['queue.default' => 'database']);
        $first = $this->sync($context, $playlist)->data['stream_probes'];
        $this->assertSame(32, $first['due']);
        $this->assertSame(30, $first['queued']);
        $this->assertSame(array_slice($ids, 0, 30), $first['channel_ids']);
        $this->travel(61)->minutes();
        $second = $this->sync($context, $playlist)->data['stream_probes'];
        $this->assertSame(array_slice($ids, 30), array_slice($second['channel_ids'], 0, 2));
        Bus::assertDispatchedTimes(ProbeChannelStreamsChunk::class, 2);
    }

    public function test_availability_repair_does_not_reenable_quarantined_channels_with_enabled_failovers(): void
    {
        [$context, $playlist] = $this->configured(['disable_other_groups' => true, 'repair_mode' => 'reenable_master']);
        $primary = $this->channel($playlist, ['name' => 'Zebra Boutique', 'title' => 'Zebra Boutique']);
        $backup = $this->channel($playlist);
        ChannelFailover::create(['user_id' => $context->user->id, 'channel_id' => $primary->id, 'channel_failover_id' => $backup->id]);
        $this->sync($context, $playlist);
        $this->assertFalse($primary->refresh()->enabled);
        $this->assertTrue($backup->refresh()->enabled);

        foreach ([$this->previewContext($context), $context] as $repairContext) {
            $result = $this->runGuideLinkAction(
                $repairContext->dryRun ? 'repair_availability' : 'apply_repair_availability',
                ['playlist_id' => $playlist->id], $repairContext,
            );
            $this->assertTrue($result->success, $result->summary);
            $this->assertSame(0, $result->data['repair']['applied']);
            $this->assertSame(0, $result->data['repair']['reenable_master_candidates']);
            $this->assertSame(1, $result->data['repair']['quarantined']);
            $this->assertFalse($primary->refresh()->enabled);
        }
        $details = DB::table(RunResultRepository::TABLE)->where('channel_id', $primary->id)->where('result_type', 'repair')->value('details');
        $this->assertSame('keep_disabled', json_decode($details, true)['repair_action']);
    }

    public function test_preview_and_apply_repair_only_the_stale_label_and_preserve_an_uncertain_backup(): void
    {
        [$context, $playlist] = $this->configured(['disable_other_groups' => true]);
        $settings = json_decode(DB::table(ProfileRepository::PROFILES_TABLE)->first()->settings, true);
        Channel::where('playlist_id', $settings['source_playlist_id'])->update(['name' => 'BBC One Drama', 'title' => 'BBC One Drama']);
        $saved = ['channel' => 101, 'stream_id_custom' => 'bbc.one',
            'name_custom' => 'BBC One Festival', 'title_custom' => 'BBC One Festival'];
        $primary = $this->channel($playlist, [...$saved, 'title' => 'BBC One Drama HD', 'name' => 'BBC One Drama HD']);
        $backup = $this->channel($playlist, [...$saved, 'enabled' => false, 'title' => 'BBC One Drama +1', 'name' => 'BBC One Drama +1']);
        $link = ChannelFailover::create(['user_id' => $context->user->id, 'channel_id' => $primary->id, 'channel_failover_id' => $backup->id]);
        $before = $backup->getAttributes();

        $preview = $this->sync($this->previewContext($context), $playlist);
        $this->assertSame(1, $preview->data['matching']['fingerprint']);
        $this->assertSame(1, $preview->data['matching']['needs_review']);
        $this->assertSame(0, $preview->data['quarantine']['planned']);
        $this->assertSame('BBC One Festival', $primary->refresh()->title_custom);
        $this->assertSame(1, $preview->data['writes']['write_plan_channels']);

        $this->sync($context, $playlist);
        $this->assertSame('BBC One Drama', $primary->refresh()->title_custom);
        $this->assertSame('BBC One Drama', $primary->name_custom);
        $this->assertSame('bbc.one', $primary->stream_id_custom);
        $this->assertEquals(101, $primary->channel);
        $this->assertSame(0, $this->sync($context, $playlist)->data['writes']['channels_written']);
        $this->assertSame($before, $backup->refresh()->getAttributes());
        $this->assertTrue((bool) Group::findOrFail($backup->group_id)->enabled);
        $this->assertModelExists($link);
    }

    public function test_confirmed_conflicts_detach_until_positive_evidence_allows_native_recovery(): void
    {
        [$context, $playlist] = $this->configured(['disable_other_groups' => true]);
        $settings = json_decode(DB::table(ProfileRepository::PROFILES_TABLE)->first()->settings, true);
        $source = Playlist::findOrFail($settings['source_playlist_id']);
        $this->channel($source, ['title' => 'BBC Two', 'name' => 'BBC Two', 'channel' => 102, 'stream_id' => 'bbc.two']);
        EpgChannel::factory()->createQuietly([
            'epg_id' => $settings['guide_epg_id'], 'user_id' => $context->user->id,
            'channel_id' => 'bbc.two', 'display_name' => '102', 'name' => 'BBC Two',
        ]);
        $saved = ['channel' => 101, 'stream_id_custom' => 'bbc.one', 'title_custom' => 'BBC One', 'name_custom' => 'BBC One'];
        $primary = $this->channel($playlist, [...$saved, 'catchup' => '1']);
        $other = $this->channel($playlist, [...$saved, 'enabled' => false]);
        $feed = $this->channel($playlist, [...$saved, 'title' => 'BBC Two HD', 'name' => 'BBC Two HD', 'enabled' => false]);
        $attach = fn (Channel $parent) => ChannelFailover::create([
            'user_id' => $context->user->id, 'channel_id' => $parent->id, 'channel_failover_id' => $feed->id,
        ]);
        $attach($primary);
        $attach($other);
        $preview = $this->sync($this->previewContext($context), $playlist);
        $this->assertSame(2, $preview->data['quarantine']['failover_links_to_remove']);
        $this->assertSame(0, $preview->data['quarantine']['to_disable']);
        $this->assertDatabaseCount('channel_failovers', 2);
        $this->assertTrue((bool) $feed->refresh()->can_merge);

        $apply = $this->sync($context, $playlist);
        $this->assertSame(2, $apply->data['quarantine']['result']['failover_links_removed']);
        $this->assertEquals($saved, $feed->refresh()->only(array_keys($saved)));
        $this->assertFalse((bool) $feed->can_merge);
        $this->assertFalse($feed->enabled);
        (new MergeChannels($context->user, collect(), $playlist->id, forceCompleteRemerge: true,
            deactivateFailoverChannels: true, scrubberAwareMasterSelection: true))->handle();
        $this->assertDatabaseMissing('channel_failovers', ['channel_failover_id' => $feed->id]);
        $this->assertDatabaseHas('channel_failovers', ['channel_failover_id' => $other->id]);
        $this->assertSame(0, $this->sync($context, $playlist)->data['quarantine']['planned']);

        // An import can change flags and native jobs can recreate links
        // while the original title is still ambiguous.
        $feed->forceFill(['title' => 'BBC One +1', 'name' => 'BBC One +1', 'can_merge' => true])->saveQuietly();
        $attach($other);
        $this->assertSame(1, $this->sync($context, $playlist)->data['quarantine']['result']['failover_links_removed']);
        $this->assertFalse((bool) $feed->refresh()->can_merge);

        foreach (['', 'Unknown feed', 'BBC One +1'] as $name) {
            $feed->forceFill(['title' => $name, 'name' => $name])->saveQuietly();
            $this->assertSame(0, $this->sync($context, $playlist)->data['quarantine']['result']['released']);
            $this->assertFalse((bool) $feed->refresh()->can_merge);
        }
        $feed->forceFill(['title' => 'BBC One HD', 'name' => 'BBC One HD'])->saveQuietly();
        $this->assertSame(1, $this->sync($context, $playlist)->data['quarantine']['result']['released']);
        $this->assertTrue((bool) $feed->refresh()->can_merge);
        $this->assertDatabaseHas('channel_failovers', ['channel_id' => $primary->id, 'channel_failover_id' => $feed->id]);
        $this->assertDatabaseCount(ChannelQuarantineService::TABLE, 0);

        // A subsequent reassignment must earn its own confirmation.
        $feed->forceFill(['title' => 'BBC Two', 'name' => 'BBC Two'])->saveQuietly();
        $this->assertSame(1, $this->sync($context, $playlist)->data['quarantine']['result']['quarantined']);
        $feed->forceFill(['title_custom' => 'BBC Two', 'name_custom' => 'BBC Two'])->saveQuietly();
        $this->assertSame(1, $this->sync($context, $playlist)->data['quarantine']['result']['released']);
        $this->assertSame('bbc.two', $feed->refresh()->stream_id_custom);
        $this->assertTrue($feed->enabled);
        $this->assertDatabaseMissing('channel_failovers', ['channel_id' => $primary->id, 'channel_failover_id' => $feed->id]);
    }

    public function test_bbc_one_uses_the_local_pair_and_leaves_the_alternate_region_intact(): void
    {
        [$context, $playlist] = $this->configured(['disable_other_groups' => true, 'auto_merge_prefer_catchup_as_primary' => true]);
        $settings = json_decode(DB::table(ProfileRepository::PROFILES_TABLE)->value('settings'), true);
        EpgChannel::factory()->createQuietly([
            'epg_id' => $settings['guide_epg_id'], 'user_id' => $context->user->id,
            'channel_id' => 'bbc.london', 'name' => 'BBC One London', 'display_name' => '951',
        ]);
        $source = ['source_mode' => 'scraper_cache', 'min_channels' => 1, 'country' => 'uk',
            'provider' => 'sky', 'provider_source' => 'tvchannellists', 'region' => '7'];
        $this->settings($source);
        $cache = new SourceCacheService;
        $cache->writeLastGood($cache->config($source, []), [
            ['number' => 101, 'name' => 'BBC One North West', 'category' => 'Entertainment', 'aliases' => []],
            ['number' => 951, 'name' => 'BBC One London', 'category' => 'Regional', 'aliases' => []],
        ], ['channel_count' => 2, 'region_name' => 'Granada', 'region_fields' => ['bbc_one' => 'North West', 'itv' => 'Granada']]);

        $saved = ['channel' => 101, 'stream_id_custom' => 'bbc.one', 'title_custom' => 'BBC One North West',
            'name_custom' => 'BBC One North West', 'last_scrubber_live' => true,
            'stream_stats' => [['stream' => ['codec_type' => 'video', 'width' => 1920, 'height' => 1080]]]];
        $generic = $this->channel($playlist, [...$saved, 'name' => 'BBC 1 4K', 'title' => 'BBC 1 4K', 'catchup' => '1']);
        $london = $this->channel($playlist, ['name' => 'BBC 1 London', 'title' => 'BBC 1 London']);
        $this->assertSame(0, $this->sync($context, $playlist)->data['quarantine']['planned']);
        $this->assertTrue($generic->refresh()->enabled);
        $this->assertSame(951, $london->refresh()->channel);

        $raw = $this->channel($playlist, [...$saved, 'enabled' => false, 'name' => 'BBC 1 NW', 'title' => 'BBC 1 NW', 'catchup' => '0']);
        $local = $this->channel($playlist, [...$saved, 'enabled' => false, 'name' => 'BBC ONE NORTH WEST',
            'title' => 'BBC ONE NORTH WEST', 'catchup' => '1']);
        foreach ([$local, $raw] as $backup) {
            ChannelFailover::create(['user_id' => $context->user->id, 'channel_id' => $generic->id, 'channel_failover_id' => $backup->id]);
        }
        $preview = $this->sync($this->previewContext($context), $playlist);
        $this->assertSame(1, $preview->data['quarantine']['planned']);
        $this->assertSame(2, $preview->data['quarantine']['failover_links_to_remove']);
        $this->assertTrue($generic->refresh()->enabled);
        $this->assertFalse($local->refresh()->enabled);
        $this->assertDatabaseCount('channel_failovers', 2);

        $this->sync($context, $playlist);
        $this->assertFalse($generic->refresh()->enabled);
        $this->assertFalse((bool) $generic->can_merge);
        $this->assertTrue($local->refresh()->enabled);
        $this->assertFalse($raw->refresh()->enabled);
        $this->assertDatabaseHas('channel_failovers', ['channel_id' => $local->id, 'channel_failover_id' => $raw->id]);
        SyncListener::getMergeJob($playlist->fresh())->handle();
        $this->assertDatabaseCount('channel_failovers', 1);
        $this->assertDatabaseHas('channel_failovers', ['channel_id' => $local->id, 'channel_failover_id' => $raw->id]);
        $this->assertTrue($london->refresh()->enabled);
        $this->assertSame('bbc.london', $london->stream_id_custom);
        $this->assertSame(0, $this->sync($context, $playlist)->data['quarantine']['planned']);

        // The source name already includes the region. Both local feeds must
        // fail before the held, healthy BBC 1 stream may take the main slot.
        $local->forceFill(['last_scrubber_live' => false])->saveQuietly();
        $this->sync($context, $playlist);
        $this->assertTrue($raw->refresh()->enabled);
        $this->assertFalse($generic->refresh()->enabled);
        $raw->forceFill(['last_scrubber_live' => false])->saveQuietly();
        $this->assertSame(1, $this->sync($context, $playlist)->data['quarantine']['result']['released']);
        $this->assertTrue($generic->refresh()->enabled);
        $this->assertSame(101, $generic->channel);
        $this->assertSame(951, $london->refresh()->channel);
        $local->refresh()->forceFill(['last_scrubber_live' => true])->saveQuietly();
        $this->sync($context, $playlist);
        $this->assertTrue($local->refresh()->enabled);
        $this->assertFalse($generic->refresh()->enabled);

        $generic->forceFill(['name' => 'BBC 1 North West', 'title' => 'BBC 1 North West'])->saveQuietly();
        $this->assertSame(1, $this->sync($context, $playlist)->data['quarantine']['result']['released']);
        $this->assertTrue((bool) $generic->refresh()->can_merge);
    }

    public function test_the_local_itv_feed_excludes_generic_primaries_and_backups_until_the_provider_confirms_the_region(): void
    {
        [$context, $playlist] = $this->configured(['disable_other_groups' => true]);
        $settings = json_decode(DB::table(ProfileRepository::PROFILES_TABLE)->value('settings'), true);
        EpgChannel::factory()->createQuietly([
            'epg_id' => $settings['guide_epg_id'], 'user_id' => $context->user->id,
            'channel_id' => '103.uk', 'name' => 'ITV1 HD', 'display_name' => '103',
        ]);
        $source = ['source_mode' => 'scraper_cache', 'min_channels' => 1, 'country' => 'uk',
            'provider' => 'sky', 'provider_source' => 'tvchannellists', 'region' => '7'];
        $this->settings($source);
        $cache = new SourceCacheService;
        $store = fn (array $metadata) => $cache->writeLastGood($cache->config($source, []), [
            ['number' => 103, 'name' => 'ITV1', 'category' => 'Entertainment', 'aliases' => []],
        ], ['channel_count' => 1, ...$metadata]);
        $store(['region_name' => 'Granada']);
        $saved = ['channel' => 103, 'stream_id_custom' => '103.uk', 'title_custom' => 'ITV1', 'name_custom' => 'ITV1'];
        $generic = $this->channel($playlist, [...$saved, 'catchup' => '1', 'stream_id' => 'itv1.uk',
            'name' => 'UK: ITV 1 4K ◉', 'title' => 'UK: ITV 1 4K ◉']);
        $backup = $this->channel($playlist, [...$saved, 'name' => 'ITV1', 'title' => 'ITV1', 'enabled' => false]);
        // No local evidence on a generic-only playlist.
        $this->assertSame(0, $this->sync($context, $playlist)->data['quarantine']['planned']);
        $local = $this->channel($playlist, [...$saved, 'enabled' => false, 'stream_id' => 'ITVGranada.uk',
            'name' => 'UK: ITV GRANADA ◉', 'title' => 'UK: ITV GRANADA ◉']);
        $preview = $this->sync($this->previewContext($context), $playlist);
        $this->assertSame(2, $preview->data['quarantine']['planned']);
        $this->assertTrue($generic->refresh()->enabled);
        $this->assertFalse($local->refresh()->enabled);
        // Newer snapshots use the actual ITV column even when the Sky area differs.
        $store(['region_name' => 'Different area', 'region_fields' => ['itv' => 'Granada']]);
        $this->sync($context, $playlist);
        $this->assertTrue($local->refresh()->enabled);
        foreach ([$generic, $backup] as $feed) {
            $this->assertFalse($feed->refresh()->enabled);
            $this->assertFalse((bool) $feed->can_merge);
            $this->assertDatabaseMissing('channel_failovers', ['channel_id' => $feed->id]);
            $this->assertDatabaseMissing('channel_failovers', ['channel_failover_id' => $feed->id]);
        }
        SyncListener::getMergeJob($playlist->fresh())->handle();
        $this->assertDatabaseCount('channel_failovers', 0);
        $this->assertSame(0, $this->sync($context, $playlist)->data['quarantine']['planned']);
        $generic->forceFill(['title' => 'ITV 1 Granada HD', 'name' => 'ITV 1 Granada HD'])->saveQuietly();
        $this->assertSame(1, $this->sync($context, $playlist)->data['quarantine']['result']['released']);
        $this->assertTrue((bool) $generic->refresh()->can_merge);
        $this->assertTrue($generic->enabled);
        $this->assertDatabaseHas('channel_failovers', ['channel_id' => $generic->id, 'channel_failover_id' => $local->id]);
    }

    public function test_itv_plus_one_keeps_the_generic_feed_until_a_local_timeshift_is_confirmed(): void
    {
        [$context, $playlist] = $this->configured(['disable_other_groups' => true]);
        $settings = json_decode(DB::table(ProfileRepository::PROFILES_TABLE)->value('settings'), true);
        foreach ([103 => 'ITV1 HD', 203 => 'ITV1+1', 973 => 'ITV1+1'] as $number => $name) {
            EpgChannel::factory()->createQuietly([
                'epg_id' => $settings['guide_epg_id'], 'user_id' => $context->user->id,
                'channel_id' => $number.'.uk', 'name' => $name, 'display_name' => (string) $number,
            ]);
        }
        $source = ['source_mode' => 'scraper_cache', 'min_channels' => 1, 'country' => 'uk',
            'provider' => 'sky', 'provider_source' => 'tvchannellists', 'region' => '7'];
        $this->settings($source);
        $cache = new SourceCacheService;
        $cache->writeLastGood($cache->config($source, []), [
            ['number' => 103, 'name' => 'ITV1', 'category' => 'Entertainment', 'aliases' => []],
            ['number' => 203, 'name' => 'ITV1 +1', 'category' => 'Entertainment', 'aliases' => []],
            ['number' => 973, 'name' => 'ITV1 +1 London', 'category' => 'Regional', 'aliases' => []],
        ], ['channel_count' => 3, 'region_fields' => ['itv' => 'Granada', 'itv_plus1' => 'Granada']]);

        $live = $this->channel($playlist, ['name' => 'ITV Granada', 'title' => 'ITV Granada']);
        $generic = $this->channel($playlist, [
            'channel' => 203, 'stream_id_custom' => '203.uk', 'stream_id' => 'ITV1.uk',
            'title_custom' => 'ITV1 +1', 'name_custom' => 'ITV1 +1',
            'name' => 'UK: ITV 1 +1 ◉', 'title' => 'UK: ITV 1 +1 ◉', 'catchup' => '1',
        ]);
        $this->assertSame(0, $this->sync($context, $playlist)->data['quarantine']['planned']);
        $this->assertTrue($generic->refresh()->enabled);
        $this->assertSame(203, $generic->channel);
        $this->assertDatabaseMissing('channels', ['playlist_id' => $playlist->id, 'channel' => 973]);

        $london = $this->channel($playlist, ['name' => 'ITV1 +1 London', 'title' => 'ITV1 +1 London']);
        $this->assertSame(0, $this->sync($context, $playlist)->data['quarantine']['planned']);
        $this->assertTrue($generic->refresh()->enabled);
        $this->assertSame(973, $london->refresh()->channel);

        $local = $this->channel($playlist, ['name' => 'ITV +1 Granada', 'title' => 'ITV +1 Granada']);
        $this->assertSame(1, $this->sync($this->previewContext($context), $playlist)->data['quarantine']['planned']);
        $this->assertTrue($generic->refresh()->enabled);
        $this->sync($context, $playlist);
        $this->assertFalse($generic->refresh()->enabled);
        $this->assertFalse((bool) $generic->can_merge);
        foreach ([103 => $live, 203 => $local, 973 => $london] as $number => $feed) {
            $this->assertTrue($feed->refresh()->enabled);
            $this->assertSame($number.'.uk', $feed->stream_id_custom);
        }
        $this->assertDatabaseCount('channel_failovers', 0);

        $generic->forceFill(['name' => 'ITV1 Granada +1', 'title' => 'ITV1 Granada +1'])->saveQuietly();
        $this->assertSame(1, $this->sync($context, $playlist)->data['quarantine']['result']['released']);
        $this->assertTrue((bool) $generic->refresh()->can_merge);
    }

    private function channelFourLineup(): array
    {
        [$context, $playlist] = $this->configured(['disable_other_groups' => true, 'auto_merge_prefer_catchup_as_primary' => true]);
        $settings = json_decode(DB::table(ProfileRepository::PROFILES_TABLE)->value('settings'), true);
        $entries = [];
        foreach ([104 => 'Channel 4', 204 => 'Channel 4 +1'] as $number => $name) {
            EpgChannel::factory()->createQuietly([
                'epg_id' => $settings['guide_epg_id'], 'user_id' => $context->user->id,
                'channel_id' => $number.'.uk', 'name' => $name, 'display_name' => (string) $number,
            ]);
            $entries[] = ['number' => $number, 'name' => $name, 'category' => 'Entertainment', 'aliases' => []];
        }
        $source = ['source_mode' => 'scraper_cache', 'min_channels' => 1, 'country' => 'uk',
            'provider' => 'sky', 'provider_source' => 'tvchannellists', 'region' => '7'];
        $this->settings($source);
        $cache = new SourceCacheService;
        $cache->writeLastGood($cache->config($source, []), $entries, [
            'channel_count' => 2, 'region_name' => 'Granada', 'region_fields' => ['ch4' => 'North', 'ch4_plus1' => 'North'],
        ]);
        $feed = fn (int $number, string $name, bool $enabled = false) => $this->channel($playlist, [
            'name' => $name, 'title' => $name, 'channel' => $number, 'stream_id_custom' => $number.'.uk',
            'title_custom' => $number === 104 ? 'Channel 4' : 'Channel 4 +1',
            'name_custom' => $number === 104 ? 'Channel 4' : 'Channel 4 +1',
            'last_scrubber_live' => true, 'enabled' => $enabled, 'catchup' => '1',
        ]);

        return [$context, $playlist, $feed];
    }

    public function test_channel_four_switches_between_local_and_generic_on_the_same_slot_independently_of_plus_one(): void
    {
        [$context, $playlist, $feed] = $this->channelFourLineup();
        $london = $feed(104, 'Channel 4 London', true);
        $generic = $feed(104, 'Channel 4 4K');
        $north = $feed(104, 'Channel 4 North');
        $scotland = $feed(204, 'Channel 4 Scotland +1', true);
        $southEast = $feed(204, 'Channel 4 South & East +1');
        $plusOne = $feed(204, 'Channel 4 +1');
        foreach ([[$london, $generic], [$london, $north], [$scotland, $southEast], [$scotland, $plusOne]] as [$primary, $backup]) {
            ChannelFailover::create(['user_id' => $context->user->id, 'channel_id' => $primary->id, 'channel_failover_id' => $backup->id]);
        }
        $preview = $this->sync($this->previewContext($context), $playlist);
        $this->assertSame(4, $preview->data['quarantine']['planned']);
        $this->assertSame(4, $preview->data['quarantine']['failover_links_to_remove']);
        $this->assertTrue($london->refresh()->enabled);
        $this->assertTrue($scotland->refresh()->enabled);
        $active = fn () => Channel::where('playlist_id', $playlist->id)->where('enabled', true)->orderBy('channel')->pluck('id')->all();
        $this->sync($context, $playlist);
        $this->assertSame([$north->id, $plusOne->id], $active());
        $this->assertDatabaseCount('channel_failovers', 0);
        foreach ([$london, $generic, $scotland, $southEast] as $held) {
            $this->assertFalse((bool) $held->refresh()->can_merge);
        }

        // The failed local still identifies 104, but must not strand it without a primary.
        $north->refresh()->forceFill(['last_scrubber_live' => false])->saveQuietly();
        $this->assertSame(1, $this->sync($this->previewContext($context), $playlist)->data['quarantine']['planned']);
        $this->assertSame([$north->id, $plusOne->id], $active());
        $this->assertSame(1, $this->sync($context, $playlist)->data['quarantine']['result']['released']);
        $this->assertSame([$generic->id, $plusOne->id], $active());
        $this->assertSame('104.uk', $generic->refresh()->stream_id_custom);
        $this->assertSame(0, $this->sync($context, $playlist)->data['quarantine']['planned']);

        $north->refresh()->forceFill(['last_scrubber_live' => true])->saveQuietly();
        $localPlusOne = $feed(204, 'Channel 4 North +1');
        $this->sync($context, $playlist);
        SyncListener::getMergeJob($playlist->fresh())->handle();
        $this->assertSame([$north->id, $localPlusOne->id], $active());
        $this->assertDatabaseCount('channel_failovers', 0);
        $this->assertFalse((bool) $generic->refresh()->can_merge);
        $this->assertFalse((bool) $plusOne->refresh()->can_merge);
        $localPlusOne->delete();
        $this->sync($context, $playlist);
        $this->assertSame([$north->id, $plusOne->id], $active());
        $this->assertSame('204.uk', $plusOne->refresh()->stream_id_custom);
        Http::assertNothingSent();
    }

    public static function healthChangeWindows(): array
    {
        return [
            'after planning, before locking' => ['plugin_guidelink_results'],
            'while quarantining the working primary' => ['plugin_guidelink_quarantines'],
        ];
    }

    #[DataProvider('healthChangeWindows')]
    public function test_a_late_regional_health_change_keeps_the_generic_primary_and_links(string $table): void
    {
        [$context, $playlist, $feed] = $this->channelFourLineup();
        $generic = $feed(104, 'Channel 4', true);
        $north = $feed(104, 'Channel 4 North');
        $north->forceFill(['last_scrubber_live' => false])->saveQuietly();
        $this->sync($context, $playlist);
        $this->assertTrue($generic->refresh()->enabled);
        $links = fn () => DB::table('channel_failovers')->where('channel_id', $generic->id)->orderBy('sort')->pluck('channel_failover_id')->all();
        $this->assertSame([$north->id], $links());
        $north->refresh()->forceFill(['last_scrubber_live' => true])->saveQuietly();
        $changed = false;
        DB::listen(function ($query) use (&$changed, $table, $north) {
            if (! $changed && str_contains(strtolower($query->sql), 'insert into "'.$table.'"')) {
                $changed = true;
                DB::table('channels')->where('id', $north->id)->update(['last_scrubber_live' => false]);
            }
        });

        $result = $this->sync($context, $playlist);
        $this->assertTrue($changed);
        $this->assertTrue($result->data['skipped']);
        $this->assertStringContainsString('health changed', $result->summary);
        $this->assertTrue($generic->refresh()->enabled);
        $this->assertTrue((bool) $generic->can_merge);
        $this->assertFalse($north->refresh()->enabled);
        $this->assertSame([$north->id], $links());
        $this->assertDatabaseMissing(ChannelQuarantineService::TABLE, ['channel_id' => $generic->id]);

        // An update before the lock persists. The synthetic update *inside*
        // the transaction rolls back with the hold. Exercise both next states.
        $this->assertSame($table === 'plugin_guidelink_quarantines', $north->last_scrubber_live);
        $this->sync($context, $playlist);
        $this->assertSame($north->last_scrubber_live, $north->refresh()->enabled);
        $this->assertSame(! $north->enabled, $generic->refresh()->enabled);
    }

    public function test_needs_review_channels_are_quarantined_without_changing_their_matching_decision(): void
    {
        [$context, $playlist] = $this->configured(['disable_other_groups' => true]);
        $channel = $this->channel($playlist, [
            'name' => 'BBC One +1', 'title' => 'BBC One +1', 'channel' => 101, 'stream_id_custom' => 'bbc.one',
        ]);
        $provider = Group::findOrFail($channel->group_id);
        $preview = $this->sync($this->previewContext($context), $playlist);
        $this->assertSame(1, $preview->data['quarantine']['to_disable']);
        $this->assertSame(1, $preview->data['writes']['groups_to_disable']);
        $this->assertTrue($channel->refresh()->enabled);
        $this->assertTrue((bool) $provider->refresh()->enabled);
        $this->assertDatabaseHas(RunResultRepository::TABLE, [
            'channel_id' => $channel->id, 'decision' => 'needs_review', 'result_type' => 'sync_match',
        ]);

        $result = $this->sync($context, $playlist);
        $this->assertSame(1, $result->data['writes']['unmanaged_channels_disabled']);
        $this->assertSame(1, $result->data['writes']['groups_disabled']);
        $this->assertFalse($channel->refresh()->enabled);
        $this->assertFalse((bool) $channel->can_merge);
        $this->assertFalse((bool) $provider->refresh()->enabled);
        $this->assertDatabaseHas(RunResultRepository::TABLE, [
            'channel_id' => $channel->id, 'decision' => 'needs_review', 'result_type' => 'sync_match',
        ]);
        $this->assertDatabaseHas(RunResultRepository::TABLE, [
            'title' => $provider->name, 'decision' => 'disable', 'result_type' => 'sync_group_disable',
        ]);
        $again = $this->sync($context, $playlist);
        $this->assertSame(0, $again->data['quarantine']['planned']);
        $this->assertSame(0, $again->data['writes']['groups_to_disable']);
        $this->assertSame(0, $again->data['writes']['groups_disabled']);
    }

    public function test_provider_groups_are_disabled_after_confirmed_matches_move_and_empty_groups_are_cleaned_up(): void
    {
        [$context, $playlist] = $this->configured(['disable_other_groups' => true]);
        $channel = $this->channel($playlist);
        $provider = Group::findOrFail($channel->group_id);
        $empty = $this->group($playlist, 'UK| EMPTY');
        $custom = $this->group($playlist, 'Personal', ['custom' => true]);
        $vod = $this->group($playlist, 'Films', ['type' => 'vod']);
        $result = $this->sync($context, $playlist);
        $this->assertSame(2, $result->data['writes']['groups_disabled']);
        $this->assertFalse((bool) $provider->refresh()->enabled);
        $this->assertFalse((bool) $empty->refresh()->enabled);
        $this->assertTrue((bool) $custom->refresh()->enabled);
        $this->assertTrue((bool) $vod->refresh()->enabled);
        $this->assertTrue($channel->refresh()->enabled);
        $this->assertSame('Entertainment', Group::findOrFail($channel->group_id)->name);
        $this->assertTrue((bool) Group::findOrFail($channel->group_id)->enabled);
    }

    public function test_group_cleanup_respects_preserve_rules_and_the_group_management_opt_out(): void
    {
        [$context, $playlist] = $this->configured([
            'disable_other_groups' => true, 'preserve_groups' => ['Private'],
            'preserve_group_name_regex' => ['^Personal'], 'preserve_channel_title_regex' => ['^Keep this$'],
        ]);
        $groups = [
            $this->group($playlist, 'Private'),
            $this->group($playlist, 'Personal channels'),
            $this->group($playlist, 'UK| preserved title'),
        ];
        $preserved = $this->channel($playlist, [
            'group_id' => $groups[2]->id, 'name' => 'Keep this', 'title' => 'Keep this', 'enabled' => false,
        ]);
        $this->sync($context, $playlist);
        foreach ($groups as $group) {
            $this->assertTrue((bool) $group->refresh()->enabled);
        }
        $this->assertFalse($preserved->refresh()->enabled);
        $this->assertTrue((bool) $preserved->can_merge);

        $this->settings(['include_managed_groups' => false]);
        $channel = $this->channel($playlist, ['name' => 'BBC One +1', 'title' => 'BBC One +1']);
        $provider = Group::findOrFail($channel->group_id);
        $result = $this->sync($context, $playlist);
        $this->assertFalse($channel->refresh()->enabled);
        $this->assertTrue((bool) $provider->refresh()->enabled);
        $this->assertSame(0, $result->data['writes']['groups_to_disable']);
    }

    public function test_new_enabled_imports_are_cleaned_up_on_the_next_sync_even_in_a_disabled_provider_group(): void
    {
        [$context, $playlist] = $this->configured(['disable_other_groups' => true]);
        $playlist->forceFill(['enable_channels' => true])->saveQuietly();
        $provider = $this->group($playlist, 'UK| GENERAL', ['enabled' => false]);
        $oldJobsConfig = config('database.connections.jobs');
        config(['database.connections.jobs' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('jobs');
        try {
            $migration = require database_path('migrations/2025_02_13_215803_create_jobs_table.php');
            $migration->up();
            $payloads = [];
            foreach (['BBC One', 'BBC One +1', 'Zebra Boutique'] as $index => $title) {
                $payloads[] = Channel::factory()->make([
                    'playlist_id' => $playlist->id, 'user_id' => $playlist->user_id,
                    'group_id' => $provider->id,
                    'source_id' => 'new-'.($index + 1), 'name' => $title, 'title' => $title,
                    'title_custom' => null, 'name_custom' => null, 'stream_id' => 'new-'.($index + 1),
                    'stream_id_custom' => null, 'channel' => null, 'enabled' => true, 'is_vod' => false,
                    'can_merge' => true, 'group_internal' => $provider->name,
                ])->getAttributes();
            }
            $job = Job::create([
                'title' => 'New channels', 'batch_no' => 'new-channels', 'payload' => $payloads,
                'variables' => ['playlistId' => $playlist->id, 'groupId' => $provider->id, 'groupName' => $provider->name],
            ]);
            (new ProcessM3uImportChunk([$job->id], 1))->handle();
        } finally {
            DB::purge('jobs');
            config(['database.connections.jobs' => $oldJobsConfig]);
        }
        $this->assertSame(3, $playlist->channels()->where('enabled', true)->count());
        $result = $this->sync($context, $playlist);
        $this->assertSame(2, $result->data['writes']['unmanaged_channels_disabled']);
        $this->assertTrue($playlist->channels()->where('source_id', 'new-1')->firstOrFail()->enabled);
        $this->assertSame('Entertainment', Group::findOrFail($playlist->channels()->where('source_id', 'new-1')->firstOrFail()->group_id)->name);
        $this->assertFalse($playlist->channels()->where('source_id', 'new-2')->firstOrFail()->enabled);
        $this->assertFalse($playlist->channels()->where('source_id', 'new-3')->firstOrFail()->enabled);
        $this->assertTrue((bool) $playlist->refresh()->enable_channels);
    }

    public function test_guide_only_matches_move_to_other_and_allow_provider_group_cleanup(): void
    {
        [$context, $playlist] = $this->configured(['disable_other_groups' => true]);
        $profile = DB::table(ProfileRepository::PROFILES_TABLE)->first();
        $settings = json_decode($profile->settings, true);
        EpgChannel::factory()->createQuietly([
            'epg_id' => $settings['guide_epg_id'], 'user_id' => $context->user->id,
            'channel_id' => 'specialty', 'name' => 'Specialty Channel', 'display_name' => '999',
        ]);
        $source = ['source_mode' => 'scraper_cache', 'min_channels' => 1, 'country' => 'uk', 'provider' => 'sky', 'provider_source' => 'tvchannellists', 'region' => '1'];
        $this->settings($source);
        $cache = new SourceCacheService;
        $cache->writeLastGood($cache->config($source, []), [
            ['number' => 101, 'name' => 'BBC One', 'category' => 'Entertainment', 'aliases' => []],
        ], ['channel_count' => 1]);
        $channel = $this->channel($playlist, ['name' => 'Specialty Channel', 'title' => 'Specialty Channel']);
        $originalGroupId = $channel->group_id;
        $heading = Channel::factory()->createQuietly([
            'playlist_id' => $playlist->id, 'user_id' => $playlist->user_id,
            'group_id' => $originalGroupId, 'title' => '#### PROVIDER ####', 'name' => '#### PROVIDER ####',
            'title_custom' => null, 'name_custom' => null, 'enabled' => true, 'is_vod' => false,
        ]);
        $this->sync($this->previewContext($context), $playlist);
        $this->assertSame($originalGroupId, $channel->refresh()->group_id);
        $this->assertTrue((bool) Group::findOrFail($originalGroupId)->enabled);
        $this->assertSame(0, Group::where('playlist_id', $playlist->id)->where('name', 'Other')->count());

        $first = $this->sync($context, $playlist);
        $this->assertSame('specialty', $channel->refresh()->stream_id_custom);
        $other = Group::findOrFail($channel->group_id);
        $this->assertSame('Other', $other->name);
        $this->assertTrue((bool) $other->custom);
        $this->assertTrue((bool) $other->enabled);
        $this->assertFalse((bool) Group::findOrFail($originalGroupId)->enabled);
        $this->assertFalse($heading->refresh()->enabled);
        $this->assertSame(1, $first->data['writes']['groups_disabled']);
        $again = $this->sync($context, $playlist);
        $this->assertSame(0, $again->data['writes']['channels_written']);
        $this->assertSame(0, $again->data['quarantine']['planned']);
        $this->assertSame(0, $again->data['writes']['groups_created']);
        $this->assertSame($other->id, $channel->refresh()->group_id);
        $this->assertTrue($channel->refresh()->enabled);
    }

    public static function guideOnlyPreservationSettings(): array
    {
        return [
            'group management disabled' => [['include_managed_groups' => false]],
            'Other category preserved' => [['preserve_groups' => ['Other']]],
        ];
    }

    #[DataProvider('guideOnlyPreservationSettings')]
    public function test_guide_only_other_category_respects_group_preservation(array $settings): void
    {
        [$context, $playlist] = $this->configured(['disable_other_groups' => true, ...$settings]);
        $profile = json_decode(DB::table(ProfileRepository::PROFILES_TABLE)->first()->settings, true);
        EpgChannel::factory()->createQuietly([
            'epg_id' => $profile['guide_epg_id'], 'user_id' => $playlist->user_id,
            'channel_id' => 'specialty', 'name' => 'Specialty Channel', 'display_name' => '999',
        ]);
        $source = ['source_mode' => 'scraper_cache', 'min_channels' => 1];
        $this->settings($source);
        $cache = new SourceCacheService;
        $cache->writeLastGood($cache->config($source, []), [
            ['number' => 101, 'name' => 'BBC One', 'category' => 'Entertainment', 'aliases' => []],
        ], ['channel_count' => 1]);
        $channel = $this->channel($playlist, ['name' => 'Specialty Channel', 'title' => 'Specialty Channel']);
        $originalGroupId = $channel->group_id;
        $this->sync($context, $playlist);
        $this->assertSame('specialty', $channel->refresh()->stream_id_custom);
        $this->assertSame($originalGroupId, $channel->group_id);
        $this->assertTrue((bool) Group::findOrFail($originalGroupId)->enabled);
        $this->assertSame(0, Group::where('playlist_id', $playlist->id)->where('name', 'Other')->count());
    }

    public function test_logo_preference_is_previewed_and_applied_to_primary_and_disabled_backup_with_fallbacks(): void
    {
        [$context, $playlist] = $this->configured(['logo_source' => 'epg']);
        $playlist->forceFill(['enable_logo_proxy' => false])->saveQuietly();
        $channel = $this->channel($playlist, ['logo_internal' => 'https://example.test/provider.png']);
        $backup = $this->channel($playlist, ['enabled' => false, 'logo' => 'https://example.test/custom.png']);
        $epg = EpgChannel::where('channel_id', 'bbc.one')->firstOrFail();
        $epg->forceFill(['icon' => 'https://example.test/epg.png', 'icon_custom' => null])->saveQuietly();
        $preview = $this->sync($this->previewContext($context), $playlist);
        $this->assertSame(ChannelLogoType::Channel, $channel->refresh()->logo_type);
        $row = DB::table(RunResultRepository::TABLE)->where('channel_id', $channel->id)->value('details');
        $this->assertArrayNotHasKey('logo_type', json_decode($row, true)['write_plan']['native_changes']);
        $this->assertArrayNotHasKey('epg_channel_id', json_decode($row, true)['write_plan']['native_changes']);
        $this->assertTrue($preview->data['native_settings']['epg_mapping']['details']['desired']['settings']['set_epg_icon']);

        $this->sync($context, $playlist);
        $this->assertTrue(EpgMap::sole()->settings['set_epg_icon']);
        $this->assertSame(ChannelLogoType::Channel, $channel->refresh()->logo_type);
        $this->assertSame(ChannelLogoType::Channel, $backup->refresh()->logo_type);
        $this->assertFalse($backup->enabled);
        $this->assertNull($channel->epg_channel_id);
        $this->runNativeMap(EpgMap::sole());
        $this->assertSame(ChannelLogoType::Epg, $channel->refresh()->logo_type);
        $this->assertSame(ChannelLogoType::Epg, $backup->refresh()->logo_type);
        $this->assertSame('https://example.test/epg.png', LogoService::getChannelLogoUrl($channel->fresh()));
        $this->assertSame('https://example.test/custom.png', LogoService::getChannelLogoUrl($backup));
        $this->assertSame(0, $this->sync($context, $playlist)->data['writes']['channels_written']);
        $epg->forceFill(['icon' => null])->saveQuietly();
        $this->assertSame('https://example.test/provider.png', LogoService::getChannelLogoUrl($channel->fresh()));

        $this->settings(['logo_source' => 'channel']);
        $this->sync($context, $playlist);
        $this->assertFalse(EpgMap::sole()->settings['set_epg_icon']);
        $this->runNativeMap(EpgMap::sole());
        $this->assertSame(ChannelLogoType::Channel, $channel->refresh()->logo_type);
        $this->assertSame(ChannelLogoType::Channel, $backup->refresh()->logo_type);
        $this->assertSame('https://example.test/custom.png', LogoService::getChannelLogoUrl($backup));
    }

    public function test_native_mapping_repairs_epg_logo_preference_without_metadata_changes_and_keep_preserves_it(): void
    {
        [$context, $playlist] = $this->configured(['logo_source' => 'epg']);
        $channel = $this->channel($playlist);
        $this->sync($context, $playlist);
        $this->runNativeMap(EpgMap::sole());
        $this->assertSame(ChannelLogoType::Epg, $channel->refresh()->logo_type);

        $channel->forceFill(['logo_type' => 'channel'])->saveQuietly();
        $result = $this->sync($context, $playlist);
        $this->assertSame(0, $result->data['writes']['channels_written']);
        $this->assertSame('queued', $result->data['native_settings']['epg_mapping']['status']);
        $this->assertSame([], $result->data['native_settings']['epg_mapping']['details']['changes']);
        $this->assertSame(ChannelLogoType::Channel, $channel->refresh()->logo_type);
        $this->runNativeMap(EpgMap::sole());
        $this->assertSame(ChannelLogoType::Epg, $channel->refresh()->logo_type);
        $this->assertSame('queued', $this->sync($context, $playlist)->data['native_settings']['epg_mapping']['status']);

        $this->settings(['logo_source' => 'preserve']);
        $this->sync($context, $playlist);
        $this->assertFalse(EpgMap::sole()->settings['set_epg_icon']);
        $this->runNativeMap(EpgMap::sole());
        $this->assertSame(ChannelLogoType::Epg, $channel->refresh()->logo_type);
    }

    public function test_existing_logo_preferences_and_quarantine_are_unchanged_by_default(): void
    {
        [$context, $playlist] = $this->configured();
        $channel = $this->channel($playlist, ['logo_type' => 'epg']);
        $unmatched = $this->channel($playlist, ['title' => 'Zebra Boutique', 'name' => 'Zebra Boutique']);
        $review = $this->channel($playlist, ['title' => 'BBC One +1', 'name' => 'BBC One +1']);
        $this->sync($context, $playlist);
        $this->assertFalse(EpgMap::sole()->settings['set_epg_icon']);
        $this->runNativeMap(EpgMap::sole());
        $this->assertSame(ChannelLogoType::Epg, $channel->refresh()->logo_type);
        $this->assertTrue($unmatched->refresh()->enabled);
        $this->assertTrue((bool) $unmatched->can_merge);
        $this->assertTrue($review->refresh()->enabled);
        $this->assertTrue((bool) Group::findOrFail($review->group_id)->enabled);
        $this->assertDatabaseCount(ChannelQuarantineService::TABLE, 0);
    }

    private function configured(array $settings = []): array
    {
        [$context, $playlist] = $this->context(applyPluginSchema: true, dryRun: false);
        $source = Playlist::factory()->for($context->user)->createQuietly();
        $sourceGroup = $this->group($source, 'Entertainment');
        $this->channel($source, ['group_id' => $sourceGroup->id, 'channel' => 101, 'stream_id' => 'bbc.one']);
        $this->assignProfile($context, $playlist, [
            'source_playlist_id' => $source->id, 'guide_epg_id' => $this->guideEpgId($context), ...$settings,
        ]);

        return [$context, $playlist];
    }

    private function group(Playlist $playlist, string $name, array $attributes = []): Group
    {
        return Group::factory()->createQuietly([
            'playlist_id' => $playlist->id, 'user_id' => $playlist->user_id, 'name' => $name,
            'name_internal' => $name, 'type' => 'live', 'enabled' => true, 'custom' => false,
            ...$attributes,
        ])->refresh();
    }

    private function channel(Playlist $playlist, array $attributes = []): Channel
    {
        $group = $this->group($playlist, 'UK| GENERAL');

        return Channel::factory()->createQuietly([
            'uuid' => null,
            'playlist_id' => $playlist->id, 'user_id' => $playlist->user_id, 'group_id' => $group->id,
            'group_internal' => $group->name, 'title' => 'BBC One', 'name' => 'BBC One',
            'title_custom' => null, 'name_custom' => null, 'stream_id' => 'provider-id', 'stream_id_custom' => null,
            'channel' => null, 'enabled' => true, 'is_vod' => false, 'can_merge' => true,
            'logo_type' => 'channel', 'logo' => null, 'epg_channel_id' => null,
            ...$attributes,
        ])->refresh();
    }

    private function settings(array $changes): void
    {
        $profile = DB::table(ProfileRepository::PROFILES_TABLE)->first();
        DB::table(ProfileRepository::PROFILES_TABLE)->where('id', $profile->id)->update([
            'settings' => json_encode([...json_decode($profile->settings, true), ...$changes]),
        ]);
    }

    private function previewContext(PluginExecutionContext $context): PluginExecutionContext
    {
        return new PluginExecutionContext($context->plugin, $context->run, 'test', true, null, $context->user, []);
    }

    private function sync(PluginExecutionContext $context, Playlist $playlist): PluginActionResult
    {
        $result = $this->runGuideLinkAction($context->dryRun ? 'sync_playlist' : 'apply_sync_playlist', ['playlist_id' => $playlist->id], $context);
        $this->assertTrue($result->success, $result->summary);

        return $result;
    }
}
