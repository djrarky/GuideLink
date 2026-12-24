<?php

namespace AppLocalPlugins\GuideLink\Tests\Feature\Actions;

require_once dirname(__DIR__).'/PluginFeatureTestCase.php';

use App\Models\Channel;
use App\Models\ChannelFailover;
use App\Models\Group;
use App\Models\Playlist;
use AppLocalPlugins\GuideLink\Tests\Feature\PluginFeatureTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

class ProfileReportingAndScopeTest extends PluginFeatureTestCase
{
    use RefreshDatabase;

    public function test_check_channels_saves_candidate_ids_once_and_summarizes_only_the_counts(): void
    {
        [$context, $playlist] = $this->context(applyPluginSchema: true);
        $source = Playlist::factory()->for($context->user)->createQuietly();
        $this->assignProfile($context, $playlist, [
            'guide_epg_id' => $this->guideEpgId($context),
            'source_playlist_id' => $source->id,
        ]);
        $create = fn (Playlist $target, string $name, bool $enabled) => Channel::factory()->createQuietly([
            'playlist_id' => $target->id, 'user_id' => $context->user->id,
            'enabled' => $enabled, 'is_vod' => false, 'channel' => $enabled ? 101 : null,
            'name' => $name, 'title' => $name, 'stream_id' => null,
        ]);
        $create($source, 'Harbour Sports 1', true);
        $primary = $create($playlist, 'Harbour Sports 1', true);
        $missing = $create($playlist, 'Harbour Sports HD', false);
        $conflict = $create($playlist, 'Harbour Sports 2', false);
        $report = $this->runGuideLinkAction('availability_report', ['playlist_id' => $playlist->id], $context);

        $this->assertTrue($report->success, $report->summary);
        $this->assertSame(['numbered_service_conflict' => 1, 'missing_service_number' => 1], $report->data['failover']['backup_candidate_counts']);
        $this->assertStringContainsString('1 numbered service conflict, 1 missing service number', $report->summary);
        $this->assertSame(['availability' => 3, 'source_coverage' => 1], $report->data['run_results']['by_type']);
        $results = DB::table('plugin_guidelink_results')->where('extension_plugin_run_id', $context->run->id);
        $row = json_decode((clone $results)->where('result_type', 'source_coverage')->value('details'), true);
        $this->assertSame([$missing->id], $row['review_reasons']['missing_service_number']);
        $this->assertSame([$conflict->id], $row['review_reasons']['numbered_service_conflict']);
        $this->assertSame((string) $primary->id, $row['matched_channel_ids']);
        $this->assertArrayNotHasKey('review_reasons', json_decode($results->where('channel_id', $primary->id)->value('details'), true));
        $this->assertDatabaseCount('channel_failovers', 0);
        $this->assertDatabaseCount('plugin_guidelink_quarantines', 0);
    }

    public function test_reports_always_include_disabled_channels_and_failovers_even_with_legacy_flags_off(): void
    {
        [$context, $playlist] = $this->context(applyPluginSchema: true);
        $source = Playlist::factory()->for($context->user)->createQuietly();
        $this->assignProfile($context, $playlist, [
            'guide_epg_id' => $this->guideEpgId($context),
            'source_playlist_id' => $source->id,
            'include_disabled_channels' => false,
            'include_failovers' => false,
        ]);
        $primary = Channel::factory()->createQuietly([
            'playlist_id' => $playlist->id, 'user_id' => $context->user->id,
            'enabled' => false, 'is_vod' => false, 'channel' => 101,
            'name' => 'BBC One', 'stream_id' => 'bbc.one',
        ]);
        $backup = Channel::factory()->createQuietly([
            'playlist_id' => $source->id, 'user_id' => $context->user->id,
            'enabled' => true, 'is_vod' => false, 'channel' => 101,
            'name' => 'BBC One', 'stream_id' => 'bbc.one',
        ]);
        ChannelFailover::create([
            'user_id' => $context->user->id, 'channel_id' => $primary->id,
            'channel_failover_id' => $backup->id,
        ]);
        $payload = ['playlist_id' => $playlist->id, 'include_disabled_channels' => false, 'include_failovers' => false];

        $report = $this->runGuideLinkAction('availability_report', $payload, $context);
        $this->assertTrue($report->success, $report->summary);
        $this->assertSame(1, $report->data['availability']['primary_disabled_with_enabled_fallback']);
        $this->assertSame(1, $report->data['source_coverage']['disabled_only_with_enabled_fallback']);

        $repair = $this->runGuideLinkAction('repair_availability', $payload, $context);
        $this->assertTrue($repair->success, $repair->summary);
        $this->assertSame(1, $repair->data['repair']['reenable_master_candidates']);
        $this->assertFalse($primary->refresh()->enabled);
    }

