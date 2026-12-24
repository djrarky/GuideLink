<?php

namespace AppLocalPlugins\GuideLink\Tests\Feature\Sources;

require_once dirname(__DIR__).'/PluginFeatureTestCase.php';

use App\Models\Channel;
use AppLocalPlugins\GuideLink\Services\ChannelMatcher;
use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;
use AppLocalPlugins\GuideLink\Tests\Feature\PluginFeatureTestCase;

class MatchingSafetyTest extends PluginFeatureTestCase
{
    public function test_previous_sky_titles_match_the_same_service_when_confirmed_by_guide_labels(): void
    {
        $countries = new CountryRulesRepository;
        $matcher = new ChannelMatcher($countries);
        $rules = $countries->resolve(['country' => 'uk'], []);
        $cases = [
            139 => ['Crime+Investigation', 'Crime + Investigation', 'Crime+Inv HD'],
            303 => ['Sky Cinema Animation', 'Sky Cinema Hits', 'SkyAnimationHD'],
            307 => ['Sky Cinema Favourites', 'Sky Cinema Greats', 'Favourites HD'],
            323 => ['Great! Christmas +1', 'Great! Romance+1', 'Great! Xmas+1'],
            354 => ['NOW Christmas', 'Clubland', 'NOW XMAS'],
            412 => ['Sky Sports NFL', 'Sky Sports Action', 'SkySp NFL HD'],
        ];
        $entries = [];
        foreach ($cases as $number => [$previous, $current, $guide]) {
            $entries[] = ['number' => $number, 'name' => $current, 'stream_id' => $number.'.uk',
                'category' => 'Entertainment', 'aliases' => [$guide], 'guide_valid' => true];
        }
        $index = $matcher->sourceIndex($entries, $rules);
        foreach ($cases as $number => [$previous, $current]) {
            $channel = (new Channel)->forceFill(['title_custom' => $previous, 'name_custom' => $previous,
                'channel' => $number, 'stream_id_custom' => $number.'.uk']);
            $result = $matcher->match($channel, $index, $matcher->thresholds([], []));
            $this->assertSame('fingerprint', $result['decision'], $previous);
            $this->assertSame($current, $result['source']['name']);
        }

        foreach ([323 => 'Great! Christmas', 139 => 'Crime + Investigation +1', 307 => 'Sky Cinema Animation'] as $number => $wrong) {
            $channel = (new Channel)->forceFill(['title_custom' => $wrong, 'channel' => $number, 'stream_id_custom' => $number.'.uk']);
            $this->assertSame('needs_review', $matcher->match($channel, $index, $matcher->thresholds([], []))['decision'], $wrong);
        }
    }

    public function test_provider_prefixes_use_normal_name_and_fingerprint_matching(): void
    {
        foreach (['US: Discovery Channel', 'CA: Discovery Channel', 'UK: Discovery Channel'] as $title) {
            foreach (['', 'discovery.uk'] as $streamId) {
                $result = $this->match(['title' => $title, 'stream_id' => $streamId, 'channel' => 125]);
                $this->assertSame($streamId === '' ? 'auto_apply' : 'fingerprint', $result['decision']);
                $this->assertSame('discovery.uk', $result['source']['stream_id']);
            }
        }
    }

    public function test_only_a_separate_trailing_backup_marker_is_ignored_after_quality_badges(): void
    {
        $countries = new CountryRulesRepository;
        foreach (['(BK)', '(bk) HD', '(BK) ᴴᴰ ◉'] as $suffix) {
            $result = $this->match(['title' => 'UK: Discovery Channel '.$suffix]);
            $this->assertSame('auto_apply', $result['decision']);
            $this->assertSame('discovery.uk', $result['source']['stream_id']);
        }
        $alias = $this->match(['title' => 'DISC CHNL (BK) HD'], ['DISC CHNL' => [5 => 'Provider names']]);
        $this->assertSame('auto_apply', $alias['decision']);
        $this->assertSame([5 => 'Provider names'], $alias['alias_sets']);

        foreach (['BK News', 'News BK', 'News(BK)', 'News (BK) Extra', '(BK)'] as $name) {
            $this->assertSame(strtoupper($name), $countries->normalize($name));
        }
        foreach (['Discovery Channel 2', 'Discovery Channel +1'] as $name) {
            $result = $this->match(['title' => $name.' (BK) HD']);
            $this->assertNotContains($result['decision'], ['auto_apply', 'fingerprint']);
        }
    }

