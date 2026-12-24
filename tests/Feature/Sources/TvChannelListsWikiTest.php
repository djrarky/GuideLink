<?php

namespace AppLocalPlugins\GuideLink\Tests\Feature\Sources;

require_once dirname(__DIR__).'/PluginFeatureTestCase.php';

use AppLocalPlugins\GuideLink\Services\SourceCacheService;
use AppLocalPlugins\GuideLink\Services\SourceRefreshService;
use AppLocalPlugins\GuideLink\Sources\SourceRegistry;
use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;
use AppLocalPlugins\GuideLink\Support\SourceRefreshFailed;
use AppLocalPlugins\GuideLink\Tests\Feature\PluginFeatureTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class TvChannelListsWikiTest extends PluginFeatureTestCase
{
    use RefreshDatabase;

    private function pages(): array
    {
        $file = dirname(__DIR__, 2).'/Fixtures/Sources/Countries/UK/SkyUK/Sources/TvChannelLists/basic.json';

        return json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR)['query']['pages'];
    }

    public function test_one_unrendered_request_resolves_both_articles_and_caches_only_the_lineup(): void
    {
        Storage::fake('local');
        [$context] = $this->context();
        $pages = $this->pages();
        Http::preventStrayRequests();
        Http::fake(['api.scrape.do/*' => Http::response(['query' => ['pages' => array_reverse($pages)]], 200, [
            'Scrape.do-Request-Cost' => '1',
        ])]);
        $config = $this->cacheConfig(['provider_source' => 'tvchannellists', 'region' => '7',
            'scraping_api' => 'scrapedo', 'scraping_api_key' => 'fixture-only']);
        $cache = new SourceCacheService;
        $refresh = new SourceRefreshService(new CountryRulesRepository, $cache);
        $fresh = $refresh->refresh($config, $context);
        $this->assertSame('Granada', $fresh['summary']['source']['region_name']);
        $this->assertSame('Granada', $cache->readLastGood($config)['metadata']['region_fields']['itv']);
        $this->assertSame([101, 102], array_column($fresh['entries'], 'number'));
        $this->assertTrue($refresh->refresh($config, $context)['summary']['source']['from_cache']);
        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($pages) {
            parse_str(parse_url($request['url'], PHP_URL_QUERY), $query);
            $this->assertSame('www.tvchannellists.com', parse_url($request['url'], PHP_URL_HOST));
            $this->assertSame('/wiki/api.php', parse_url($request['url'], PHP_URL_PATH));
            $this->assertSame('revisions', $query['prop']);
            $this->assertSame('main', $query['rvslots']);
            $this->assertSame('json', $query['format']);
            $this->assertSame('2', $query['formatversion']);
            $this->assertContains('content', explode('|', $query['rvprop']));
            $this->assertEqualsCanonicalizing(array_column($pages, 'title'), explode('|', $query['titles']));

            return $request['render'] === 'false' && $request['super'] === 'false';
        });
        $this->assertSame(1, $context->run->logs()->where('message', 'Source scraper request completed.')->firstOrFail()->context['credits_used']);
        $this->assertSame([$cache->parsedPath($config)], Storage::disk('local')->allFiles());
        $this->assertStringNotContainsString('wikitext', Storage::disk('local')->get($cache->parsedPath($config)));
        $this->assertFalse($cache->isFresh([...$config, 'provider_source' => 'viewersvault']));
    }

    public function test_retired_source_settings_cannot_relabel_an_old_cache_or_register_a_fallback(): void
    {
        Storage::fake('local');
        [$context] = $this->context();
        $cache = new SourceCacheService;
        $legacy = $this->cacheConfig(['provider_source' => 'viewersvault', 'region' => '7']);
        $path = $cache->writeLastGood($legacy, [
            ['number' => 101, 'name' => 'Old channel', 'category' => 'Regional', 'aliases' => []],
        ], ['fetched_at' => now()->toIso8601String()]);
        $this->assertSame('tvchannellists', $cache->config($legacy, [])['provider_source']);
        $this->assertSame('viewersvault', $cache->config([...$legacy, 'country' => 'other'], [])['provider_source']);
        $this->assertFalse(SourceRegistry::supportsCountry('sky', 'uk', 'viewersvault'));
        Http::preventStrayRequests();
        Http::fake(['www.tvchannellists.com/wiki/api.php*' => Http::response('unavailable', 502)]);
        try {
            (new SourceRefreshService(new CountryRulesRepository, $cache))->refresh($legacy, $context);
            $this->fail('A retired source must never supply a stale lineup.');
        } catch (SourceRefreshFailed $exception) {
            $this->assertStringContainsString('after 1 attempt(s)', $exception->getMessage());
        }
        Http::assertSentCount(1);
        $this->assertSame([$path], Storage::disk('local')->allFiles());
    }

    public function test_failed_or_incomplete_response_preserves_snapshot_without_retrying_or_fetching_html(): void
    {
        Storage::fake('local');
        [$context] = $this->context();
        $pages = $this->pages();
        $broken = $pages;
        $broken[1]['revisions'][0]['slots']['main']['content'] = '== Channels on electronic programme guide =='.PHP_EOL.'{|';
        $config = $this->cacheConfig(['provider_source' => 'tvchannellists', 'region' => '7', 'max_retries' => 3, 'force_refresh' => true]);
        $sequence = Http::sequence()->push(['query' => ['pages' => $pages]])->pushStatus(502)
            ->push('<html>Challenge</html>')->push(['error' => ['code' => 'limit']])
            ->push(['query' => ['pages' => [$pages[0]]]])->push(['query' => ['pages' => [$pages[1], $pages[1]]]])
            ->push(['query' => ['pages' => $broken]]);
        Http::fake(['*' => $sequence]);
        $cache = new SourceCacheService;
        $refresh = new SourceRefreshService(new CountryRulesRepository, $cache);
        $saved = $refresh->refresh($config, $context);
        $original = Storage::disk('local')->get($cache->parsedPath($config));
        for ($i = 1; $i <= 6; $i++) {
            $result = $refresh->refresh($config, $context);
            Http::assertSentCount(1 + $i);
            $this->assertTrue($result['summary']['source']['stale_fallback']);
            $this->assertSame($saved['entries'], $result['entries']);
            $this->assertSame($original, Storage::disk('local')->get($cache->parsedPath($config)));
        }
    }

    public function test_timeshift_badges_respect_the_published_service_name(): void
    {
        $pages = $this->pages();
        $pages[1]['revisions'][0]['slots']['main']['content'] .= <<<'WIKI'

        === Shopping ===
        {|class="wikitable"
        !UK
        !Logo
        !Channel name
        |-
        |672
        |{{sort|High Street TV 3|[[File:Example.svg]]}}
        |High Street TV 3 {{Res|+1}}
        |-
        |673
        |{{sort|Example+1|[[File:Example.svg]]}}
        |Example {{Res|+1}}
        |}
        WIKI;
        $registry = new SourceRegistry(new CountryRulesRepository, fn (): string => json_encode(['query' => ['pages' => $pages]], JSON_THROW_ON_ERROR));
        $names = array_column($registry->source('sky', 'tvchannellists')->channelsForRegion(7), 'name', 'number');
        $this->assertSame('High Street TV 3', $names[672]);
        $this->assertSame('Example +1', $names[673]);
    }

    public function test_irish_column_is_independent_of_uk_restrictions_and_regional_alternates(): void
    {
        $pages = $this->pages();
        $pages[1]['revisions'][0]['slots']['main']['content'] .= <<<'WIKI'

        === News ===
        {| class="wikitable"
        !colspan="2"|EPG
        !rowspan="2"|Logo
        !rowspan="2"|Channel name
        !rowspan="2"|Notes
        |-
        !UK
        !Ire
        |-
        |rowspan="2" colspan="2"|501<br>(Irish adverts)
        |
        |Morning
        |rowspan="2"|Labelled News
        |-
        |
        |Evening
        |}
        ===Regional & Interactive===
        {| class="wikitable"
        ! UK
        ! Excl.
        ! Channel name
        |-
        |970
        |
        |BBC Red Button 1
        |}
        WIKI;
        $raw = json_encode(['query' => ['pages' => $pages]], JSON_THROW_ON_ERROR);
        $calls = 0;
        $registry = new SourceRegistry(new CountryRulesRepository, function () use (&$calls, $raw): string {
            $calls++;

            return $raw;
        });
        $source = $registry->source('sky', 'tvchannellists');
        $uk = $source->region('Granada');
        $this->assertSame('Network', $uk['bbc_two']);
        $this->assertSame('North West', $uk['bbc_one']);
        $ukNames = array_column($source->channelsForRegion(7), 'name', 'number');
        $this->assertSame('BBC Red Button 1', $ukNames[970]);
        $names = array_column($source->channelsForRegion(50), 'name', 'number');
        $this->assertSame([101 => 'RTÉ One', 141 => 'BBC One', 142 => 'BBC Two', 501 => 'News'], $names);
        $this->assertSame($ukNames, array_column($source->channelsForRegion('Granada'), 'name', 'number'));
        $this->assertSame(1, $calls);
    }
}
