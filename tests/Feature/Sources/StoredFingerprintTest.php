<?php

namespace AppLocalPlugins\GuideLink\Tests\Feature\Sources;

require_once dirname(__DIR__).'/PluginFeatureTestCase.php';

use App\Models\Channel;
use AppLocalPlugins\GuideLink\Services\ChannelMatcher;
use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;
use AppLocalPlugins\GuideLink\Support\MatchDecision;
use AppLocalPlugins\GuideLink\Tests\Feature\PluginFeatureTestCase;

class StoredFingerprintTest extends PluginFeatureTestCase
{
    private function match(array $changes = [], array $sourceChanges = [], array $extra = []): array
    {
        $countries = new CountryRulesRepository;
        $matcher = new ChannelMatcher($countries);
        $entries = [
            [
                'number' => 306, 'stream_id' => '306.uk', 'name' => 'Sky Cinema Action',
                'category' => 'Movies', 'aliases' => ['Sky Action HD'], 'guide_valid' => true,
                ...$sourceChanges,
            ],
            [
                'number' => 310, 'stream_id' => '310.uk', 'name' => 'Sky Cinema Drama',
                'category' => 'Movies', 'aliases' => [], 'guide_valid' => true,
                ...$extra,
            ],
        ];
        $channel = (new Channel)->forceFill([
            'channel' => 306, 'stream_id_custom' => '306.uk', 'stream_id' => '',
            'title_custom' => 'Sky Cinema Transformers', 'name_custom' => 'Sky Cinema Transformers',
            'title' => 'UK: SKY CINEMA ACTION HD', 'name' => 'UK: SKY CINEMA ACTION HD',
            ...$changes,
        ]);

        return $matcher->match($channel, $matcher->sourceIndex($entries, $countries->resolve([], [])), $matcher->thresholds([], []));
    }

    public function test_original_names_can_confirm_a_stale_label_at_the_same_position(): void
    {
        foreach (['UK: SKY CINEMA ACTION HD', 'NOW: SKY ACTION ᴴᴰ', 'Sky Action'] as $title) {
            $match = $this->match(['title' => $title, 'name' => $title]);
            $this->assertSame('fingerprint', $match['decision']);
            $this->assertSame('provider_name:306.uk', $match['matched_on']);
            $this->assertSame(306, $match['source']['number']);
            $this->assertSame('Sky Cinema Action', $match['source']['name']);
        }
    }

    public function test_same_position_repair_requires_consistent_labels_and_unambiguous_provider_evidence(): void
    {
        foreach ([
            ['title' => null, 'name' => null],
            ['name' => 'Sky Cinema Acton'],
            ['name' => 'Sky Cinema Drama'],
            ['name' => 'Sky Cinema Action +1'],
            ['title_custom' => 'My favourite'],
            ['title_custom' => 'My favourite', 'name_custom' => 'My favourite'],
            ['stream_id' => '310.uk'],
            ['name_custom' => 'Sky Cinema Drama', 'title_custom' => 'Sky Cinema Drama'],
            ['name_custom' => 'Sky Cinema Action +1', 'title_custom' => 'Sky Cinema Action +1'],
            ['name_custom' => 'Sky Cinema Action 2', 'title_custom' => 'Sky Cinema Action 2'],
        ] as $changes) {
            $match = $this->match($changes);
            $this->assertSame('needs_review', $match['decision'], json_encode($changes));
            $this->assertTrue(MatchDecision::isPreserved($match));
            $this->assertFalse(MatchDecision::shouldQuarantine($match));
        }
        $this->assertSame('needs_review', $this->match([], ['guide_valid' => false])['decision']);
        $this->assertSame('needs_review', $this->match([], [], ['aliases' => ['Sky Cinema Action']])['decision']);
        $withheld = $this->match([], ['withheld_aliases' => ['Sky Cinema Transformers']]);
        $this->assertSame('alias_unverified', $withheld['exclusion_reason']);
        $this->assertSame('needs_review', $withheld['decision']);
    }

