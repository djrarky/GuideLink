<?php

namespace AppLocalPlugins\GuideLink\Tests\Feature\Sources;

require_once dirname(__DIR__).'/PluginFeatureTestCase.php';

use App\Models\Channel;
use AppLocalPlugins\GuideLink\Services\ChannelMatcher;
use AppLocalPlugins\GuideLink\Services\ServiceIdentityComparison;
use AppLocalPlugins\GuideLink\Services\ServiceIdentitySnapshot;
use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;
use AppLocalPlugins\GuideLink\Tests\Feature\PluginFeatureTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ServiceContinuityTest extends PluginFeatureTestCase
{
    private function match(
        array $attributes = [], array $history = [], array $source = [],
        bool $held = false, bool $legacy = false, bool $owned = true,
        string $providerId = 'provider', string $sid = '7202',
    ): array {
        $rules = new CountryRulesRepository;
        $matcher = new ChannelMatcher($rules);
        $current = $source + [
            'number' => 857, 'stream_id' => '857.uk', 'guide_valid' => true, 'uhd' => true,
            'name' => 'Sky Sports F1 UHD', 'category' => 'Sports', 'aliases' => [],
        ];
        $index = $matcher->sourceIndex([
            $current,
            ['number' => 407, 'name' => 'Sky Sports F1', 'stream_id' => '407.uk', 'aliases' => []],
            ['number' => 858, 'name' => 'Sky Sports Golf UHD', 'stream_id' => '858.uk', 'aliases' => [], 'uhd' => true],
        ], $rules->resolve([], []));
        $managed = ['title_custom' => 'Sky Sports Darts UHD', 'name_custom' => 'Sky Sports Darts UHD'];
        $original = $managed + [
            'id' => 10, 'uuid' => 'same-feed', 'channel' => 857, 'stream_id_custom' => '857.uk',
            'stream_id' => $providerId, 'source_id' => 'one',
            'title' => 'UK: SKY SPORTS DARTS HEVC 4K', 'name' => 'UK: SKY SPORTS DARTS HEVC 4K',
        ];
        $channel = (new Channel)->forceFill($attributes + $original)->syncOriginal();
        $previous = $history + [
            'channel_number' => 857, 'missing_since' => null, 'stream_id' => '857.uk',
            'source_name' => $managed['title_custom'],
            'confirmed_streams' => [10 => [
                'provider_key' => ServiceIdentityComparison::providerKey('same-feed', $original),
                'provider_labels' => $legacy ? null : ServiceIdentityComparison::providerLabels($original),
                'managed' => $owned ? $managed : [],
            ]],
        ];
        $snapshot = new ServiceIdentitySnapshot([], [], [
            3835 => ['channel_number' => 407, 'service_id' => '3835', 'stream_id' => '407.uk', 'source_name' => 'Sky Sports F1'],
            $sid => ['channel_number' => 857, 'service_id' => $sid, 'stream_id' => '857.uk', 'source_name' => $current['name']],
        ], [7202 => $previous]);

        return $matcher->match($channel, $index, $matcher->thresholds([], []), $held, $snapshot);
    }

    public function test_uhd_reversion_stays_on_its_own_service_even_with_a_stale_provider_name(): void
    {
        $result = $this->match();
        $this->assertSame('sky_sid:7202', $result['matched_on']);
        $this->assertSame(857, $result['source']['number']);
        $this->assertSame('Sky Sports F1 UHD', $result['source']['name']);
        $this->assertSame('needs_review', $this->match(legacy: true)['decision']);
        $updated = ['title' => 'Sky Sports F1 4K', 'name' => 'Sky Sports F1 4K'];
        $this->assertSame('sky_sid:7202', $this->match($updated, legacy: true)['matched_on']);
    }

    public function test_a_reused_feed_still_enters_normal_quarantine(): void
    {
        $conflict = $this->match(['title' => 'Sky Sports Golf 4K', 'name' => 'Sky Sports Golf 4K']);
        $this->assertSame('provider_conflict', $conflict['exclusion_reason']);
    }

    #[DataProvider('unsafeChanges')]
    public function test_sid_cannot_bypass_a_missing_or_contradictory_binding(array $arguments): void
    {
        $result = $this->match(...$arguments);
        $this->assertSame('needs_review', $result['decision']);
        $this->assertStringNotContainsString('sky_sid:', $result['matched_on']);
    }

    public static function unsafeChanges(): array
    {
        return [
            'pre-existing labels' => [['owned' => false]],
            'manual edit' => [['attributes' => ['title_custom' => 'My Darts UHD']]],
            'changed feed' => [['attributes' => ['source_id' => 'replacement']]],
            'reused database ID' => [['attributes' => ['uuid' => 'other-feed']]],
            'new provider label' => [['attributes' => ['name' => 'Mystery UHD']]],
            'empty provider labels' => [['attributes' => ['name' => null, 'title' => null]]],
            'unknown feed' => [['history' => ['confirmed_streams' => []]]],
            'return after absence' => [['history' => ['missing_since' => '2026-01-01']]],
            'new service at the same number' => [['sid' => '9000']],
            'provider identifies standard service' => [['providerId' => '407.uk']],
            'movement' => [['history' => ['channel_number' => 407]]],
            'another guide slot' => [['history' => ['stream_id' => '407.uk']]],
            'missing guide number' => [['source' => ['guide_valid' => false]]],
            'region' => [['source' => ['regional_names' => ['Local UHD']]]],
            'timeshift' => [['source' => ['name' => 'Sky Sports F1 +1 UHD']]],
            'existing quarantine' => [['held' => true]],
        ];
    }
}
