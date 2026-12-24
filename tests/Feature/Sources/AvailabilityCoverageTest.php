<?php

namespace AppLocalPlugins\GuideLink\Tests\Feature\Sources;

require_once dirname(__DIR__).'/PluginFeatureTestCase.php';

use App\Models\Channel;
use App\Models\ChannelFailover;
use App\Models\Playlist;
use AppLocalPlugins\GuideLink\Services\AvailabilityAnalyzer;
use AppLocalPlugins\GuideLink\Services\ChannelMatcher;
use AppLocalPlugins\GuideLink\Services\ChannelRepository;
use AppLocalPlugins\GuideLink\Services\FailoverHistory;
use AppLocalPlugins\GuideLink\Services\FailoverReport;
use AppLocalPlugins\GuideLink\Services\ServiceIdentitySnapshot;
use AppLocalPlugins\GuideLink\Services\WritePlanBuilder;
use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;
use AppLocalPlugins\GuideLink\Tests\Feature\PluginFeatureTestCase;
use Illuminate\Database\Eloquent\Collection;

class AvailabilityCoverageTest extends PluginFeatureTestCase
{
    public function test_local_evidence_is_order_independent_and_cannot_come_from_saved_labels(): void
    {
        $names = ['ITV1 Granada', 'ITV Granada'];
        $source = ['number' => 103, 'name' => 'ITV1', 'category' => 'Entertainment', 'aliases' => $names,
            'regional_names' => $names, 'stream_id' => '103.uk', 'guide_valid' => true];
        $saved = ['channel' => 103, 'stream_id_custom' => '103.uk', 'title_custom' => 'ITV1', 'name_custom' => 'ITV1'];
        $local = $this->channel(1, 'ITV Granada HD', false);
        $other = $this->channel(2, 'ITV1 Yorkshire', true)->forceFill($saved);
        $generic = $this->channel(3, 'ITV 1 4K', true)->forceFill([...$saved, 'title_custom' => 'ITV Granada']);
        foreach ([[$generic, $other, $local], [$local, $other, $generic]] as $feeds) {
            [$rows] = $this->coverage([$source], $feeds);
            $this->assertSame('1', $rows[0]['matched_channel_ids']);
            $this->assertSame(2, $rows[0]['review_matches']);
            $this->assertSame(0, $rows[0]['enabled_matches']);
        }
        [$rows] = $this->coverage([$source], [$other, $generic], quarantined: [3 => (object) []]);
        $this->assertSame(2, $rows[0]['review_matches']);
        $this->assertSame(0, $rows[0]['enabled_matches']);
    }

    public function test_review_candidates_are_explained_once_and_cannot_create_a_backup(): void
    {
        $names = ['ITV1 Granada', 'ITV Granada'];
        $source = ['number' => 103, 'name' => 'ITV1', 'category' => 'Entertainment', 'aliases' => $names,
            'regional_names' => $names, 'stream_id' => '103.uk', 'guide_valid' => true];
        $feeds = [
            $this->channel(1, 'ITV Granada HD', true),
            $this->channel(2, 'ITV 1 4K', false),
            $this->channel(3, 'ITV 1', false),
        ];
        [$rows] = $this->coverage([$source], $feeds, quarantined: [2 => (object) []]);
        $this->assertSame(['region_unverified' => [2, 3]], $rows[0]['review_reasons']);
        $report = (new FailoverReport(new ChannelRepository, new FailoverHistory([], new ServiceIdentitySnapshot([]))))
            ->build(new Collection($feeds), $rows, [], 0);
        $this->assertSame(1, $report['summary']['without_backup_with_candidates']);
        $this->assertSame(['region_unverified' => 2], $report['summary']['backup_candidate_counts']);
        $this->assertSame(0, $report['summary']['attachments']);
        $this->assertSame(103, $report['issues'][1]['source_number']);
        $this->assertSame('no_backup_review_candidates', $report['issues'][1]['recommendation']);
        $this->assertSame([1], array_keys($report['issues']));
        $this->assertArrayNotHasKey('review_reasons', $report['issues'][1]);
    }

