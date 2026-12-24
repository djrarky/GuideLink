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

    public function test_one_unrendered_request_includes_the_articles_and_templates_and_caches_only_the_lineup(): void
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
            $titles = explode('|', $query['titles']);
            $this->assertCount(36, array_unique($titles));
            $this->assertSame([], array_diff([...array_column($pages, 'title'), 'Template:SpF1', 'Template:Movies24+', 'Template:CinFamily'], $titles));
            $this->assertSame('1', $query['redirects']);

            return $request['render'] === 'false' && $request['super'] === 'false';
        });
        $this->assertSame(1, $context->run->logs()->where('message', 'Source scraper request completed.')->firstOrFail()->context['credits_used']);
        $this->assertSame([$cache->parsedPath($config)], Storage::disk('local')->allFiles());
        $this->assertStringNotContainsString('wikitext', Storage::disk('local')->get($cache->parsedPath($config)));
        $this->assertFalse($cache->isFresh([...$config, 'provider_source' => 'viewersvault']));
    }

    private function lineup(string $channels, array $names, string $changes = '', array $redirects = [], int $region = 7): array
    {
        $pages = $this->pages();
        $pages[1]['revisions'][0]['slots']['main']['content'] .= "\n===Movies===\n{|\n!UK\n!Ire\n!Logo\n!Channel name\n|-\n".$channels."\n|}";
        if ($changes !== '') {
            $content = &$pages[2]['revisions'][0]['slots']['main']['content'];
            $content = str_replace('|??/??/??||||||999||Example||Temporary rename||||Example special', $changes, $content);
        }
        foreach ($names as $name => $label) {
            $pages[] = ['title' => 'Template:'.$name, 'revisions' => [['slots' => ['main' => [
                'contentmodel' => 'wikitext',
                'content' => "Outside<onlyinclude>\n".$label."\n</onlyinclude>\n[[Template:Logo]]",
            ]]]]];
        }
        $body = json_encode(['query' => compact('pages', 'redirects')], JSON_THROW_ON_ERROR);
        $registry = new SourceRegistry(new CountryRulesRepository, fn () => $body);

        return array_column($registry->source('sky', 'tvchannellists')->channelsForRegion($region), null, 'number');
    }

    public function test_template_title_and_permanent_alias_follow_the_service_across_quality_variants_and_redirects(): void
    {
        $rows = $this->lineup(<<<'WIKI'
        |407
        |407
        |{{sort|Sky Sports F1|{{SpF1Logo}}}}
        |{{SpF1}}{{Res|UHD}}
        |-
        |857
        |857
        |{{sort|Sky Sports F1|{{SpF1Logo}}}}
        |{{SpF1}}{{Res|HD}}
        |-
        |315
        |315
        |{{sort|Movies24+|{{Movies24+Logo}}}}
        |{{Movies24+}}{{Res|SD}}
        |-
        |354
        |354
        |{{sort|Clubland|{{ClublandLogo}}}}
        |{{Clubland}}{{Res|SD}}
        WIKI, [
            'SpF1' => "Sky Sports Darts <sup>[[Template:SpF1|e]]</sup>\n<br><small>''(Sky Sports F1)''</small>",
            'Movies24Plus' => 'Christmas 24+ <br><small>(Movies 24+)</small>',
            'Clubland' => 'NOW Christmas <small>(Clubland TV)</small>',
        ], redirects: [['from' => 'Template:Movies24+', 'to' => 'Template:Movies24Plus']]);
        $this->assertSame('Sky Sports Darts UHD', $rows[407]['name']);
        $this->assertTrue($rows[407]['uhd']);
        $this->assertSame('Sky Sports Darts', $rows[857]['name']);
        $this->assertSame(['Sky Sports F1'], $rows[407]['aliases']);
        $this->assertSame(['Sky Sports F1'], $rows[857]['aliases']);
        $this->assertSame('Christmas 24+', $rows[315]['name']);
        $this->assertSame(['Movies 24+'], $rows[315]['aliases']);
        $this->assertSame('NOW Christmas', $rows[354]['name']);
        $this->assertSame(['Clubland TV', 'Clubland'], $rows[354]['aliases']);
        $this->assertArrayNotHasKey('_sort_alias', $rows[354]);
    }

    public function test_only_the_first_applicable_return_can_supply_a_lagging_template_current_name(): void
    {
        $channels = <<<'WIKI'
        |304
        |304
        |{{sort|Sky Cinema Family|{{Logo}}}}
        |{{CinFamily}}{{Res|HD}}
        |-
        |306
        |306
        |{{sort|Sky Cinema Action|{{Logo}}}}
        |{{CinAction}}{{Res|HD}}
        WIKI;
        $names = ['CinFamily' => 'Sky Cinema Family', 'CinAction' => 'Sky Cinema Action'];
        $changes = <<<'WIKI'
        |27/12/39||UK||{{SkyGlass}}||304||Other platform||Reversion||||Sky Cinema Family
        |-
        |rowspan="2"|27/12/39||rowspan="2"|UK||rowspan="2"|{{SkyQ}}||304||Sky Cinema Shaun the Sheep {{Res|HD}}||rowspan="2" bgcolor="#ffc299"|Reversion||||Sky Cinema Family {{Res|HD}}
        |-
        |306||Sky Cinema Indiana Jones {{Res|HD}}||||Sky Cinema Action {{Res|HD}}
        |-
        |30/12/39||||||306||Sky Cinema Action||Temporary rename||||Sky Cinema Batman
        |-
        |01/01/40||||||306||Sky Cinema Batman||Reversion||||Sky Cinema Action
        WIKI;
        $rows = $this->lineup($channels, $names, $changes);
        $this->assertSame('Sky Cinema Shaun the Sheep', $rows[304]['name']);
        $this->assertSame(['Sky Cinema Family'], $rows[304]['aliases']);
        $this->assertSame('Sky Cinema Indiana Jones', $rows[306]['name']);
        $this->assertSame(['Sky Cinema Action'], $rows[306]['aliases']);
        $irish = $this->lineup($channels, $names, $changes, region: 50);
        $this->assertSame('Sky Cinema Family', $irish[304]['name']);
        $this->assertSame('Sky Cinema Action', $irish[306]['name']);
    }

    public function test_future_names_are_only_aliases_and_cannot_steal_a_current_service(): void
    {
        $channels = "|306\n|306\n|{{sort|Sky Cinema Action|{{Logo}}}}\n|{{CinAction}}";
        $names = ['CinAction' => 'Sky Cinema Action'];
        $changes = '|30/12/39||||||306||Sky Cinema Action||Temporary rename||||Sky Cinema Batman';
        $rows = $this->lineup($channels, $names, $changes);
        $this->assertSame('Sky Cinema Action', $rows[306]['name']);
        $this->assertSame(['Sky Cinema Batman'], $rows[306]['aliases']);
        foreach (['BBC One', 'Sky Cinema ??', 'Sky Cinema Action {{Res|+1}}'] as $invalid) {
            $row = $this->lineup($channels, $names, str_replace('Sky Cinema Batman', $invalid, $changes))[306];
            $this->assertSame([], $row['aliases']);
        }
        foreach (['01/01/20', '??/01/39', '32/01/39'] as $date) {
            $row = $this->lineup($channels, $names, "|{$date}||||||306||Sky Cinema Batman||Reversion||||Sky Cinema Action")[306];
            $this->assertSame('Sky Cinema Action', $row['name']);
        }
    }

    public function test_two_claims_on_a_seasonal_name_are_withheld_from_both_slots(): void
    {
        $rows = $this->lineup("|304\n|304\n|\n|Family\n|-\n|306\n|306\n|\n|Action", [], <<<'WIKI'
        |27/12/39||||||304||Family||Temporary rename||||Special
        |-
        |27/12/39||||||306||Action||Temporary rename||||Special
        WIKI);
        $this->assertSame([], $rows[304]['aliases']);
        $this->assertSame([], $rows[306]['aliases']);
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
        $missing = $pages;
        $channelText = &$missing[1]['revisions'][0]['slots']['main']['content'];
        $channelText = str_replace('BBC One {{Res|HD}}', '{{SpF1}}{{Res|HD}}', $channelText);
        $invalid = $missing;
        $invalid[] = ['title' => 'Template:SpF1', 'revisions' => [['slots' => ['main' => [
            'contentmodel' => 'wikitext', 'content' => '<onlyinclude>{{Nested}}</onlyinclude>',
        ]]]]];
        $noChanges = $pages;
        $noChanges[2]['revisions'][0]['slots']['main']['content'] = '<onlyinclude>{|
        !Unexpected header
        |}</onlyinclude>';
        $config = $this->cacheConfig(['provider_source' => 'tvchannellists', 'region' => '7', 'max_retries' => 3, 'force_refresh' => true]);
        $sequence = Http::sequence()->push(['query' => ['pages' => $pages]])->pushStatus(502)
            ->push('<html>Challenge</html>')->push(['error' => ['code' => 'limit']])
            ->push(['query' => ['pages' => [$pages[0]]]])->push(['query' => ['pages' => [$pages[1], $pages[1]]]])
            ->push(['query' => ['pages' => $broken]])->push(['query' => ['pages' => $missing]])
            ->push(['query' => ['pages' => $invalid]])->push(['query' => ['pages' => array_slice($pages, 0, 2)]])
            ->push(['query' => ['pages' => $noChanges]]);
        Http::fake(['*' => $sequence]);
        $cache = new SourceCacheService;
        $refresh = new SourceRefreshService(new CountryRulesRepository, $cache);
        $saved = $refresh->refresh($config, $context);
        $original = Storage::disk('local')->get($cache->parsedPath($config));
        for ($i = 1; $i <= 10; $i++) {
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
