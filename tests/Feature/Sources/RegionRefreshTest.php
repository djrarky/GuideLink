<?php

namespace AppLocalPlugins\GuideLink\Tests\Feature\Sources;

require_once dirname(__DIR__).'/PluginFeatureTestCase.php';

use AppLocalPlugins\GuideLink\Services\ParsedSourceLoader;
use AppLocalPlugins\GuideLink\Services\SourceCacheService;
use AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support\RegionParser;
use AppLocalPlugins\GuideLink\Tests\Feature\PluginFeatureTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;

class RegionRefreshTest extends PluginFeatureTestCase
{
    use RefreshDatabase;

    public function test_channel_four_and_its_timeshift_use_independent_fields_and_require_a_valid_main_slot(): void
    {
        [$context] = $this->context();
        $loader = new ParsedSourceLoader(new SourceCacheService);
        $region = (new RegionParser($this->reference()))->resolve(7);
        $this->assertSame('North', $region['ch4']);
        $this->assertSame('North', $region['ch4_plus1']);
        $region['ch4_plus1'] = 'Midlands';
        $snapshot = ['path' => 'fixture', 'metadata' => ['region_name' => 'Granada', 'region_fields' => $region], 'entries' => [
            ['number' => 104, 'name' => 'Channel 4', 'category' => 'Entertainment', 'aliases' => []],
            ['number' => 204, 'name' => 'Channel 4 +1', 'category' => 'Entertainment', 'aliases' => []],
            ['number' => 974, 'name' => 'Channel 4', 'category' => 'Regional', 'aliases' => []],
        ]];
        $map = [104 => '104.uk', 204 => '204.uk', 974 => '974.uk'];
        $load = fn (array $data, array $guide) => array_column($loader->entries([], $context, $guide, [], $data), 'regional_names', 'number');
        $this->assertSame([
            104 => ['Channel 4 North'],
            204 => ['Channel 4 +1 Midlands', 'Channel 4 Midlands +1'],
        ], $load($snapshot, $map));
        unset($snapshot['metadata']['region_fields']['ch4_plus1']);
        $this->assertSame([104 => ['Channel 4 North']], $load($snapshot, $map));
        unset($map[104]);
        $this->assertSame([], $load($snapshot, $map));
    }

    public function test_main_services_use_their_own_region_columns_and_leave_alternates_alone(): void
    {
        [$context] = $this->context();
        $loader = new ParsedSourceLoader(new SourceCacheService);
        $region = (new RegionParser($this->reference()))->resolve(7);
        $snapshot = ['path' => 'fixture', 'metadata' => ['region_name' => 'Granada', 'region_fields' => $region], 'entries' => [
            ['number' => 101, 'name' => 'BBC One', 'category' => 'Entertainment', 'aliases' => []],
            ['number' => 102, 'name' => 'BBC Two', 'category' => 'Entertainment', 'aliases' => []],
            ['number' => 103, 'name' => 'ITV1', 'category' => 'Entertainment', 'aliases' => []],
            ['number' => 203, 'name' => 'ITV1 +1', 'category' => 'Entertainment', 'aliases' => []],
            ['number' => 951, 'name' => 'BBC One London', 'category' => 'Regional', 'aliases' => []],
            ['number' => 973, 'name' => 'ITV1 +1 London', 'category' => 'Regional', 'aliases' => []],
        ]];
        $map = [101 => 'bbc.one', 102 => 'bbc.two', 103 => 'itv', 203 => 'itv.plus', 951 => 'bbc.london', 973 => 'itv.london.plus'];
        $load = fn (array $data) => array_column($loader->entries([], $context, $map, [], $data), 'regional_names', 'number');
        $expected = [
            101 => ['BBC One North West'],
            103 => ['ITV1 Granada', 'ITV Granada'],
            203 => ['ITV1 +1 Granada', 'ITV1 Granada +1', 'ITV +1 Granada', 'ITV Granada +1'],
        ];
        $this->assertSame($expected, $load($snapshot));
        $snapshot['entries'][0]['name'] = 'BBC One NW';
        // ITV1 and ITV1 +1 can carry different regional news.
        $snapshot['metadata']['region_fields']['itv'] = 'Border';
        $expected[103] = ['ITV1 Border', 'ITV Border'];
        $snapshot['entries'][3]['name'] = 'ITV1 Granada +1';
        $this->assertSame($expected, $load($snapshot));

        // A bare alternate must never acquire the selected region.
        $snapshot['entries'][4]['name'] = 'BBC One';
        $snapshot['entries'][5]['name'] = 'ITV1 +1';
        $this->assertSame($expected, $load($snapshot));
        $snapshot['entries'][0]['name'] = 'BBC One';
        $snapshot['entries'][3]['name'] = 'ITV1 +1';
        foreach (['Network', ''] as $field) {
            $snapshot['metadata']['region_fields']['bbc_one'] = $field;
            $snapshot['metadata']['region_fields']['itv_plus1'] = $field;
            $this->assertSame([103 => $expected[103]], $load($snapshot));
        }
        unset($snapshot['metadata']['region_fields']['itv_plus1']);
        $this->assertSame([103 => $expected[103]], $load($snapshot));
        unset($snapshot['metadata']['region_fields']);
        $this->assertSame([103 => ['ITV1 Granada', 'ITV Granada']], $load($snapshot));
    }