    public function test_regional_generic_fallback_requires_the_original_service_and_rechecks_health_for_each_pass(): void
    {
        $source = ['number' => 204, 'name' => 'Channel 4 +1', 'category' => 'Entertainment',
            'aliases' => ['Channel 4 North +1'], 'regional_names' => ['Channel 4 North +1'],
            'regional_base' => 'Channel 4 +1', 'stream_id' => '204.uk', 'guide_valid' => true];
        $saved = ['channel' => 204, 'stream_id_custom' => '204.uk', 'title_custom' => 'Channel 4 +1',
            'name_custom' => 'Channel 4 +1', 'last_scrubber_live' => true];
        $generic = $this->channel(1, 'Channel 4 +1', false)->forceFill($saved);
        $local = $this->channel(2, 'Channel 4 North +1', false)->forceFill([...$saved, 'last_scrubber_live' => false]);
        $other = $this->channel(3, 'Channel 4 Scotland +1', true)->forceFill($saved);
        $unknown = $this->channel(4, 'Channel 4 Mystery +1', true)->forceFill($saved);
        $mixed = $this->channel(5, 'Channel 4 +1', true)->forceFill([...$saved, 'name' => 'Channel 4 London +1']);
        $held = [1 => (object) []];
        foreach ([[$generic, $local], [$local, $generic]] as $pair) {
            [$rows] = $this->coverage([$source], [...$pair, $other, $unknown, $mixed], quarantined: $held);
            $this->assertEqualsCanonicalizing([1, 2], $rows[0]['_confirmed_ids']);
            $this->assertSame(3, $rows[0]['review_matches']);
        }
        foreach ([null, false] as $health) {
            $generic->last_scrubber_live = $health;
            [$rows] = $this->coverage([$source], [$generic, $other], quarantined: $held);
            $this->assertSame([], $rows[0]['_confirmed_ids']);
        }
        $generic->last_scrubber_live = true;
        $local->last_scrubber_live = true;
        [$rows] = $this->coverage([$source], [$generic, $local, $other], quarantined: $held);
        $this->assertSame([2], $rows[0]['_confirmed_ids']);
        [$rows] = $this->coverage([$source], [$generic, $other], quarantined: $held);
        $this->assertSame([1], $rows[0]['_confirmed_ids']);
        $generic->stream_id = '104.uk';
        $live = ['number' => 104, 'name' => 'Channel 4', 'category' => 'Entertainment',
            'aliases' => [], 'stream_id' => '104.uk', 'guide_valid' => true];
        [$rows] = $this->coverage([$source, $live], [$generic], quarantined: $held);
        $this->assertSame([], $rows[0]['_confirmed_ids']);
    }

    public function test_numbered_service_reviews_use_the_normalized_query_and_keep_timeshift_reasons(): void
    {
        $source = ['number' => 970, 'name' => 'BBC Red Button 1', 'category' => 'Other', 'aliases' => [], 'guide_valid' => true];
        $feeds = [
            $this->channel(1, 'BBC Red Button 1', true),
            $this->channel(2, 'UK: BBC Red Button (BK) 4K', false)->forceFill(['channel' => 970]),
            $this->channel(3, 'UK: BBC Red Button 10 HD', false),
            $this->channel(4, 'BBC Red Button 1 +1', false),
        ];
        [$rows] = $this->coverage([$source], $feeds);
        $this->assertSame('1', $rows[0]['matched_channel_ids']);
        $this->assertSame(3, $rows[0]['review_matches']);
        $reasons = $rows[0]['review_reasons'];
        $this->assertSame([2], $reasons['missing_service_number']);
        $this->assertSame([3], $reasons['numbered_service_conflict']);
        $this->assertSame([4], $reasons['Plus or timeshift suffix differs from the source channel.']);

        $source['name'] = 'BBC Red Button 1 +1';
        [$rows] = $this->coverage([$source], [$this->channel(5, 'BBC Red Button +1', false)]);
        $this->assertSame(['missing_service_number' => [5]], $rows[0]['review_reasons']);
    }