    public function test_empty_prefix_includes_provider_groups_while_preserving_explicit_scope_rules(): void
    {
        [$context, $playlist] = $this->context(applyPluginSchema: true);
        $source = Playlist::factory()->for($context->user)->createQuietly();
        $this->assignProfile($context, $playlist, [
            'guide_epg_id' => $this->guideEpgId($context),
            'source_playlist_id' => $source->id,
            'preserve_groups' => ['My Favourites'],
        ]);
        $sourceGroup = Group::factory()->createQuietly([
            'playlist_id' => $source->id, 'user_id' => $context->user->id, 'name' => 'Entertainment',
        ]);
        Channel::factory()->createQuietly([
            'playlist_id' => $source->id, 'user_id' => $context->user->id,
            'group_id' => $sourceGroup->id, 'enabled' => true, 'is_vod' => false,
            'channel' => 101, 'name' => 'BBC One', 'stream_id' => 'bbc.one',
        ]);
        foreach (['Provider Channels', 'My Favourites'] as $name) {
            $group = Group::factory()->createQuietly([
                'playlist_id' => $playlist->id, 'user_id' => $context->user->id, 'name' => $name,
            ]);
            Channel::factory()->createQuietly([
                'playlist_id' => $playlist->id, 'user_id' => $context->user->id,
                'group_id' => $group->id, 'enabled' => true, 'is_vod' => false,
                'channel' => 101, 'name' => 'BBC One', 'stream_id' => 'bbc.one',
            ]);
        }

        $report = $this->runGuideLinkAction('sync_playlist', ['playlist_id' => $playlist->id], $context);
        $this->assertTrue($report->success, $report->summary);
        $this->assertSame(1, $report->data['matching']['in_scope_channels']);
        $this->assertSame(['group_preserved' => 1], $report->data['matching']['excluded_by_reason']);

        $restricted = $this->runGuideLinkAction('sync_playlist', [
            'playlist_id' => $playlist->id, 'include_group_prefixes' => ['UK|'],
        ], $context);
        $this->assertTrue($restricted->success, $restricted->summary);
        $this->assertSame(0, $restricted->data['matching']['in_scope_channels']);
        $this->assertSame(['group_prefix' => 1, 'group_preserved' => 1], $restricted->data['matching']['excluded_by_reason']);

        $check = $this->runGuideLinkAction('availability_report', [
            'playlist_id' => $playlist->id, 'include_group_prefixes' => ['UK|'],
        ], $context);
        $this->assertSame(2, $check->data['availability']['enabled']);
        $this->assertSame(1, $check->data['source_coverage']['no_iptv_match']);
        $this->assertSame(0, $check->data['failover']['without_backup_with_candidates']);
        $this->assertSame([], $check->data['failover']['backup_candidate_counts']);
        $this->assertStringNotContainsString('Backup review', $check->summary);
        $this->assertSame(3, $check->data['run_results']['rows']);
        $details = DB::table('plugin_guidelink_results')->where('result_type', 'source_coverage')->value('details');
        $this->assertArrayNotHasKey('_confirmed_ids', json_decode($details, true));
        $this->assertArrayNotHasKey('review_reasons', json_decode($details, true));
    }
}
