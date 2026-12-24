<?php

namespace AppLocalPlugins\GuideLink\Services;

use App\Models\Channel;
use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;

/**
 * One playlist pass. Only confirmed matches for protected main services enter
 * here. The matcher owns identity checks and the native merge ranks survivors.
 *
 * @phpstan-import-type MatchResult from ChannelMatcher
 */
final class RegionalMatchPolicy
{
    /** @var array<int, true> */
    private array $available = [];

    /** @var list<array{Channel, MatchResult, bool, bool}> */
    private array $candidates = [];

    public function __construct(
        private readonly CountryRulesRepository $countries,
        private readonly array $rules,
    ) {}

    /**
     * @param  MatchResult  $result
     * @param  list<string>  $providerKeys  Normalized original title and name.
     */
    public function add(Channel $channel, array $result, array $providerKeys, ?int $providerPosition, bool $held): void
    {
        $source = $result['source'];
        $number = $source['number'];
        $keys = array_map(CountryRulesRepository::compactKey(...), $providerKeys);
        $names = array_map(fn (string $name): string => $this->countries->lookupKey($name, $this->rules), $source['regional_names']);
        $verified = $keys !== [] && $providerPosition === $number;
        $local = $verified && ! array_diff($keys, $names);
        // Match the host's master eligibility. Disabled backups may be healthy.
        if ($local && $channel->last_scrubber_live !== false) {
            $this->available[$number] = true;
        }

        // Only an exact unqualified service can fill the slot. A saved guide
        // label, an unknown suffix or another region is never fallback evidence.
        $base = $this->countries->lookupKey($source['regional_base'] ?? $source['name'], $this->rules);
        $generic = $verified && ! array_diff($keys, [$base]);
        $fallback = $generic && (! $held || $channel->last_scrubber_live === true);
        $this->candidates[] = [$channel, $result, $local, $fallback];
    }

    /** @return \Generator<int, array{Channel, MatchResult}> */
    public function decisions(): \Generator
    {
        foreach ($this->candidates as [$channel, $result, $local, $fallback]) {
            $source = $result['source'];
            if (! $local && (! $fallback || isset($this->available[$source['number']]))) {
                $result['decision'] = 'needs_review';
                $result['exclusion_reason'] = 'region_unverified';
                $result['review_reason'] = 'Original provider labels do not confirm '.$source['regional_names'][0].'.';
            }
            yield [$channel, $result];
        }
    }
}