    public function test_explicit_aliases_allow_different_digits_but_keep_timeshift_guards(): void
    {
        foreach (['DISC CHNL' => 'auto_apply', 'DISC CHNL +1' => 'needs_review', 'DISC CHNL 2' => 'auto_apply'] as $alias => $decision) {
            $result = $this->match(['title' => $alias], [$alias => [5 => 'Provider names']]);
            $this->assertSame($decision, $result['decision']);
            $this->assertSame([5 => 'Provider names'], $result['alias_sets']);
        }
        foreach (['DISC CHNL 2', 'Discovery Channel 2', 'Discovery Channel +1'] as $title) {
            $automatic = $this->match(['title' => $title]);
            $this->assertNotContains($automatic['decision'], ['auto_apply', 'fingerprint'], $title);
        }
        $result = $this->match(['title' => 'US: DISC CHNL'], ['DISC CHNL' => [5 => 'Provider names']]);
        $this->assertSame('auto_apply', $result['decision']);
    }

    public function test_id_timeshift_alias_keeps_its_channel_identity(): void
    {
        $countries = new CountryRulesRepository;
        $rules = $countries->resolve([], []);
        $matcher = new ChannelMatcher($countries);
        $source = [[
            'number' => 254, 'name' => 'Investigation Discovery +1', 'category' => 'Entertainment',
            'aliases' => ['ID +1'], 'stream_id' => '254.uk', 'guide_valid' => true,
        ]];
        $thresholds = $matcher->thresholds([], []);
        $index = $matcher->sourceIndex($source, $rules, $thresholds);
        foreach (['', '254.uk'] as $streamId) {
            $channel = (new Channel)->forceFill(['title' => 'UK: ID +1 ◉', 'channel' => 254, 'stream_id' => $streamId]);
            $result = $matcher->match($channel, $index, $thresholds);
            $this->assertContains($result['decision'], ['auto_apply', 'fingerprint']);
            $this->assertSame('254.uk', $result['source']['stream_id']);
        }
    }

    public function test_international_channels_keep_ambiguity_timeshift_and_guide_checks(): void
    {
        $countries = new CountryRulesRepository;
        $rules = $countries->resolve([], []);
        $matcher = new ChannelMatcher($countries);
        $thresholds = $matcher->thresholds([], []);
        $source = [[
            'number' => 737, 'name' => 'GEO TV', 'category' => 'International',
            'aliases' => [], 'stream_id' => '737.uk', 'guide_valid' => true,
        ]];
        $channel = (new Channel)->forceFill(['title' => 'PK: GEO TV']);
        $ambiguous = [...$source, [...$source[0], 'number' => 738, 'stream_id' => '738.uk']];
        $result = $matcher->match($channel, $matcher->sourceIndex($ambiguous, $rules), $thresholds);
        $this->assertSame('needs_review', $result['decision']);
        $this->assertSame('Name identifies more than one source channel.', $result['review_reason']);
        foreach (['PK: GEO TV +1', 'PK: GEO TV 2', 'PK: Completely Unrelated Station'] as $title) {
            $channel->forceFill(['title' => $title]);
            $result = $matcher->match($channel, $matcher->sourceIndex($source, $rules), $thresholds);
            $this->assertNotContains($result['decision'], ['auto_apply', 'fingerprint'], $title);
        }
        $source[0]['guide_valid'] = false;
        $channel->forceFill(['title' => 'PK: GEO TV']);
        $result = $matcher->match($channel, $matcher->sourceIndex($source, $rules), $thresholds);
        $this->assertSame('needs_review', $result['decision']);
    }

