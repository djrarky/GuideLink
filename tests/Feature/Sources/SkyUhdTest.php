<?php

namespace AppLocalPlugins\GuideLink\Tests\Feature\Sources;

require_once dirname(__DIR__).'/PluginFeatureTestCase.php';

use App\Models\Channel;
use AppLocalPlugins\GuideLink\Services\ChannelMatcher;
use AppLocalPlugins\GuideLink\Services\ParsedSourceLoader;
use AppLocalPlugins\GuideLink\Services\ProfileAliasResolver;
use AppLocalPlugins\GuideLink\Services\SourceCacheService;
use AppLocalPlugins\GuideLink\Sources\SourceRegistry;
use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;
use AppLocalPlugins\GuideLink\Tests\Feature\PluginFeatureTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class SkyUhdTest extends PluginFeatureTestCase
{
    use RefreshDatabase;

    public function test_sky_keeps_numbered_uhd_but_drops_sd_repeats_and_follows_the_selected_epg(): void
    {
        [$context] = $this->context();
        $countries = new CountryRulesRepository;
        $registry = new SourceRegistry($countries, fn (): string => $this->fixture());
        $rules = $countries->resolve([], []);
        $loader = new ParsedSourceLoader(new SourceCacheService);
        $matcher = new ChannelMatcher($countries);
        $map = [401 => '401.uk', 407 => '407.uk', 493 => '493.uk', 857 => '857.uk', 858 => '858.uk'];
        $guide = [401 => ['SkySpMainEvHD'], 407 => ['SkySp DartsHD'], 493 => ['TNTUltimateUHD'],
            857 => ['SkySpDartsUHD'], 858 => ['SkySpME UHD']];

        $source = $registry->source('sky', 'tvchannellists');
        $parsed = $source->channelsForRegion(1);
        $rows = array_column($parsed, null, 'number');
        $this->assertTrue($rows[401]['uhd']);
        $this->assertTrue($rows[407]['uhd']);
        $this->assertSame('TNT Sports Ultimate', $rows[493]['name']);
        $this->assertArrayNotHasKey(859, $rows);
        $this->assertArrayNotHasKey(865, $rows);
        $snapshot = ['path' => 'fixture', 'metadata' => [], 'entries' => $parsed];
        $payload = $this->cacheConfig(['provider_source' => 'tvchannellists']);
        $entries = $loader->entries($payload, $context, $map, $guide, $snapshot);
        $prepared = array_column($entries, null, 'number');
        $this->assertTrue($prepared[857]['uhd']);
        $this->assertTrue($prepared[858]['uhd']);
        $this->assertSame('Sports', $prepared[858]['category']);
        $index = $matcher->sourceIndex($entries, $rules);
        foreach ([
            'Sky Sports Main Event' => 401, 'Sky Sports Main Event HD' => 401,
            'Sky Sports Main Event UHD' => 858, 'Sky Sports Main Event 4K' => 858,
            'Sky Sports Main Event Ultra HD' => 858, 'Sky Sports Main Event 2160p' => 858,
            'Sky Sports Darts HD' => 407, 'Sky Sports Darts UHD' => 857,
            'SkySpDartsUHD' => 857, 'SkySpME UHD' => 858, 'TNT Sports Ultimate UHD' => 493,
        ] as $name => $expected) {
            $channel = (new Channel)->forceFill(['title' => $name, 'name' => $name]);
            $result = $matcher->match($channel, $index, $matcher->thresholds([], []));
            $this->assertSame('auto_apply', $result['decision'], $name);
            $this->assertSame($map[$expected], $result['source']['stream_id'], $name);
        }

        $previous = (new Channel)->forceFill([
            'title' => 'Sky Sports Main Event UHD', 'title_custom' => 'Sky Sports Main Event',
            'name_custom' => 'Sky Sports Main Event', 'channel' => 401, 'stream_id_custom' => '401.uk',
        ]);
        $this->assertSame('858.uk', $matcher->match($previous, $index, $matcher->thresholds([], []))['source']['stream_id']);

        // Other regions can keep the source's ordering. No fixed UHD numbers.
        $other = $loader->entries($payload, $context, $map, [
            401 => ['Sky Sports Main Event UHD'], 858 => ['Sky Sports Main Event HD'],
        ], $snapshot);
        $this->assertTrue(array_column($other, null, 'number')[401]['uhd']);
        $single = $loader->entries($payload, $context, [401 => '401.uk'], [401 => ['Sky Sports Main Event HD']], $snapshot);
        $single = array_column($single, null, 'number');
        $this->assertSame('Sky Sports Main Event', $single[401]['name']);
        $this->assertArrayNotHasKey(858, $single);

        $repeats = $loader->entries($payload, $context, [401 => '401.uk', 858 => '858.uk'],
            [401 => ['Sky Sports Main Event HD'], 858 => ['Sky Sports Main Event SD']], $snapshot);
        $this->assertArrayNotHasKey(858, array_column($repeats, null, 'number'));
    }

    public function test_profile_aliases_for_hd_and_uhd_are_matched_in_their_own_quality(): void
    {
        $standard = ['number' => 401, 'stream_id' => '401.uk', 'name' => 'Example Sports',
            'category' => 'Sports', 'aliases' => [], 'guide_valid' => true];
        $uhd = [...$standard, 'number' => 858, 'stream_id' => '858.uk', 'name' => 'Example Sports UHD', 'uhd' => true];
        $countries = new CountryRulesRepository;
        $result = (new ProfileAliasResolver($countries))->resolveSets([$standard, $uhd], [], [
            ['id' => 1, 'name' => 'Test', 'country' => 'uk', 'aliases' => [
                ['target_stream_id' => '401.uk', 'aliases' => ['Live Arena HD']],
                ['target_stream_id' => '858.uk', 'aliases' => ['Live Arena UHD']],
            ]],
        ]);
        $matcher = new ChannelMatcher($countries);
        $index = $matcher->sourceIndex($result['entries'], $countries->resolve([], []));
        foreach (['Live Arena HD' => 401, 'Live Arena UHD' => 858] as $title => $number) {
            $match = $matcher->match((new Channel)->forceFill(['title' => $title]), $index, $matcher->thresholds([], []));
            $this->assertSame('auto_apply', $match['decision']);
            $this->assertSame($number, $match['source']['number']);
            $this->assertSame([1 => 'Test'], $match['alias_sets']);
        }
    }

    public function test_existing_cache_can_recover_explicit_uhd_from_the_guide_without_reviving_sd(): void
    {
        [$context] = $this->context();
        $snapshot = ['path' => 'older', 'metadata' => [], 'entries' => [
            ['number' => 401, 'name' => 'Sky Sports Main Event', 'category' => 'Sports', 'aliases' => []],
        ]];
        $entries = (new ParsedSourceLoader(new SourceCacheService))->entries([], $context,
            [401 => '401.uk', 858 => '858.uk', 859 => '859.uk'],
            [401 => ['SkySpMainEvHD'], 858 => ['SkySpME UHD'], 859 => ['Sky Sports Main Event SD']], $snapshot);
        $this->assertSame([401, 858], array_column($entries, 'number'));
        $this->assertTrue($entries[1]['guide_only']);
        $this->assertTrue($entries[1]['uhd']);
    }

    private function fixture(): string
    {
        $path = dirname(__DIR__, 2).'/Fixtures/Sources/Countries/UK/SkyUK/Sources/';
        $channels = [
            401 => ['Sky Sports Main Event', 'UHD'], 407 => ['Sky Sports F1', 'UHD'],
            493 => ['TNT Sports Ultimate', 'UHD'], 857 => ['Sky Sports F1', 'HD'],
            858 => ['Sky Sports Main Event', 'HD'], 859 => ['Sky Sports Main Event', 'SD'], 865 => ['Sky Sports F1', 'SD'],
        ];
        $data = json_decode(file_get_contents($path.'TvChannelLists/basic.json'), true);
        $wiki = "\n=== Sports ===\n{|class=\"wikitable\"\n!UK\n!Logo\n!Channel name";
        foreach ($channels as $number => [$name, $quality]) {
            $wiki .= "\n|-\n|".$number."\n|\n|".$name.' {{Res|'.$quality.'}}';
        }
        $data['query']['pages'][1]['revisions'][0]['slots']['main']['content'] .= $wiki."\n|}";

        return json_encode($data, JSON_THROW_ON_ERROR);
    }
}