    public function test_backup_review_counts_each_source_once_and_skips_protected_and_disabled_primaries(): void
    {
        $first = $this->channel(1, 'High Street TV 1', true);
        $second = $this->channel(2, 'High Street TV 1 HD', true);
        $protected = $this->channel(3, 'Sport 1', true);
        $backup = $this->channel(4, 'Sport 1 HD', false);
        $protected->setRelation('failovers', new Collection([(new ChannelFailover)->setRelation('channelFailover', $backup)]));
        $disabled = $this->channel(5, 'Events 1', false);
        $coverage = [
            ['source_number' => 666, '_confirmed_ids' => [1, 2], 'review_matches' => 3,
                'review_reasons' => ['numbered_service_conflict' => [6, 7], 'provider_conflict' => [8]]],
            ['source_number' => 701, '_confirmed_ids' => [3, 4], 'review_matches' => 1,
                'review_reasons' => ['missing_service_number' => [9]]],
            ['source_number' => 702, '_confirmed_ids' => [5], 'review_matches' => 1,
                'review_reasons' => ['region_unverified' => [10]]],
        ];
        $report = (new FailoverReport(new ChannelRepository, new FailoverHistory([], new ServiceIdentitySnapshot([]))))
            ->build(new Collection([$first, $second, $protected, $backup, $disabled]), $coverage, [], 0);

        $this->assertSame(2, $report['summary']['without_backup_with_candidates']);
        $this->assertSame(['numbered_service_conflict' => 2, 'other' => 1], $report['summary']['backup_candidate_counts']);
        $this->assertSame(1, $report['summary']['attachments']);
    }

    public function test_stored_labels_alone_cannot_count_a_quarantined_stream_as_coverage(): void
    {
        $source = ['number' => 101, 'stream_id' => 'bbc.one', 'name' => 'BBC One', 'category' => 'Entertainment', 'aliases' => [], 'guide_valid' => true];
        $channel = $this->channel(1, '', false)->forceFill([
            'channel' => 101, 'stream_id' => 'bbc.one', 'stream_id_custom' => 'bbc.one',
            'title_custom' => 'BBC One', 'name_custom' => 'BBC One',
        ]);
        [$rows] = $this->coverage([$source], [$channel], quarantined: [1 => (object) []]);
        $this->assertSame(1, $rows[0]['review_matches']);
        $this->assertSame(0, $rows[0]['disabled_matches']);
    }

    public function test_sync_summary_counts_unique_confirmed_and_review_only_sources_separately(): void
    {
        $countries = new CountryRulesRepository;
        $matcher = new ChannelMatcher($countries);
        $playlist = (new Playlist)->forceFill(['id' => 1, 'uuid' => 'test']);
        $sources = [
            ['number' => 737, 'name' => 'GEO TV', 'category' => 'International', 'aliases' => [], 'guide_valid' => true],
            ['number' => 738, 'name' => 'GEO TV', 'category' => 'International', 'aliases' => [], 'guide_valid' => true],
            ['number' => 101, 'name' => 'BBC One', 'category' => 'Entertainment', 'aliases' => [], 'guide_valid' => true],
        ];
        $rows = $matcher->rows($playlist, new Collection([
            $this->channel(1, 'GEO TV', true), $this->channel(2, 'BBC One', true), $this->channel(3, 'BBC One HD', false),
        ]), $sources, $matcher->thresholds([], []), $countries->resolve([], []));

        $summary = (new WritePlanBuilder)->summary($playlist, $rows, [], $sources, [
            ['decision' => 'excluded', 'exclusion_reason' => 'group_prefix', 'enabled' => true],
            ['decision' => 'excluded', 'exclusion_reason' => 'group_prefix', 'enabled' => false],
            ['decision' => 'excluded', 'exclusion_reason' => 'group_preserved'],
        ]);

        $this->assertSame(1, $summary['matching']['source_matched']);
        $this->assertSame(1, $summary['matching']['source_needs_review']);
        $this->assertSame(1, $summary['matching']['source_no_iptv_match']);
        $this->assertSame(2, $summary['matching']['enabled_live_channels']);
        $this->assertSame(4, $summary['matching']['total_enabled_live_channels']);
        $this->assertSame(6, $summary['matching']['total_live_channels']);
    }

