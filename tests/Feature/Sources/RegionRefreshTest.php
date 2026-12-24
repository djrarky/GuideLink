<?php

namespace AppLocalPlugins\GuideLink\Tests\Feature\Sources;

require_once dirname(__DIR__).'/PluginFeatureTestCase.php';

use AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support\RegionParser;
use AppLocalPlugins\GuideLink\Tests\Feature\PluginFeatureTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;

class RegionRefreshTest extends PluginFeatureTestCase
{
    use RefreshDatabase;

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