    public function test_tv_channel_lists_summary_handles_wrapped_country_headings(): void
    {
        $html = <<<'HTML'
        <div class="mw-heading"><h2>Wales</h2></div>
        <table class="wikitable"><tr><th>Region #</th><th>Sky region</th><th>BBC One</th><th>ITV1 HD</th></tr>
        <tr><td>32</td><td>Wales</td><td>Wales</td><td>Wales</td></tr></table>
        HTML;
        $region = (new RegionParser($html))->resolve(32);
        $this->assertSame('Wales', $region['country']);
    }

    public function test_numbered_reference_resolves_by_number_name_and_unique_feed(): void
    {
        $regions = new RegionParser($this->reference());
        foreach ([7, '7', ' Granada ', 'north west'] as $query) {
            $region = $regions->resolve($query);
            $this->assertSame(7, $region['num']);
            $this->assertSame('England', $region['country']);
            $this->assertSame('North West', $region['bbc_one']);
            $this->assertSame('Granada', $region['itv']);
        }
        $this->assertSame('Scotland', $regions->resolve(35)['country']);
        $this->assertSame('Border Scotland', $regions->resolve(36)['itv']);
    }

    public function test_equivalent_regional_rows_can_share_a_name(): void
    {
        $row = '<tr><td>10</td><td>Meridian East</td><td>South East</td></tr>';
        $html = '<h3>England</h3><table class="wikitable"><tr><th>Region #</th><th>Sky region</th><th>BBC One</th></tr>'
            .$row.str_replace('10', '11', $row).'</table>';
        $regions = new RegionParser($html);
        $this->assertSame('South East', $regions->resolve('Meridian East')['bbc_one']);
        $this->assertSame(11, $regions->resolve(11)['num']);
    }

    public function test_shared_bbc_area_is_ambiguous(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ambiguous');
        (new RegionParser($this->reference()))->resolve('Scotland');
    }

    public function test_duplicate_region_numbers_are_rejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('duplicate Sky region [7]');
        new RegionParser(str_replace('<td>1</td>', '<td>7</td>', $this->reference()));
    }

    public function test_unknown_region_does_not_pick_the_first_row(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Sky region [999] was not found');
        (new RegionParser($this->reference()))->resolve(999);
    }

    private function reference(): string
    {
        return file_get_contents(dirname(__DIR__, 2).'/Fixtures/Regions/sky-numbered-reference.html');
    }
}