    public function test_regional_fallback_uses_unique_main_lineup_feed_not_lowest_number(): void
    {
        $countries = new CountryRulesRepository;
        $rules = $countries->resolve([], []);
        $matcher = new ChannelMatcher($countries);
        $thresholds = $matcher->thresholds([], []);
        $source = [
            ['number' => 901, 'name' => 'BBC One North West', 'category' => 'Entertainment', 'aliases' => [], 'stream_id' => 'bbc.nw', 'guide_valid' => true],
            ['number' => 101, 'name' => 'BBC One Yorkshire', 'category' => 'Regional', 'aliases' => [], 'stream_id' => 'bbc.yorks', 'guide_valid' => true],
        ];
        foreach (['UK: BBC 1 HD ◉', 'UK: BBC 1 4K ◉', 'UK: BBC 1 HEVC HD', 'UK: BBC 1 HEVC 4K'] as $name) {
            $channel = (new Channel)->forceFill(['title' => $name]);
            $result = $matcher->match($channel, $matcher->sourceIndex($source, $rules), $thresholds);
            $this->assertSame('auto_apply', $result['decision']);
            $this->assertSame('bbc.nw', $result['source']['stream_id']);
        }
        $channel = (new Channel)->forceFill(['title' => 'UK: BBC One Yorkshire HD']);
        $result = $matcher->match($channel, $matcher->sourceIndex($source, $rules), $thresholds);
        $this->assertSame('bbc.yorks', $result['source']['stream_id']);
        $channel->forceFill(['title' => 'UK: BBC One']);
        foreach (['Regional', 'Entertainment', ''] as $category) {
            $source[0]['category'] = $category;
            $source[1]['category'] = $category;
            $result = $matcher->match($channel, $matcher->sourceIndex($source, $rules), $thresholds);
            $this->assertSame('needs_review', $result['decision']);
        }
    }

    public function test_numbered_timeshift_regional_and_ambiguous_names_remain_distinct(): void
    {
        $countries = new CountryRulesRepository;
        $rules = $countries->resolve([], []);
        $matcher = new ChannelMatcher($countries);
        $thresholds = $matcher->thresholds([], []);
        $entries = [];
        foreach (['BBC One', 'BBC One +1', 'BBC Two', 'ITV1 Yorkshire', 'ITV1 Granada'] as $i => $name) {
            $entries[] = [
                'number' => 101 + $i, 'name' => $name, 'category' => 'Entertainment',
                'aliases' => ['Shared provider name'], 'stream_id' => 'guide.'.$i, 'guide_valid' => true,
            ];
        }
        $index = $matcher->sourceIndex($entries, $rules, $thresholds);
        foreach (['UK: BBC One HD' => 101, 'BBC 1 +1' => 102, 'BBC Two' => 103, 'ITV1 Granada HD' => 105] as $title => $number) {
            $channel = new Channel;
            $channel->forceFill(['title' => $title]);
            $result = $matcher->match($channel, $index, $thresholds);
            $this->assertSame('auto_apply', $result['decision'], $title);
            $this->assertSame($number, $result['source']['number'], $title);
        }
        foreach (['Shared provider name', 'BBC One +2', 'ITV1', '完全不同的頻道'] as $title) {
            $channel = new Channel;
            $channel->forceFill(['title' => $title]);
            $result = $matcher->match($channel, $index, $thresholds);
            $this->assertNotContains($result['decision'], ['auto_apply', 'fingerprint'], $title);
        }
    }

    public function test_explicit_aliases_can_map_rebranded_names_without_changing_timeshifts(): void
    {
        $countries = new CountryRulesRepository;
        $rules = $countries->resolve([], []);
        $matcher = new ChannelMatcher($countries);
        foreach (['Sky Max' => 'Sky One', 'Movies4Men' => 'GREAT! Action', 'Now 90s' => 'Now 90s & 00s'] as $old => $current) {
            $key = $countries->normalize($old, $rules);
            $source = [['number' => 106, 'name' => $current, 'category' => 'Test', 'aliases' => [],
                'stream_id' => '106.uk', 'guide_valid' => true,
                'profile_aliases' => [$key => [1 => 'Imported']]]];
            $result = $matcher->match((new Channel)->forceFill(['title' => $old]), $matcher->sourceIndex($source, $rules), $matcher->thresholds([], []));
            $this->assertSame('auto_apply', $result['decision'], $old);
            $this->assertSame('106.uk', $result['source']['stream_id']);
            $plusKey = $countries->normalize($old.' +1', $rules);
            $source[0]['profile_aliases'] = [$plusKey => [1 => 'Imported']];
            $result = $matcher->match((new Channel)->forceFill(['title' => $old.' +1']), $matcher->sourceIndex($source, $rules), $matcher->thresholds([], []));
            $this->assertSame('needs_review', $result['decision']);
        }
        $this->assertSame('SKY MAX', $countries->normalize('Sky Max', $rules));
    }