    public function test_a_guide_only_name_cannot_overrule_a_stored_position_or_conceal_a_conflict(): void
    {
        foreach ([
            [['title_custom' => 'Sky Cinema Drama', 'name_custom' => 'Sky Cinema Drama'], 'fingerprint_unverified'],
            [['title' => 'Sky Cinema Drama', 'name' => 'Sky Cinema Drama'], 'provider_conflict'],
            [['stream_id' => '310.uk'], 'fingerprint_unverified'],
        ] as [$changes, $expected]) {
            $result = $this->match($changes, [], ['guide_only' => true]);
            $this->assertSame('needs_review', $result['decision']);
            $this->assertSame(306, $result['source']['number']);
            $this->assertSame($expected, $result['exclusion_reason']);
        }
    }

    public function test_provider_conflicts_cannot_hide_behind_a_current_display_label(): void
    {
        $current = ['title_custom' => 'Sky Cinema Action', 'name_custom' => 'Sky Cinema Action'];
        foreach (['Sky Cinema Drama', 'Sky Cinema Action +1', 'Sky Cinema Action 2'] as $provider) {
            $match = $this->match([...$current, 'name' => $provider, 'title' => $provider]);
            $this->assertSame('needs_review', $match['decision']);
            $explicit = $provider === 'Sky Cinema Drama';
            $this->assertSame($explicit ? 'provider_conflict' : 'fingerprint_unverified', $match['exclusion_reason']);
            $this->assertSame($explicit, MatchDecision::shouldQuarantine($match));
            $this->assertSame(306, $match['source']['number']);
        }
        $this->assertSame('needs_review', $this->match([...$current, 'stream_id' => '310.uk'])['decision']);
    }

    public function test_only_an_unambiguous_current_provider_identity_triggers_quarantine(): void
    {
        $provider = ['title' => 'Sky Cinema Drama', 'name' => 'Sky Cinema Drama'];
        foreach ([
            $this->match($provider, [], ['guide_valid' => false]),
            $this->match($provider, ['aliases' => ['Sky Cinema Drama']]),
            $this->match($provider, ['withheld_aliases' => ['Sky Cinema Transformers']]),
            $this->match([...$provider, 'stream_id' => '306.uk']),
        ] as $result) {
            $this->assertTrue(MatchDecision::isPreserved($result));
        }
        $conflict = $this->match(['title' => null, 'name' => null, 'stream_id' => '310.uk']);
        $this->assertSame('provider_conflict', $conflict['exclusion_reason']);
    }

    public function test_optional_primary_number_still_requires_the_original_provider_id(): void
    {
        $saved = [
            'name_custom' => 'Sky Arts', 'title_custom' => 'Sky Arts',
            'title' => 'NOW: SKY ARTS 1 HD', 'name' => 'NOW: SKY ARTS 1 HD',
        ];
        foreach (['skyarts.uk' => 'fingerprint', 'skyarts2.uk' => 'needs_review', '' => 'needs_review'] as $id => $decision) {
            $this->assertSame($decision, $this->match([...$saved, 'stream_id' => $id], ['name' => 'Sky Arts'])['decision']);
        }
    }

    public function test_short_provider_title_needs_independent_confirmation_of_the_full_service(): void
    {
        $saved = [
            'name_custom' => 'Sky News Arabia', 'title_custom' => 'Sky News Arabia',
            'title' => 'AR: Sky News HD', 'name' => 'AR: Sky News HD',
        ];
        foreach (['SkyNewsArabia.sa' => 'fingerprint', 'SkyNews.uk' => 'needs_review', '' => 'needs_review'] as $id => $decision) {
            $result = $this->match([...$saved, 'stream_id' => $id], ['name' => 'Sky News Arabia'], ['name' => 'Sky News']);
            $this->assertSame($decision, $result['decision']);
            $this->assertSame(306, $result['source']['number']);
        }
    }
}
