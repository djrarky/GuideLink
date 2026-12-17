<?php

namespace AppLocalPlugins\GuideLink\Tests\Feature\Sources;

require_once dirname(__DIR__).'/PluginFeatureTestCase.php';

use App\Models\Channel;
use AppLocalPlugins\GuideLink\Services\ChannelMatcher;
use AppLocalPlugins\GuideLink\Services\SourceCacheService;
use AppLocalPlugins\GuideLink\Services\SourceRefreshService;
use AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Sources\ViewersVaultSource;
use AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support\RegionCatalogue;
use AppLocalPlugins\GuideLink\Sources\SourceRegistry;
use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;
use AppLocalPlugins\GuideLink\Tests\Feature\PluginFeatureTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class ViewersVaultJsonTest extends PluginFeatureTestCase
{
    use RefreshDatabase;

    public function test_json_short_labels_cannot_conflict_with_current_services_or_shared_aliases(): void
    {
        $countries = new CountryRulesRepository;
        $source = new ViewersVaultSource($countries);
        $base = json_decode($this->fixture(), true);
        $extra = [
            ['sid' => 1143, 'number' => 113, 'name' => 'Sky Comedy HD', 'retroName' => 'Sky Comedy HD'],
            ['sid' => 4019, 'number' => 308, 'name' => 'Sky Cinema Comedy HD', 'retroName' => 'Sky Comedy HD'],
            ['sid' => 4461, 'number' => 782, 'name' => 'iON TV', 'retroName' => 'iON TV'],
            ['sid' => 9001, 'number' => 150, 'name' => 'Synthetic First', 'retroName' => 'Shared Label'],
            ['sid' => 9002, 'number' => 151, 'name' => 'Synthetic Second', 'retroName' => 'Shared Label'],
            ['sid' => 9003, 'number' => 152, 'name' => 'Synthetic Third', 'retroName' => 'Unique Label'],
        ];
        $entries = $source->parseChannels(json_encode([...$base, ...$extra]), (new RegionCatalogue)->resolve(7), []);
        $rows = array_column($entries, null, 'number');
        $this->assertSame([], $rows[308]['aliases']);
        $this->assertSame([], $rows[150]['aliases']);
        $this->assertSame([], $rows[151]['aliases']);
        $this->assertSame(['Unique Label'], $rows[152]['aliases']);
        $matcher = new ChannelMatcher($countries);
        foreach ([113 => 'Sky Comedy', 308 => 'Sky Cinema Comedy', 782 => 'iON Television'] as $number => $title) {
            $channel = (new Channel)->forceFill(['title' => $title, 'name' => $title, 'channel' => $number]);
            $match = $matcher->match($channel, $matcher->sourceIndex($entries, $countries->resolve([], [])), $matcher->thresholds([], []));
            $this->assertSame('auto_apply', $match['decision'], $title);
            $this->assertSame($number, $match['source']['number']);
        }
    }

    public function test_bundled_regions_resolve_without_fetching_any_reference(): void
    {
        $provider = (new SourceRegistry(new CountryRulesRepository))->provider('sky');
        Http::preventStrayRequests();
        foreach ([7, 'Granada'] as $selection) {
            $region = $provider->resolveRegion('viewersvault', '', $selection, fn () => $this->fail('Region catalogue must not fetch.'));
            $this->assertSame(7, $region['num']);
            $this->assertSame(3007, $region['services'][101]);
            $this->assertSame(6505, $region['services'][103]);
            $this->assertSame(6355, $region['services'][203]);
        }
        $this->assertArrayNotHasKey('region_url', $provider->definition('viewersvault'));
        $this->assertSame(ViewersVaultSource::IRELAND_URL, $provider->definition('viewersvault', $provider->resolveRegion('viewersvault', '', 50))['url']);
        Http::assertNothingSent();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('was not found');
        $provider->resolveRegion('viewersvault', '', 999);
    }

    public function test_one_json_fetch_is_cached_and_billing_headers_are_logged_without_credentials(): void
    {
        Storage::fake('local');
        [$context] = $this->context();
        Http::preventStrayRequests();
        Http::fake(['api.scrape.do/*' => function ($request) {
            $this->assertSame(ViewersVaultSource::UK_URL, $request['url']);
            $this->assertSame('false', $request['super']);
            $this->assertSame('false', $request['render']);

            return Http::response($this->fixture(), 200, ['Scrape.do-Request-Cost' => '1', 'Scrape.do-Remaining-Credits' => '999']);
        }]);
        $cache = new SourceCacheService;
        $config = $this->cacheConfig(['provider_source' => 'viewersvault', 'region' => '7', 'scraping_api' => 'scrapedo', 'scraping_api_key' => 'private-fixture-key']);
        $service = new SourceRefreshService(new CountryRulesRepository, $cache);
        $result = $service->refresh($config, $context);
        $this->assertFalse($result['summary']['source']['from_cache']);
        $byNumber = array_column($result['entries'], null, 'number');
        $this->assertSame('BBC One North West', $byNumber[101]['name']);
        $this->assertSame('ITV1 Granada', $byNumber[103]['name']);
        $this->assertSame('ITV1 Granada +1', $byNumber[203]['name']);
        $this->assertArrayNotHasKey(953, $byNumber);
        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($service->refresh($config, $context)['summary']['source']['from_cache']);
        }
        Http::assertSentCount(1);
        $log = $context->run->logs()->where('message', 'Source scraper request completed.')->firstOrFail();
        $this->assertSame(1, $log->context['credits_used']);
        $this->assertSame(999, $log->context['credits_remaining']);
        $this->assertStringNotContainsString('private-fixture-key', $context->run->logs()->get()->toJson());
        $this->assertSame([$cache->parsedPath($config)], Storage::disk('local')->allFiles());
    }

    public function test_malformed_or_incomplete_json_keeps_last_good_without_refetching_a_paid_200(): void
    {
        Storage::fake('local');
        [$context] = $this->context();
        $config = $this->cacheConfig(['provider_source' => 'viewersvault', 'region' => '7', 'max_retries' => 3, 'force_refresh' => true]);
        $cache = new SourceCacheService;
        $service = new SourceRefreshService(new CountryRulesRepository, $cache);
        $bad = ['<html>One moment please...</html>', '[]', '{"error":"quota"}', '[{"sid":3007,"name":"BBC One North West HD","number":953}]', '[{"sid":null,"name":"Broken","number":101}]'];
        $sequence = Http::sequence()->push($this->fixture());
        foreach ($bad as $body) {
            $sequence->push($body);
        }
        Http::fake(['*' => $sequence]);
        $good = $service->refresh($config, $context);
        $saved = Storage::disk('local')->get($cache->parsedPath($config));
        foreach ($bad as $index => $body) {
            $failed = $service->refresh($config, $context);
            $this->assertTrue($failed['summary']['source']['stale_fallback']);
            $this->assertSame($good['entries'], $failed['entries']);
            $this->assertSame($saved, Storage::disk('local')->get($cache->parsedPath($config)));
            Http::assertSentCount($index + 2);
        }
    }

    public function test_country_slots_exclusions_and_required_regional_feeds(): void
    {
        $source = new ViewersVaultSource(new CountryRulesRepository);
        $base = json_decode($this->fixture(), true);
        $extra = [
            ['sid' => 2083, 'number' => 965, 'name' => 'BBC One Wales HD'],
            ['sid' => 3015, 'number' => 968, 'name' => 'BBC Two Wales HD'],
            ['sid' => 6501, 'number' => 8039, 'name' => 'ITV1 Wales HD'],
            ['sid' => 6145, 'number' => 8102, 'name' => 'ITV1 Central West +1'],
            ['sid' => 3018, 'number' => 963, 'name' => 'BBC One Channel Islands HD'],
            ['sid' => 3062, 'number' => 8028, 'name' => 'ITV1 Channel Islands HD'],
            ['sid' => 9991, 'number' => '108 <small>(Eng, Scot, NI)</small><br>109 <small>(Wales)</small>', 'name' => 'Synthetic HD'],
            ['sid' => 9992, 'number' => '164 <small>(CI)</small><br>165 <small>(UK except CI)</small>', 'name' => 'Island Choice'],
            ['sid' => 9993, 'number' => '133 <small>(Eng (not CI))</small>', 'name' => 'Mainland Only'],
            ['sid' => 9994, 'number' => 3101, 'name' => 'Radio'],
            ['sid' => 9995, 'number' => 3006, 'name' => 'Interactive'],
        ];
        foreach ([7 => [108, 165], 32 => [109, 165], 34 => [108, 164]] as $id => [$slot,$island]) {
            $rows = $source->parseChannels(json_encode([...$base, ...$extra]), (new RegionCatalogue)->resolve($id), []);
            $byNumber = array_column($rows, null, 'number');
            $this->assertSame('Synthetic', $byNumber[$slot]['name']);
            $this->assertSame('Island Choice', $byNumber[$island]['name']);
            $this->assertArrayNotHasKey(3101, $byNumber);
            $this->assertArrayNotHasKey(3006, $byNumber);
            if ($id === 34) {
                $this->assertArrayNotHasKey(133, $byNumber);
                $this->assertArrayNotHasKey(203, $byNumber);
            }
        }
    }

    public function test_scottish_and_irish_regions_select_their_own_services(): void
    {
        $source = new ViewersVaultSource(new CountryRulesRepository);
        $regional = [2082 => 'BBC One Scotland HD', 1168 => 'STV Aberdeen HD', 1167 => 'STV Dundee HD',
            1170 => 'STV East HD', 4055 => 'STV West HD', 3063 => 'ITV1 Border Scotland HD',
            6210 => 'STV North', 6371 => 'STV Central'];
        $channels = json_decode($this->fixture(), true);
        foreach ($regional as $sid => $name) {
            $channels[] = ['sid' => $sid, 'number' => 8000, 'name' => $name];
        }
        foreach ([35 => 'STV Aberdeen', 36 => 'ITV1 Border Scotland', 37 => 'STV West', 38 => 'STV East', 39 => 'STV Dundee'] as $id => $expected) {
            $rows = array_column($source->parseChannels(json_encode($channels), ['num' => $id], []), null, 'number');
            $this->assertSame('BBC One Scotland', $rows[101]['name']);
            $this->assertSame($expected, $rows[103]['name']);
            if ($id === 36) {
                $this->assertSame('ITV1 Granada +1', $rows[203]['name']);
            } else {
                $this->assertArrayNotHasKey(203, $rows);
                $this->assertSame(in_array($id, [35, 39], true) ? 'STV North' : 'STV Central', $rows[803]['name']);
            }
        }
        $ireland = json_encode([
            ['sid' => 9991, 'number' => 101, 'name' => 'RTÉ One HD'],
            ['sid' => 1098, 'number' => 141, 'name' => 'BBC One Northern Ireland HD'],
            ['sid' => 1135, 'number' => 142, 'name' => 'BBC Two Northern Ireland HD'],
        ]);
        $rows = array_column($source->parseChannels($ireland, ['num' => 50], []), null, 'number');
        $this->assertSame('RTÉ One', $rows[101]['name']);
        $this->assertSame('BBC One Northern Ireland', $rows[141]['name']);
        $this->assertSame('BBC Two Northern Ireland', $rows[142]['name']);
    }

    public function test_closing_notes_and_conditional_position_corrections_preserve_current_slots(): void
    {
        $source = new ViewersVaultSource(new CountryRulesRepository);
        $channels = [...json_decode($this->fixture(), true),
            ['sid' => 3028, 'number' => 153, 'name' => '5Drama'],
            ['sid' => 1036, 'number' => 150, 'name' => '5Action'],
            ['sid' => 4420, 'number' => '312<br><small>(Closing 11/01/2027)</small>', 'name' => 'Movies HD'],
        ];
        $parse = fn (array $input): array => array_column($source->parseChannels(json_encode($input), ['num' => 7], []), null, 'number');
        $rows = $parse($channels);
        $this->assertSame('5Drama', $rows[150]['name']);
        $this->assertSame('5Action', $rows[153]['name']);
        $this->assertSame('Movies', $rows[312]['name']);
        foreach ($channels as &$channel) {
            if ($channel['sid'] === 3028) {
                $channel['number'] = 154;
            }
            if ($channel['sid'] === 1036) {
                $channel['number'] = 155;
            }
        }
        unset($channel);
        $rows = $parse($channels);
        $this->assertSame('5Drama', $rows[154]['name']);
        $this->assertSame('5Action', $rows[155]['name']);
        $this->assertArrayNotHasKey(150, $rows);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ambiguous');
        (new RegionCatalogue)->resolve('North West');
    }

    private function fixture(): string
    {
        return file_get_contents(dirname(__DIR__, 2).'/Fixtures/Sources/Countries/UK/SkyUK/Sources/ViewersVault/basic.json');
    }
}