    public function test_ambiguous_enabled_channels_are_review_candidates_not_confirmed_coverage(): void
    {
        $source = ['number' => 737, 'name' => 'GEO TV', 'category' => 'International', 'aliases' => [], 'guide_valid' => true];
        [$rows, $summary] = $this->coverage([$source, [...$source, 'number' => 738]], [
            $this->channel(1, 'PK: GEO TV', true),
        ]);

        $this->assertSame('needs_review', $rows[0]['status']);
        $this->assertSame('review_mapping', $rows[0]['recommendation']);
        $this->assertSame(0, $rows[0]['enabled_matches']);
        $this->assertSame('', $rows[0]['matched_channel_ids']);
        $this->assertSame('1', $rows[0]['review_channel_ids']);
        $this->assertSame(1, $rows[0]['review_matches']);
        $this->assertSame(1, $summary['needs_review']);
        $this->assertEquals(0, $summary['coverage_percent']);
    }

    public function test_uncertain_enabled_match_does_not_mask_confirmed_disabled_coverage(): void
    {
        $source = [
            'number' => 125, 'name' => 'Discovery Channel', 'category' => 'Entertainment', 'aliases' => [],
            'profile_aliases' => ['DISC CHNL +1' => [5 => 'Provider names']], 'guide_valid' => true,
        ];
        [$rows, $summary] = $this->coverage([$source], [
            $this->channel(1, 'DISC CHNL +1', true), $this->channel(2, 'Discovery Channel', false),
        ]);

        $this->assertSame('disabled_only_no_fallback', $rows[0]['status']);
        $this->assertSame('auto_apply', $rows[0]['best_decision']);
        $this->assertSame(0, $rows[0]['enabled_matches']);
        $this->assertSame(1, $rows[0]['disabled_matches']);
        $this->assertSame('2', $rows[0]['matched_channel_ids']);
        $this->assertSame('1', $rows[0]['review_channel_ids']);
        $this->assertEquals(0, $summary['coverage_percent']);
    }

    public function test_coverage_respects_custom_alias_thresholds_like_sync(): void
    {
        $source = [['number' => 101, 'name' => 'BBC One North West', 'category' => 'Entertainment', 'aliases' => [], 'guide_valid' => true]];
        $channels = [$this->channel(1, 'BBC One', true)];
        [$default] = $this->coverage($source, $channels);
        $this->assertSame('enabled_coverage', $default[0]['status']);

        [$strict, $summary] = $this->coverage($source, $channels, [
            'min_alias_chars' => 100, 'min_alias_words' => 100, 'fuzzy_threshold' => 100, 'min_auto_score' => 100,
            'min_set_tokens' => 100, 'min_partial_len' => 100,
        ]);
        $this->assertSame('no_iptv_match', $strict[0]['status'], json_encode($strict));
        $this->assertEquals(0, $summary['coverage_percent']);
    }