    public function test_selected_aliases_work_in_composite_regional_and_spaced_names_without_erasing_ambiguity(): void
    {
        $countries = new CountryRulesRepository;
        $rules = $countries->resolve([], []);
        $matcher = new ChannelMatcher($countries);
        $entries = [];
        foreach (['WATCH' => 'U&W', 'SKY CINEMA SELECT' => 'Sky Cinema Animation', 'ARY FAMILY' => 'ARY Digital'] as $alias => $name) {
            $number = count($entries) + 1;
            $entries[] = ['number' => $number, 'name' => $name, 'category' => 'Test', 'aliases' => [],
                'stream_id' => $number.'.uk', 'guide_valid' => true, 'profile_aliases' => [$alias => [7 => 'Imported']]];
        }
        $index = $matcher->sourceIndex($entries, $rules);
        foreach (['UK: W! - WATCH 4K' => '1.uk', 'UK: SKY CINEMA SELECT/FEEL GOOD HD' => '2.uk',
            'PK: ARY FAMILY EU' => '3.uk', 'SKYCINEMASELECT' => '2.uk'] as $title => $id) {
            $result = $matcher->match((new Channel)->forceFill(['title' => $title]), $index, $matcher->thresholds([], []));
            $this->assertSame('auto_apply', $result['decision'], $title);
            $this->assertSame($id, $result['source']['stream_id']);
            $this->assertSame([7 => 'Imported'], $result['alias_sets']);
        }
        foreach (['WATCH / ARY FAMILY', 'WATCH / Something +1', 'ARY FAMILY EU +1'] as $title) {
            $result = $matcher->match((new Channel)->forceFill(['title' => $title]), $index, $matcher->thresholds([], []));
            $this->assertNotContains($result['decision'], ['auto_apply', 'fingerprint'], $title);
        }
    }

    public function test_fingerprints_do_not_override_numbered_or_timeshift_identity_conflicts(): void
    {
        foreach (['Discovery Channel +1', 'Discovery Channel 2'] as $title) {
            $result = $this->match(['title' => $title, 'channel' => 125, 'stream_id' => 'discovery.uk']);
            $this->assertSame('needs_review', $result['decision']);
            $this->assertStringContainsString('Fingerprint conflicts', $result['review_reason']);
        }
        $alias = ['DISC CHNL 2' => [5 => 'Provider names']];
        $this->assertSame('fingerprint', $this->match(['title' => 'DISC CHNL 2', 'channel' => 125, 'stream_id' => 'discovery.uk'], $alias)['decision']);
        $alias = ['DISC CHNL +1' => [5 => 'Provider names']];
        $this->assertSame('needs_review', $this->match(['title' => 'DISC CHNL +1', 'channel' => 125, 'stream_id' => 'discovery.uk'], $alias)['decision']);
    }

    public function test_fingerprints_do_not_override_names_identifying_another_service(): void
    {
        $countries = new CountryRulesRepository;
        $rules = $countries->resolve([], []);
        $matcher = new ChannelMatcher($countries);
        $entries = [];
        foreach (['Discovery Channel', 'History Channel'] as $i => $name) {
            $entries[] = ['number' => 101 + $i, 'name' => $name, 'category' => 'Test', 'aliases' => [], 'stream_id' => 'guide.'.$i, 'guide_valid' => true];
        }
        $channel = (new Channel)->forceFill(['title' => 'History Channel', 'channel' => 101, 'stream_id' => 'guide.0']);
        $result = $matcher->match($channel, $matcher->sourceIndex($entries, $rules), $matcher->thresholds([], []));
        $this->assertSame('needs_review', $result['decision']);
        $this->assertStringContainsString('another source channel', $result['review_reason']);
    }

    public function test_guide_fallback_keeps_structured_matches_but_cannot_use_fuzzy_matches(): void
    {
        $countries = new CountryRulesRepository;
        $rules = $countries->resolve([], []);
        $matcher = new ChannelMatcher($countries);
        $thresholds = $matcher->thresholds([], []);
        $source = ['number' => 125, 'name' => 'Discovery Channel', 'category' => '', 'aliases' => [], 'guide_valid' => true];
        $mainIndex = $matcher->sourceIndex([$source], $rules, $thresholds);
        $guideIndex = $matcher->sourceIndex([[...$source, 'guide_only' => true]], $rules, $thresholds);

        foreach (['Discovery Channel', 'Discovery Chann'] as $title) {
            $channel = (new Channel)->forceFill(['title' => $title, 'name' => $title]);
            $result = $matcher->match($channel, $guideIndex, $thresholds);
            $this->assertSame('auto_apply', $result['decision'], $title);
            $this->assertLessThanOrEqual(3, $result['tier']);
            $this->assertStringStartsWith('guide:', $result['matched_on']);
        }
        $channel = (new Channel)->forceFill(['title' => 'Discovry Channel', 'name' => 'Discovry Channel']);
        $fuzzy = $matcher->match($channel, $mainIndex, $thresholds);
        $this->assertSame(4, $fuzzy['tier']);
        $this->assertSame(125, $fuzzy['source']['number']);
        $fallback = $matcher->match($channel, $guideIndex, $thresholds);
        $this->assertSame('unmatched', $fallback['decision']);
        $this->assertNull($fallback['source']);
    }

    public function test_guide_only_red_button_initials_do_not_collapse_numbered_or_unnumbered_feeds(): void
    {
        $countries = new CountryRulesRepository;
        $matcher = new ChannelMatcher($countries);
        $thresholds = $matcher->thresholds([], []);
        $index = $matcher->sourceIndex([[
            'number' => 970, 'name' => 'BBC RB 1 HD', 'category' => 'Other', 'aliases' => [],
            'stream_id' => '970.uk', 'guide_valid' => true, 'guide_only' => true,
        ]], $countries->resolve([], []), $thresholds);
        foreach (['', ...range(1, 24)] as $number) {
            $title = trim('UK: BBC RED BUTTON '.$number).' ᴿᴬᵂ';
            $channel = (new Channel)->forceFill(['title' => $title, 'name' => $title]);
            $result = $matcher->match($channel, $index, $thresholds);
            $this->assertSame($number === 1 ? 'auto_apply' : 'unmatched', $result['decision'], $title);
            $this->assertSame($number === 1 ? '970.uk' : null, $result['source']['stream_id'] ?? null);
        }
    }

    public function test_exact_names_can_repair_a_stale_custom_mapping_after_a_slot_change(): void
    {
        $countries = new CountryRulesRepository;
        $rules = $countries->resolve([], []);
        $matcher = new ChannelMatcher($countries);
        $entries = [
            ['number' => 101, 'name' => 'Harbour Movies', 'category' => 'Test', 'aliases' => [], 'stream_id' => '101.test', 'guide_valid' => true],
            ['number' => 102, 'name' => 'Harbour Action', 'category' => 'Test', 'aliases' => [], 'stream_id' => '102.test', 'guide_valid' => true],
            ['number' => 104, 'name' => 'Harbour News', 'category' => 'Test', 'aliases' => [], 'stream_id' => '104.test', 'guide_valid' => true],
        ];
        $attributes = [
            'title' => 'UK: Harbour Action HD', 'name' => 'UK: Harbour Action HD',
            'title_custom' => 'Harbour Action', 'name_custom' => 'Harbour Action',
            'channel' => 101, 'stream_id' => 'HarbourAction.test', 'stream_id_custom' => '101.test',
        ];
        $thresholds = $matcher->thresholds([], []);
        $index = $matcher->sourceIndex($entries, $rules, $thresholds);
        $result = $matcher->match((new Channel)->forceFill($attributes), $index, $thresholds);
        $this->assertSame('auto_apply', $result['decision']);
        $this->assertSame('102.test', $result['source']['stream_id']);
        $this->assertStringStartsWith('remapped_name:', $result['matched_on']);

        // Conflicting original IDs, names, timeshifts or fuzzy guesses still need review.
        foreach ([
            ['stream_id' => '101.test'],
            ['stream_id' => '104.test'],
            ['stream_id_custom' => null, 'stream_id' => '101.test'],
            ['title' => 'Harbour Movies', 'name' => 'Harbour Movies'],
            ['title' => 'Harbour Action +1', 'name' => 'Harbour Action +1'],
            ['title' => 'Harbour Acton', 'name' => 'Harbour Acton'],
            ['title' => null, 'name' => null],
        ] as $changes) {
            $result = $matcher->match((new Channel)->forceFill([...$attributes, ...$changes]), $index, $thresholds);
            $this->assertSame('needs_review', $result['decision'], json_encode($changes));
        }

        $entries[1]['guide_valid'] = false;
        $result = $matcher->match((new Channel)->forceFill($attributes), $matcher->sourceIndex($entries, $rules), $thresholds);
        $this->assertSame('needs_review', $result['decision']);
        $this->assertSame('Source channel number is absent from the selected guide.', $result['review_reason']);

        $entries[] = [...$entries[1], 'number' => 103, 'stream_id' => '103.test', 'guide_valid' => true];
        $result = $matcher->match((new Channel)->forceFill($attributes), $matcher->sourceIndex($entries, $rules), $thresholds);
        $this->assertSame('needs_review', $result['decision']);
    }