    public function test_failover_counts_use_unique_channel_ids_and_exclude_invalid_fallbacks(): void
    {
        $primary = $this->channel(1, 'Discovery Channel', false)->forceFill(['user_id' => 1]);
        $second = $this->channel(2, 'Discovery Channel HD', false)->forceFill(['user_id' => 1]);
        $backup = fn (int $id, int $userId = 1, bool $vod = false): Channel => $this->channel($id, 'Same backup title', true)->forceFill(['user_id' => $userId, 'is_vod' => $vod]);
        $reference = fn (Channel $channel): ChannelFailover => (new ChannelFailover)->setRelation('channelFailover', $channel);
        $a = $backup(10);
        $b = $backup(11);
        $primary->setRelation('failovers', new Collection([$reference($a), $reference($a), $reference($backup(12, 2)), $reference($backup(13, 1, true))]));
        $second->setRelation('failovers', new Collection([$reference($a), $reference($b)]));
        $repository = new ChannelRepository;
        $this->assertSame(1, $repository->failoverSummary($primary)['total']);
        $this->assertSame(1, $repository->failoverSummary($primary)['enabled']);
        [$rows] = $this->coverage([['number' => 125, 'name' => 'Discovery Channel', 'category' => 'Entertainment', 'aliases' => [], 'guide_valid' => true]], [$primary, $second]);
        $this->assertSame(2, $rows[0]['enabled_failovers']);
        $this->assertSame('disabled_only_with_enabled_fallback', $rows[0]['status']);
    }

    public function test_one_report_shares_failover_summaries_and_later_reports_see_changes(): void
    {
        $repository = new class extends ChannelRepository
        {
            public int $summaries = 0;

            public function failoverSummary(Channel $channel): array
            {
                $this->summaries++;

                return parent::failoverSummary($channel);
            }
        };
        $countries = new CountryRulesRepository;
        $matcher = new ChannelMatcher($countries);
        $analyzer = new AvailabilityAnalyzer($repository, $matcher);
        $playlist = (new Playlist)->forceFill(['id' => 1, 'uuid' => 'test']);
        $primary = $this->channel(1, 'BBC One', false)->forceFill(['user_id' => 1]);
        $backup = $this->channel(2, 'Backup', true)->forceFill(['user_id' => 1, 'is_vod' => false]);
        $primary->setRelation('failovers', new Collection([(new ChannelFailover)->setRelation('channelFailover', $backup)]));
        $channels = new Collection([$primary]);
        $sources = [['number' => 101, 'name' => 'BBC One', 'category' => '', 'aliases' => [], 'guide_valid' => true]];
        foreach ([true, false] as $enabled) {
            $backup->enabled = $enabled;
            $summaries = $repository->failoverSummaries($channels);
            $calls = $repository->summaries;
            $rows = $analyzer->channelRows($playlist, $channels, [], $summaries);
            $coverage = $analyzer->sourceCoverageRows($playlist, $sources, $channels, [], $matcher->thresholds([], []), $countries->resolve([], []), failoverSummaries: $summaries);
            $this->assertSame($calls, $repository->summaries);
            $this->assertSame((int) $enabled, $rows[0]['failover_enabled']);
            $this->assertSame((int) $enabled, $coverage[0]['enabled_failovers']);
            $this->assertSame($enabled ? 'disabled_only_with_enabled_fallback' : 'disabled_only_no_fallback', $coverage[0]['status']);
        }
        $this->assertSame(2, $repository->summaries);
    }

    private function channel(int $id, string $title, bool $enabled): Channel
    {
        return (new Channel)->forceFill(['id' => $id, 'title' => $title, 'enabled' => $enabled])
            ->setRelation('failovers', new Collection);
    }

    private function coverage(array $sources, array $channels, array $settings = [], array $quarantined = []): array
    {
        $countries = new CountryRulesRepository;
        $matcher = new ChannelMatcher($countries);
        $analyzer = new AvailabilityAnalyzer(new ChannelRepository, $matcher);
        $rows = $analyzer->sourceCoverageRows(
            (new Playlist)->forceFill(['id' => 1, 'uuid' => 'test']), $sources, new Collection($channels), [],
            $matcher->thresholds($settings, []), $countries->resolve([], []),
            quarantined: $quarantined,
        );

        return [$rows, $analyzer->sourceCoverageSummary($rows)];
    }
}