    public function test_an_unrecognized_name_cannot_reuse_a_fingerprint_for_an_unrelated_service(): void
    {
        foreach (['Discovery Movies', 'Unrelated Station'] as $title) {
            $result = $this->match(['title' => $title, 'channel' => 125, 'stream_id_custom' => 'discovery.uk']);
            $this->assertSame('needs_review', $result['decision'], $title);
            $this->assertStringContainsString('Fingerprint conflicts with the channel name', $result['review_reason']);
        }
    }

    public function test_verified_rebrand_aliases_can_repair_stored_mappings_without_weakening_timeshifts(): void
    {
        $countries = new CountryRulesRepository;
        $rules = $countries->resolve([], []);
        $matcher = new ChannelMatcher($countries);
        $thresholds = $matcher->thresholds([], []);
        $entries = [
            ['number' => 101, 'name' => 'Harbour Drama', 'category' => 'Test', 'aliases' => [], 'stream_id' => '101.test', 'guide_valid' => true,
                'profile_aliases' => ['HARBOUR SELECT' => [7 => 'Verified names'], 'HARBOUR SELECT +1' => [7 => 'Verified names']]],
            ['number' => 102, 'name' => 'Harbour Action', 'category' => 'Test', 'aliases' => [], 'stream_id' => '102.test', 'guide_valid' => true],
        ];
        foreach (['Harbour Select' => 'auto_apply', 'Harbour Select +1' => 'needs_review'] as $name => $decision) {
            $channel = (new Channel)->forceFill([
                'title' => 'UK: '.$name.' HD', 'name' => 'UK: '.$name.' HD', 'title_custom' => $name, 'name_custom' => $name,
                'channel' => 102, 'stream_id' => '', 'stream_id_custom' => '102.test',
            ]);
            $result = $matcher->match($channel, $matcher->sourceIndex($entries, $rules), $thresholds);
            $this->assertSame($decision, $result['decision'], $name);
            if ($decision === 'auto_apply') {
                $this->assertSame('101.test', $result['source']['stream_id']);
                $this->assertSame([7 => 'Verified names'], $result['alias_sets']);
            }
        }
    }

    private function match(array $attributes, array $aliases = []): array
    {
        $countries = new CountryRulesRepository;
        $rules = $countries->resolve([], []);
        $matcher = new ChannelMatcher($countries);
        $thresholds = $matcher->thresholds([], []);
        $source = [[
            'number' => 125, 'name' => 'Discovery Channel', 'category' => 'Entertainment',
            'aliases' => [], 'stream_id' => 'discovery.uk', 'guide_valid' => true, 'profile_aliases' => $aliases,
        ]];
        $channel = new Channel;
        $channel->forceFill($attributes);

        return $matcher->match($channel, $matcher->sourceIndex($source, $rules, $thresholds), $thresholds);
    }
}
