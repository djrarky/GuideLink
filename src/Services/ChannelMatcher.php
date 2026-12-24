<?php

namespace AppLocalPlugins\GuideLink\Services;

use App\Models\Channel;
use App\Models\Playlist;
use App\Plugins\Support\PluginExecutionContext;
use AppLocalPlugins\GuideLink\Support\ChannelAttributes;
use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;
use AppLocalPlugins\GuideLink\Support\MatchDecision;
use AppLocalPlugins\GuideLink\Support\Options;
use AppLocalPlugins\GuideLink\Support\ProfileDefaults;
use AppLocalPlugins\GuideLink\Support\RunProgress;
use AppLocalPlugins\GuideLink\Support\UhdVariants;
use Illuminate\Database\Eloquent\Collection;

/**
 * Matches playlist channels to canonical source rows with Python-reference guardrails.
 *
 * Exact matches stay intentionally simple. The fuzzy path is stricter so sibling
 * regional channels and near-name collisions land in review unless the evidence
 * is strong enough to apply automatically.
 *
 * MatchResult describes one decision; MatchRow adds report fields and the raw
 * snapshots needed to build a safe write plan. Blank report fields use '';
 * absent source/tier/matched_on values in MatchResult use null.
 *
 * @phpstan-import-type SourceEntry from ParsedSourceLoader
 * @phpstan-import-type ChannelReportRow from ChannelAttributes
 * @phpstan-import-type DecisionState from ChannelAttributes
 * @phpstan-import-type NativeMetadata from ChannelAttributes
 *
 * @phpstan-type MatchCandidate array{source: SourceEntry, key: string, score: int, query?: string, sort_score?: int, profile_alias_key?: string}
 * @phpstan-type MatchResult array{
 *     decision: 'fingerprint'|'auto_apply'|'needs_review'|'unmatched',
 *     tier: int|null, score: int, matched_on: string|null, source: SourceEntry|null,
 *     candidates: list<MatchCandidate>, review_reason: string,
 *     profile_alias_key?: string, alias_sets?: array<int, string>, exclusion_reason?: string
 * }
 * @phpstan-type MatchRow ChannelReportRow&array{
 *     decision: 'fingerprint'|'auto_apply'|'needs_review'|'unmatched',
 *     tier: int|'', score: int, matched_on: string, source_number: int|'',
 *     source_name: string, source_category: string, source_stream_id: string,
 *     candidate_summary: string, review_reason: string,
 *     alias_sets: array<int, string>, exclusion_reason: ''|'alias_unverified'|'fingerprint_unverified'|'provider_conflict'|'awaiting_provider'|'region_unverified',
 *     merge_deferred?: bool, _native_originals: NativeMetadata, _decision_state: DecisionState
 * }
 */
class ChannelMatcher
{
    public const NUMBERED_SERVICE_MISMATCH = 'Channel numbers or numbered service names differ.';

    private ?array $indexInputs = null;

    private array $preparedIndex = [];

    public function __construct(private readonly CountryRulesRepository $countryRules) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $settings
     * @return array<string, int|float>
     */
    public function thresholds(array $payload, array $settings): array
    {
        $boundedInt = fn (string $key): int => max(0, min(100, Options::number($payload, $settings, $key, ProfileDefaults::int($key))));
        $boundedFloat = fn (string $key): float => max(0.0, min(1.0, Options::float($payload, $settings, $key, ProfileDefaults::float($key))));
        $fuzzyThreshold = $boundedInt('fuzzy_threshold');
        $sortFloorOffset = $boundedInt('sort_floor_offset');

        return [
            'fuzzy_threshold' => $fuzzyThreshold,
            'min_auto_score' => $boundedInt('min_auto_score'),
            'min_auto_margin' => $boundedInt('min_auto_margin'),
            'sort_floor_offset' => $sortFloorOffset,
            'sort_floor' => max($fuzzyThreshold - $sortFloorOffset, 0),
            'min_alias_words' => max(1, Options::number($payload, $settings, 'min_alias_words', ProfileDefaults::int('min_alias_words'))),
            'min_alias_chars' => max(1, Options::number($payload, $settings, 'min_alias_chars', ProfileDefaults::int('min_alias_chars'))),
            'min_set_tokens' => max(1, Options::number($payload, $settings, 'min_set_tokens', ProfileDefaults::int('min_set_tokens'))),
            'min_ratio_len_ratio' => $boundedFloat('min_ratio_len_ratio'),
            'min_ratio_score' => $boundedInt('min_ratio_score'),
            'min_partial_len_ratio' => $boundedFloat('min_partial_len_ratio'),
            'min_partial_len' => max(1, Options::number($payload, $settings, 'min_partial_len', ProfileDefaults::int('min_partial_len'))),
            'min_partial_ratio_score' => $boundedInt('min_partial_ratio_score'),
            'max_short_token_len' => max(1, Options::number($payload, $settings, 'max_short_token_len', ProfileDefaults::int('max_short_token_len'))),
            'min_token_similarity' => $boundedInt('min_token_similarity'),
        ];
    }

    /**
     * @param  Collection<int, Channel>  $channels
     * @param  list<SourceEntry>  $sourceEntries
     * @param  array<string, int|float>  $thresholds
     * @param  array<string, mixed>  $rules
     * @param  array<int, mixed>  $quarantined  Existing restrictions keyed by channel ID.
     * @return list<MatchRow>
     */
    public function rows(
        Playlist $playlist,
        Collection $channels,
        array $sourceEntries,
        array $thresholds,
        array $rules,
        ?PluginExecutionContext $context = null,
        array $quarantined = [],
        ?ServiceIdentitySnapshot $identities = null,
    ): array {
        $rows = [];
        foreach ($this->playlistMatches($channels, $sourceEntries, $thresholds, $rules, $context, $quarantined, identities: $identities) as [$channel, $result]) {
            $source = $result['source'];

            $rows[] = [
                ...ChannelAttributes::reportRow($playlist, $channel),
                'decision' => $result['decision'],
                'tier' => $result['tier'] ?? '',
                'score' => $result['score'],
                'matched_on' => $result['matched_on'] ?? '',
                'source_number' => $source['number'] ?? '',
                'source_name' => $source['name'] ?? '',
                'source_category' => $source['category'] ?? '',
                'source_stream_id' => $source['stream_id'] ?? '',
                'candidate_summary' => $this->candidateSummary($result['candidates'] ?? []),
                'review_reason' => $result['review_reason'] ?? '',
                'alias_sets' => $result['alias_sets'] ?? [],
                'exclusion_reason' => $result['exclusion_reason'] ?? '',
                '_native_originals' => ChannelAttributes::nativeMetadata($channel),
                '_decision_state' => ChannelAttributes::decisionState($channel),
            ];
        }

        return $rows;
    }

    /**
     * Sync and coverage must agree on which feeds can represent a local service.
     * Delay only generic regional candidates until all their peers have been seen.
     *
     * @param  Collection<int, Channel>  $channels
     * @param  list<SourceEntry>  $sourceEntries
     * @param  array<int, mixed>  $quarantined
     * @return \Generator<int, array{Channel, MatchResult}>
     */
    public function playlistMatches(
        Collection $channels,
        array $sourceEntries,
        array $thresholds,
        array $rules,
        ?PluginExecutionContext $context,
        array $quarantined,
        bool $coverage = false,
        ?ServiceIdentitySnapshot $identities = null,
    ): \Generator {
        RunProgress::checkCancellation($context);
        $index = $this->sourceIndex($sourceEntries, $rules, $thresholds);
        $total = $channels->count();
        $local = $pending = [];
        foreach ($channels->values() as $i => $channel) {
            if (RunProgress::shouldHeartbeat($i, $total, every: $coverage ? 25 : 50)) {
                $message = $coverage ? 'Checking source coverage: ' : 'Matching channels: processing ';
                $context?->heartbeat($message.($i + 1).' of '.$total.' in-scope channel(s).', null, [
                    'matching' => ['position' => $i + 1, 'total' => $total],
                ]);
                RunProgress::checkCancellation($context);
            }
            $result = $this->match($channel, $index, $thresholds, isset($quarantined[$channel->id]), $identities);
            $source = $result['source'];
            if (empty($source['regional_names']) || ! MatchDecision::isConfirmed($result['decision'])) {
                yield [$channel, $result];

                continue;
            }
            $keys = $this->providerKeys($channel, $index);
            $names = array_map(fn (string $name): string => $this->countryRules->lookupKey($name, $rules), $source['regional_names']);
            $unverified = array_filter($keys, fn (string $key): bool => ! in_array(CountryRulesRepository::compactKey($key), $names, true));
            if ($keys !== [] && $unverified === [] && $this->providerPosition($channel, $keys, $index) === $source['number']) {
                $local[$source['number']] = true;
                yield [$channel, $result];

                continue;
            }
            $otherRegion = array_filter($unverified, fn (string $key): bool => $this->withoutRegion($key, $index['region_pattern']) !== null);
            $pending[] = [$channel, $result, $otherRegion !== []];
        }

        foreach ($pending as [$channel, $result, $otherRegion]) {
            $source = $result['source'];
            // A generic-only provider keeps the existing lineup fallback.
            // Losing a local feed cannot itself release an existing hold.
            if ($otherRegion || isset($local[$source['number']]) || isset($quarantined[$channel->id])) {
                $result['decision'] = 'needs_review';
                $result['exclusion_reason'] = 'region_unverified';
                $result['review_reason'] = 'Original provider labels do not confirm '.$source['regional_names'][0].'.';
            }
            yield [$channel, $result];
        }
    }

    /**
     * @param  list<SourceEntry>  $sourceEntries
     * @param  array<string, mixed>  $rules
     * @param  array<string, int|float>  $thresholds
     * @return array<string, mixed>
     */
    public function sourceIndex(array $sourceEntries, array $rules, array $thresholds = []): array
    {
        $inputs = [$sourceEntries, $rules, $thresholds];
        if ($this->indexInputs === $inputs) {
            return $this->preparedIndex;
        }
        $index = $this->buildSourceIndex($sourceEntries, $rules, $thresholds);
        $this->indexInputs = $inputs;

        return $this->preparedIndex = $index;
    }

    private function buildSourceIndex(array $sourceEntries, array $rules, array $thresholds): array
    {
        $index = [
            'rules' => $rules,
            'by_stream_id' => [],
            'withheld_aliases' => [],
            'withheld_stream_ids' => [],
            'by_name' => [],
            'by_alias' => [],
            'by_profile_alias' => [],
            'by_profile_compact' => [],
            'profile_keys' => [],
            'by_regional_alias' => [],
            'by_compact' => [],
            'by_label' => [],
            'by_initials' => [],
            'label_keys' => [],
            'fuzzy' => [],
            'tokens' => [],
            'norm_by_number' => [],
            'prefixes' => [],
            'region_pattern' => $this->regionPattern($rules),
            'regional_bases' => [],
        ];
        $guideEntries = [];
        $uhdEntries = [];

        foreach ($sourceEntries as $source) {
            foreach ($source['withheld_aliases'] ?? [] as $alias) {
                $index['withheld_aliases'][$this->countryRules->lookupKey($alias, $rules)] = true;
                $index['withheld_stream_ids'][$source['stream_id']] = true;
            }
            if ($source['uhd'] ?? false) {
                // Quality is normally noise. Isolate only known UHD companions
                // so they cannot make ordinary HD or unqualified names ambiguous.
                unset($source['uhd'], $source['guide_only']);
                $uhdEntries[] = $source;

                continue;
            }
            if ($source['guide_only'] ?? false) {
                $source['guide_only'] = false;
                $guideEntries[] = $source;

                continue;
            }
            $number = (int) $source['number'];
            $nameKey = $this->countryRules->normalize($source['name'], $rules);

            $index['norm_by_number'][$number] = $nameKey;
            $regionalBase = $this->withoutRegion($nameKey, $index['region_pattern']);
            if ($regionalBase !== null) {
                $index['regional_bases'][CountryRulesRepository::compactKey($regionalBase)] = true;
            }
            $words = $this->tokens($nameKey);
            if (count($words) > 1) {
                $index['prefixes'][$words[0]][$number] = true;
            }

            $streamId = trim((string) ($source['stream_id'] ?? ''));
            if ($streamId !== '') {
                if (isset($index['by_stream_id'][$streamId]) && (int) $index['by_stream_id'][$streamId]['number'] !== $number) {
                    throw new \RuntimeException("Source stream ID [{$streamId}] identifies more than one channel number.");
                }
                $index['by_stream_id'][$streamId] = $source;
            }

            $this->indexValue($index, 'by_name', $nameKey, $source);

            foreach (array_keys($source['profile_aliases'] ?? []) as $key) {
                $index['by_profile_alias'][$key][$number] = $source;
                $compact = CountryRulesRepository::compactKey($key);
                $index['by_profile_compact'][$compact][$number] = $source;
                $index['profile_keys'][$number][$compact] = $key;
            }

            foreach ($source['aliases'] as $alias) {
                $this->indexValue($index, 'by_alias', $this->countryRules->normalize((string) $alias, $rules), $source);
            }
            if ($regionalBase !== null
                && (count($this->tokens($regionalBase)) >= ($thresholds['min_alias_words'] ?? 2)
                    || mb_strlen($regionalBase, 'UTF-8') >= ($thresholds['min_alias_chars'] ?? 4))) {
                $key = CountryRulesRepository::compactKey($regionalBase);
                $index['by_regional_alias'][$key][$number] = $source;
            }
        }
        $index['guide_only'] = $guideEntries === [] ? null : $this->buildSourceIndex($guideEntries, $rules, $thresholds);
        $index['uhd'] = $uhdEntries === [] ? null : $this->buildSourceIndex($uhdEntries, $rules, $thresholds);

        return $index;
    }

    /**
     * @param  array<string, mixed>  $sourceIndex
     * @param  array<string, int|float>  $thresholds
     * @return MatchResult
     */
    public function match(
        Channel $channel, array $sourceIndex, array $thresholds, bool $quarantined = false,
        ?ServiceIdentitySnapshot $identities = null,
    ): array {
        $rules = $sourceIndex['rules'];
        $names = array_map(fn (string $name): array => [
            'raw' => $name,
            'normalized' => $this->countryRules->normalize($name, $rules),
        ], array_values(array_unique([
            ChannelAttributes::title($channel),
            (string) ($channel->name_custom ?? $channel->name ?? ''),
        ])));
        $result = null;
        $qualified = [];
        if ($sourceIndex['uhd'] !== null) {
            // A previous sync may have written an unqualified custom name and
            // the HD fingerprint. Require the UHD-labelled name itself to match.
            $qualified = array_filter(array_unique([
                ...array_column($names, 'raw'), (string) $channel->title, (string) $channel->name,
            ]), UhdVariants::isUhd(...));
        }
        if ($qualified !== []) {
            $uhdNames = array_map(fn (string $name): array => [
                'raw' => $name,
                'normalized' => $this->countryRules->normalize(UhdVariants::withoutBadge($name), $rules),
            ], array_values($qualified));
            $uhd = $this->matchName($channel, $sourceIndex['uhd'], $thresholds, $uhdNames, allowFuzzy: false);
            if ($uhd['source'] !== null || $uhd['decision'] === 'needs_review') {
                $sourceIndex = $sourceIndex['uhd'];
                $result = $uhd;
            }
        }
        $result ??= $this->matchName($channel, $sourceIndex, $thresholds, $names);
        if (! MatchDecision::isConfirmed($result['decision']) && ! isset($result['exclusion_reason']) && $sourceIndex['guide_only'] !== null) {
            // A guide-only fallback needs an exact or structured name match.
            // Skip fuzzy work because it cannot introduce a service outside the lineup.
            $guide = $this->matchName($channel, $sourceIndex['guide_only'], $thresholds, $names, allowFuzzy: false);
            if (MatchDecision::isConfirmed($guide['decision']) && $guide['tier'] <= 3) {
                $guide['matched_on'] = 'guide:'.$guide['matched_on'];

                $result = $guide;
                $sourceIndex = $sourceIndex['guide_only'];
            }
        }

        $source = $result['source'];
        if (isset($result['profile_alias_key'])) {
            $key = $result['profile_alias_key'];
            $result['alias_sets'] = $source['profile_aliases'][$key] ?? [];
            // Explicit aliases choose the service; timeshifts still identify a separate feed.
            $sourceNorm = $sourceIndex['norm_by_number'][(int) $source['number']];
            [, $aliasShift] = $this->identityMarkers($key);
            [, $sourceShift] = $this->identityMarkers($sourceNorm);
            if ($aliasShift !== $sourceShift) {
                $result['decision'] = 'needs_review';
                $result['review_reason'] = 'Alias changes a timeshift identity.';
            }
        }

        // Only reconsider an uncertain stored fingerprint, in its original
        // HD/UHD index. Never use history to move or release a provider feed.
        if (! $quarantined && ($result['exclusion_reason'] ?? '') === 'fingerprint_unverified'
            && ($binding = $identities?->binding($channel, $source))
            && $this->canContinueService($channel, $source, $sourceIndex, $binding)) {
            return $this->matched('fingerprint', 1, 'sky_sid:'.$binding['sid'], $source);
        }

        // A saved custom label can continue matching after the original feed
        // loses its name. Absence of a contradiction is insufficient for release.
        if ($quarantined && $this->hasStoredLabels($channel) && MatchDecision::isConfirmed($result['decision'])) {
            $keys = $this->providerKeys($channel, $sourceIndex);
            if ($keys === [] || $this->providerPosition($channel, $keys, $sourceIndex) !== (int) $source['number']) {
                $result['decision'] = 'needs_review';
                $result['exclusion_reason'] = 'awaiting_provider';
                $result['review_reason'] = 'Waiting for the original provider to confirm the guide position before releasing quarantine.';
            }
        }

        if (! MatchDecision::isConfirmed($result['decision'])) {
            $withheld = isset($sourceIndex['withheld_stream_ids'][ChannelAttributes::streamId($channel)]);
            foreach ([...array_column($names, 'raw'), (string) $channel->title, (string) $channel->name] as $name) {
                $withheld = $withheld || isset($sourceIndex['withheld_aliases'][$this->countryRules->lookupKey($name, $rules)]);
            }
            if ($withheld) {
                $result['decision'] = 'needs_review';
                $result['exclusion_reason'] = 'alias_unverified';
                $result['review_reason'] = 'A bundled alias could not be verified against the current guide. Channel metadata and enabled state are preserved pending review. '.($result['review_reason'] ?? '');
            }
        }

        return $result;
    }

    /**
     * Matching order is policy: an earlier identity match takes precedence over
     * later name heuristics. Guide-only entries stop before fuzzy scoring.
     *
     * @param  array<int, array{raw: string, normalized: string}>  $names
     * @return MatchResult
     */
    private function matchName(Channel $channel, array $sourceIndex, array $thresholds, array $names, bool $allowFuzzy = true): array
    {
        $rules = $sourceIndex['rules'];
        $keys = array_values(array_unique(array_filter(array_column($names, 'normalized'))));

        if ($keys === []) {
            return $this->unmatched();
        }

        $channelNumber = Options::nullableInt($channel->channel);
        $streamId = ChannelAttributes::streamId($channel);
        if (
            $channelNumber !== null
            && $streamId !== ''
            && isset($sourceIndex['by_stream_id'][$streamId])
            && (int) $sourceIndex['by_stream_id'][$streamId]['number'] === $channelNumber
        ) {
            return $this->matchFingerprint($channel, $keys, $sourceIndex, $thresholds, $streamId);
        }

        foreach ([['by_name', 'name', 2], ['by_profile_alias', 'profile_alias', 3], ['by_alias', 'alias', 3]] as [$bucket, $label, $tier]) {
            if ($result = $this->select($this->lookup($keys, $sourceIndex, $bucket), $label, $tier)) {
                return $result;
            }
        }
        if (preg_match('/\p{L}/u', implode('', $keys)) !== 1) {
            return $this->unmatched(reason: 'Name contains no identifying letters and is not an exact source name.');
        }

        // Resolve whitespace-only differences from the current source names
        // and aliases, without keeping a list of individual channel spellings.
        foreach (['by_compact' => 'spacing', 'by_profile_compact' => 'profile_alias', 'by_label' => 'label'] as $bucket => $label) {
            if ($result = $this->select($this->lookup($keys, $sourceIndex, $bucket), $label)) {
                return $result;
            }
        }
        // Derived region-free aliases are fallbacks, not competing identities
        // for an explicit national source name (including its +1 service).
        $regionalHits = $this->lookup($keys, $sourceIndex, 'by_regional_alias');
        $alternateCategories = $rules['regional_alternate_categories'] ?? [];
        if (count($regionalHits) > 1 && $alternateCategories !== []
            && count(array_unique(array_column($regionalHits, 'key'))) === 1) {
            // Sky's selected region lives in the main lineup; the other regional
            // feeds are explicitly classified as alternates. Never choose by LCN.
            $primaryHits = array_filter($regionalHits, fn (array $hit): bool => ($hit['source']['category'] ?? '') !== ''
                && ! in_array($hit['source']['category'], $alternateCategories, true));
            $alternateHits = array_filter($regionalHits, fn (array $hit): bool => in_array($hit['source']['category'] ?? '', $alternateCategories, true));
            if (count($primaryHits) === 1 && count($alternateHits) === count($regionalHits) - 1) {
                $regionalHits = $primaryHits;
            }
        }
        if ($result = $this->select($regionalHits, 'regional_alias')) {
            return $result;
        }

        // Providers sometimes add a broadcaster label to a standalone name.
        // Learn those labels from repeated prefixes in the current catalogue.
        foreach ($keys as $key) {
            $words = $this->tokens($key);
            if (count($words) !== 2
                || count($sourceIndex['prefixes'][$words[0]] ?? []) < 2
                || mb_strlen($words[1], 'UTF-8') < (int) $thresholds['min_alias_chars']
                || preg_match('/\p{L}/u', $words[1]) !== 1) {
                continue;
            }
            $sources = $sourceIndex['by_compact'][$words[1]] ?? [];
            if (count($sources) === 1) {
                return $this->matched('auto_apply', 3, 'catalogue_prefix:'.$key, reset($sources));
            }
        }

        return $this->regionalLabelResult($keys, $sourceIndex)
            ?? $this->compositeResult($names, $sourceIndex, $thresholds, $rules)
            ?? $this->select($this->lookup(
                array_filter(array_map(fn (string $key): string => preg_match($rules['presentation_pattern'] ?? '~(?!)~', $key, $m) === 1 ? $m[1] : '', $keys)),
                $sourceIndex,
                'by_compact',
            ), 'presentation')
            ?? $this->initialsResult($keys, $sourceIndex, $thresholds)
            ?? $this->abbreviationResult($keys, $sourceIndex, $thresholds)
            // A written guide ID must not replace the provider's original
            // identity evidence when corroborating a primary-service number.
            ?? ($allowFuzzy
                ? $this->fuzzyResult($keys, $sourceIndex, $thresholds, (string) ($channel->stream_id ?: $streamId))
                : $this->unmatched());
    }

    /**
     * Keep the provider inputs separate from the labels written by a previous
     * sync. Correcting a label at this position and moving to a different
     * service require different evidence.
     *
     * @return MatchResult
     */
    private function matchFingerprint(Channel $channel, array $keys, array $index, array $thresholds, string $streamId): array
    {
        $source = $index['by_stream_id'][$streamId];
        $reason = $this->fingerprintReviewReason($keys, $source, $index, $thresholds, (string) ($channel->stream_id ?: $streamId));
        $stored = $this->hasStoredLabels($channel);
        $providerKeys = $stored || $reason !== '' ? $this->providerKeys($channel, $index) : [];

        if ($reason !== '' && ($replacement = $this->rematchStoredFingerprint($channel, $keys, $providerKeys, $index, $thresholds))) {
            return $replacement;
        }

        if ($stored) {
            $conflict = $this->providerConflict($channel, $providerKeys, $source, $index);
            if ($conflict !== '') {
                $position = $this->providerPosition($channel, $providerKeys, $index);
                if ($position !== null && $position !== (int) $source['number'] && ($source['guide_valid'] ?? true)) {
                    $result = $this->matched('needs_review', 1, $streamId, $source, 100, [],
                        "Original provider identifies guide position {$position}. Check the feed before reassigning it.");
                    $result['exclusion_reason'] = 'provider_conflict';

                    return $result;
                }
                $reason = $conflict;
            } elseif ($reason !== '' && $this->canRefreshLabel($channel, $keys, $providerKeys, $source, $index)) {
                return $this->matched('fingerprint', 1, 'provider_name:'.$streamId, $source);
            }
        }

        $result = $this->matched($reason === '' ? 'fingerprint' : 'needs_review', 1, $streamId, $source, 100, [], $reason);
        if ($stored && $result['decision'] === 'needs_review') {
            $result['exclusion_reason'] = 'fingerprint_unverified';
        }

        return $result;
    }

    private function hasStoredLabels(Channel $channel): bool
    {
        return $channel->stream_id_custom !== null && ($channel->title_custom !== null || $channel->name_custom !== null);
    }

    /** @return list<string> */
    private function providerKeys(Channel $channel, array $index): array
    {
        $keys = [];
        foreach (array_unique([$channel->title, $channel->name]) as $name) {
            if (trim((string) $name) !== '') {
                $keys[] = $this->countryRules->normalize($name, $index['rules']);
            }
        }

        return array_values(array_unique($keys));
    }

    private function providerHits(string $key, array $index): array
    {
        $hits = $this->exactHits($key, $index);

        return $index['guide_only'] === null ? $hits : $hits + $this->exactHits($key, $index['guide_only']);
    }

    /** Consider only independent, unambiguous provider evidence. Never trust custom fields here. */
    private function providerPosition(Channel $channel, array $providerKeys, array $index): ?int
    {
        $id = (string) $channel->stream_id;
        $target = $index['by_stream_id'][$id] ?? $index['guide_only']['by_stream_id'][$id] ?? null;
        foreach ($providerKeys as $key) {
            $hits = $this->providerHits($key, $index);
            if (count($hits) !== 1 || isset($index['withheld_aliases'][CountryRulesRepository::compactKey($key)])) {
                return null;
            }
            $candidate = reset($hits)['source'];
            if ($target !== null && (int) $target['number'] !== (int) $candidate['number']) {
                return null;
            }
            $target = $candidate;
        }

        return $target && ($target['guide_valid'] ?? true) && ! isset($index['withheld_stream_ids'][$target['stream_id']])
            ? (int) $target['number'] : null;
    }

    /** A custom label must not conceal a provider feed that now identifies a different service. */
    private function providerConflict(Channel $channel, array $providerKeys, array $source, array $index): string
    {
        $number = (int) $source['number'];
        $providerId = (string) $channel->stream_id;
        $providerSource = $index['by_stream_id'][$providerId] ?? $index['guide_only']['by_stream_id'][$providerId] ?? null;
        if ($providerSource && (int) $providerSource['number'] !== $number) {
            return 'Provider stream ID identifies another guide position.';
        }

        $canonical = $index['norm_by_number'][$number];
        [$numbers, $shifts] = $this->identityMarkers($canonical);
        foreach ($providerKeys as $key) {
            $hits = $this->providerHits($key, $index);
            [$providerNumbers, $providerShifts] = $this->identityMarkers($key);
            $differentNumber = $hits === [] && $providerNumbers !== [] && $numbers !== $providerNumbers
                && ! $this->samePrimaryService($key, $canonical, $providerId, $index['rules']);
            if ($shifts !== $providerShifts || $differentNumber) {
                return 'Provider name conflicts with the numbered service or timeshift at this position.';
            }
            if ($hits === [] || (count($hits) === 1 && isset($hits[$number]))) {
                continue;
            }
            // A shortened title can itself be another channel's name. Keep
            // the fuller name only when the original provider ID confirms it.
            if (count($hits) === 1 && str_starts_with($canonical, $key.' ')
                && $providerNumbers === $numbers
                && $this->providerIdentifierKey($providerId, $index['rules']) === CountryRulesRepository::compactKey($canonical)) {
                continue;
            }

            return 'Provider name conflicts with the stored guide position. Check the original stream before reassigning it.';
        }

        return '';
    }

    /** The service must still agree with independent provider evidence. */
    private function canContinueService(Channel $channel, array $source, array $index, array $binding): bool
    {
        $keys = $this->providerKeys($channel, $index);
        if (! $keys || in_array('', $keys, true) || $this->providerConflict($channel, $keys, $source, $index) !== '') {
            return false;
        }

        $old = $this->countryRules->normalize($binding['previous_name'], $index['rules']);
        $current = $index['norm_by_number'][$source['number']];
        [$oldNumbers, $oldShifts] = $this->identityMarkers($old);
        [$numbers, $shifts] = $this->identityMarkers($current);
        if ($oldShifts !== $shifts || ($numbers && $oldNumbers && $numbers !== $oldNumbers)
            || UhdVariants::isUhd($binding['previous_name']) !== UhdVariants::isUhd($source['name'])) {
            return false;
        }

        // Unknown or abbreviated names are safe only while the confirmed
        // provider labels are unchanged. Never accept another exact owner.
        foreach ($keys as $key) {
            $hits = $this->providerHits($key, $index);
            if ($hits === [] && $binding['same_labels']) {
                continue;
            }
            if (array_keys($hits) !== [$source['number']]) {
                return false;
            }
        }

        return true;
    }

    /** Only repair the paired labels at an unchanged, uniquely corroborated guide position. */
    private function canRefreshLabel(Channel $channel, array $keys, array $providerKeys, array $source, array $index): bool
    {
        $number = (int) $source['number'];
        if (! $channel->title_custom || $channel->title_custom !== $channel->name_custom
            || count($keys) !== 1 || $providerKeys === [] || ! ($source['guide_valid'] ?? true)
            || isset($index['withheld_stream_ids'][$source['stream_id']])
            || $this->exactHits($keys[0], $index) !== []
            || ($index['guide_only'] !== null && $this->exactHits($keys[0], $index['guide_only']) !== [])) {
            return false;
        }
        // Matching custom fields alone cannot establish who set them. Leave
        // completely unrelated labels for review, even with an exact feed name.
        $canonical = $index['norm_by_number'][$number];
        $shared = array_intersect($this->tokens($keys[0]), $this->tokens($canonical));
        if (! preg_grep('/\p{L}/u', $shared)) {
            return false;
        }
        $markers = $this->identityMarkers($canonical);
        foreach ([$keys[0], ...$providerKeys] as $key) {
            if ($this->identityMarkers($key) !== $markers || isset($index['withheld_aliases'][CountryRulesRepository::compactKey($key)])) {
                return false;
            }
        }
        foreach ($providerKeys as $key) {
            if (array_keys($this->exactHits($key, $index)) !== [$number]) {
                return false;
            }
        }

        return true;
    }

    /** Allow an optional service "1" only when both base names and the provider ID agree. */
    private function samePrimaryService(string $query, string $source, string $streamId, array $rules): bool
    {
        [$left] = $this->identityMarkers($query);
        [$right] = $this->identityMarkers($source);
        if (! (($left === ['1'] && $right === []) || ($right === ['1'] && $left === []))) {
            return false;
        }
        $bare = fn (string $name): string => CountryRulesRepository::compactKey((string) preg_replace('/(?<![0-9+])1\b/', '', $name));

        return $bare($query) === $bare($source) && $this->providerIdentifierKey($streamId, $rules) === $bare($query);
    }

    private function providerIdentifierKey(string $streamId, array $rules): string
    {
        $identifier = preg_replace('/\.[a-z]{2,3}$/i', '', $streamId) ?? $streamId;
        $identifier = preg_replace('/([A-Z]+)([A-Z][a-z])|([a-z])([A-Z])/', '$1$3 $2$4', $identifier) ?? $identifier;

        return $this->countryRules->lookupKey($identifier, $rules);
    }

    private function exactHits(string $key, array $index): array
    {
        return $this->lookup([$key], $index, 'by_compact') + $this->lookup([$key], $index, 'by_profile_compact');
    }

    /** A remembered ID/number cannot override contradictory identity evidence. */
    private function fingerprintReviewReason(array $keys, array $source, array $index, array $thresholds, string $streamId): string
    {
        $sourceNorm = $index['norm_by_number'][(int) $source['number']];
        [, $sourceShift] = $this->identityMarkers($sourceNorm);
        foreach ($keys as $key) {
            [, $shift] = $this->identityMarkers($key);
            if ($shift !== $sourceShift) {
                return 'Fingerprint conflicts with the channel timeshift identity.';
            }
            $hits = $this->exactHits($key, $index);
            foreach ($hits as $number => $hit) {
                if ((int) $number !== (int) $source['number']) {
                    return 'Fingerprint conflicts with a name identifying another source channel.';
                }
            }
            if (! isset($hits[(int) $source['number']])) {
                $reason = $this->fuzzyReviewReason($key, $source, $index, $thresholds, $streamId);
                if ($reason !== '') {
                    return 'Fingerprint conflicts with the channel name: '.$reason;
                }
            }
        }

        return '';
    }

    /**
     * Guide numbers can be reassigned. Replace an old custom mapping only when
     * every provider and display name identifies the same current service.
     * Fuzzy similarity cannot justify moving a channel to another guide slot.
     *
     * @return MatchResult|null
     */
    private function rematchStoredFingerprint(Channel $channel, array $keys, array $providerKeys, array $index, array $thresholds): ?array
    {
        if (! $channel->stream_id_custom || $channel->stream_id_custom === $channel->stream_id) {
            return null;
        }
        if ($providerKeys === []) {
            return null;
        }

        $keys = array_values(array_unique([...$keys, ...$providerKeys]));
        $hits = [];
        foreach ($keys as $key) {
            $nameHits = $this->exactHits($key, $index);
            if (count($nameHits) !== 1) {
                return null;
            }
            $hits += $nameHits;
        }
        if (count($hits) !== 1) {
            return null;
        }
        $source = reset($hits)['source'];
        $providerSource = $index['by_stream_id'][$channel->stream_id] ?? null;
        if ($providerSource && (int) $providerSource['number'] !== (int) $source['number']) {
            return null;
        }
        if ($this->fingerprintReviewReason($keys, $source, $index, $thresholds, (string) $channel->stream_id) !== '') {
            return null;
        }

        return $this->select($hits, 'remapped_name', 2);
    }

    /** Collect distinct services without choosing a winner during lookup. */
    private function lookup(array $keys, array $index, string $bucket): array
    {
        $hits = [];
        foreach ($keys as $key) {
            $lookup = match ($bucket) {
                'by_label' => preg_match('/^\p{Nd}+$/u', $key) === 1 ? '' : $this->labelKey($key, $index['rules']['label_pattern'] ?? '~(?!)~'),
                'by_compact', 'by_profile_compact', 'by_initials', 'by_regional_alias' => CountryRulesRepository::compactKey($key),
                default => $key,
            };
            if ($lookup === '') {
                continue;
            }
            foreach ($index[$bucket][$lookup] ?? [] as $number => $source) {
                if ($bucket !== 'by_label' || $this->compatibleLabels($key, $index['label_keys'][$lookup][$number], $index['rules']['label_pattern'] ?? '~(?!)~')) {
                    $hits[$number] = ['source' => $source, 'key' => $key, 'score' => 100];
                    if (in_array($bucket, ['by_profile_alias', 'by_profile_compact'], true)) {
                        $hits[$number]['profile_alias_key'] = $index['profile_keys'][$number][CountryRulesRepository::compactKey($key)];
                    }
                }
            }
        }

        return $hits;
    }

    /** All structured matches share the same ambiguity and confidence rules. */
    private function select(array $hits, string $label, int $tier = 3, int $score = 100, int $minimum = 0, string $reason = ''): ?array
    {
        if ($hits === []) {
            return null;
        }
        ksort($hits);
        $candidates = array_values(array_map(fn (array $hit): array => [...$hit, 'score' => $score], $hits));
        $best = $candidates[0];

        $result = $this->matched(
            count($hits) === 1 && $score >= $minimum && $reason === '' ? 'auto_apply' : 'needs_review',
            $tier, $label.':'.$best['key'], $best['source'], $score, array_slice($candidates, 0, 5), $reason,
        );
        if (isset($best['profile_alias_key'])) {
            $result['profile_alias_key'] = $best['profile_alias_key'];
        }

        return $result;
    }

    /**
     * A regional label can use a national service only when the catalogue has
     * that exact base name and provides no regional versions of that service.
     */
    private function regionalLabelResult(array $keys, array $sourceIndex): ?array
    {
        $hits = [];
        foreach ($keys as $key) {
            $base = $this->withoutRegion($key, $sourceIndex['region_pattern']);
            if ($base === null) {
                continue;
            }
            $base = $this->countryRules->normalize($base, $sourceIndex['rules']);
            $compact = CountryRulesRepository::compactKey($base);
            if (isset($sourceIndex['regional_bases'][$compact])) {
                continue;
            }
            $baseHits = $this->lookup([$base], $sourceIndex, 'by_compact')
                + $this->lookup([$base], $sourceIndex, 'by_profile_compact');
            foreach ($baseHits as $number => $hit) {
                $source = $hit['source'];
                // A derived region-free alias must not choose a different
                // region from the one explicitly requested by the provider.
                if ($this->withoutRegion($sourceIndex['norm_by_number'][$number], $sourceIndex['region_pattern']) === null) {
                    $hits[$number] = [...$hit, 'key' => $key];
                }
            }
        }

        return $this->select($hits, 'regional_label');
    }

    private function regionPattern(array $rules): ?string
    {
        $regions = [];
        foreach (array_keys($rules['region_abbrevs'] ?? []) as $region) {
            $name = str_replace('_', ' ', mb_strtoupper((string) $region, 'UTF-8'));
            $regions[] = $name;
            // Compass subdivisions can also appear as broad provider labels.
            // Do not turn a name such as "Northern Ireland" into "Ireland".
            if (preg_match($rules['direction_pattern'] ?? '~(?!)~', $name, $parts) === 1) {
                $regions[] = $parts[1];
                $regions[] = $parts[2];
            }
        }
        foreach ($rules['country_tokens'] ?? [] as $region) {
            $regions[] = $this->countryRules->normalize((string) $region, $rules);
        }
        $regions = array_values(array_unique(array_filter($regions)));
        usort($regions, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $regions === [] ? null : '/\s+(?:'.implode('|', array_map(fn (string $region): string => preg_quote($region, '/'), $regions)).')$/';
    }

    private function withoutRegion(string $key, ?string $pattern): ?string
    {
        if ($pattern === null) {
            return null;
        }
        $suffix = '';
        if (preg_match('/\s*(\+\d+)$/', $key, $matches) === 1) {
            $suffix = ' '.$matches[1];
            $key = substr($key, 0, -strlen($matches[0]));
        }
        $base = preg_replace($pattern, '', $key, 1, $count);

        return $count === 1 && $base !== '' ? $base.$suffix : null;
    }

    /**
     * A provider may supply alternative labels separated by a slash or a
     * spaced dash. Keep every recognised alternative; two different services
     * require review even when the first label happens to match exactly.
     *
     * @param  array<int, array{raw: string, normalized: string}>  $names
     */
    private function compositeResult(array $names, array $sourceIndex, array $thresholds, array $rules): ?array
    {
        $hits = [];
        foreach ($names as $name) {
            $parts = preg_split('~(?<!\d)/(?!\d)|\s+[-|]\s+~u', $name['raw']) ?: [];
            if (count($parts) < 2 || count($parts) > 4) {
                continue;
            }
            foreach ($parts as $part) {
                $key = $this->countryRules->normalize($part, $rules);
                if (mb_strlen(CountryRulesRepository::compactKey($key), 'UTF-8') < (int) $thresholds['min_alias_chars']
                    && count($this->tokens($key)) < (int) $thresholds['min_alias_words']) {
                    continue;
                }
                $hits += $this->lookup([$key], $sourceIndex, 'by_compact')
                    + $this->lookup([$key], $sourceIndex, 'by_label')
                    + $this->lookup([$key], $sourceIndex, 'by_profile_compact');
            }
        }
        if ($hits === []) {
            return null;
        }
        $reason = '';
        // A suffix on the whole label still belongs to the stream. Splitting
        // must never erase a timeshift or a numbered service.
        foreach ($names as $name) {
            $query = $name['normalized'];
            if (count($hits) === 1 && $this->identityMarkers($query) !== $this->identityMarkers(reset($hits)['key'])) {
                $reason = 'Composite label contains additional channel numbers or timeshifts.';
            }
        }

        return $this->select($hits, 'composite', reason: $reason);
    }

    private function initialsResult(array $keys, array $sourceIndex, array $thresholds): ?array
    {
        $hits = $this->lookup($keys, $sourceIndex, 'by_initials');
        foreach ($keys as $key) {
            $hits += $this->lookup($this->initialVariants($key), $sourceIndex, 'by_compact');
        }

        return $this->select($hits, 'initials', score: 95, minimum: (int) $thresholds['min_auto_score']);
    }

    /**
     * Recognise unambiguous shortened words from the current catalogue, such
     * as a provider truncating a word or omitting a plural suffix.
     */
    private function abbreviationResult(array $keys, array $sourceIndex, array $thresholds): ?array
    {
        $hits = [];
        foreach ($keys as $query) {
            $queryWords = $this->tokens($query);
            foreach ($sourceIndex['fuzzy'] as $candidate) {
                $words = $sourceIndex['tokens'][$candidate['key']];
                if (count($words) !== count($queryWords)) {
                    continue;
                }
                $exact = 0;
                $shortened = [];
                $expanded = false;
                foreach ($words as $offset => $word) {
                    $queryWord = $queryWords[$offset];
                    if ($word === $queryWord) {
                        $exact++;

                        continue;
                    }
                    if (preg_match('/[^\p{L}\p{M}]/u', $word.$queryWord) === 1
                        || min(mb_strlen($word, 'UTF-8'), mb_strlen($queryWord, 'UTF-8')) < 2
                        || (! str_starts_with($word, $queryWord) && ! str_starts_with($queryWord, $word))) {
                        continue 2;
                    }
                    $shortened[] = min(mb_strlen($word, 'UTF-8'), mb_strlen($queryWord, 'UTF-8'));
                    $expanded = $expanded || (str_starts_with($queryWord, $word)
                        && ! in_array(substr($queryWord, strlen($word)), $sourceIndex['rules']['plural_suffixes'] ?? [], true));
                }
                // Extra word endings and short abbreviations need two
                // unchanged words; they may identify a different service.
                if ($exact === 0 || ($exact < 2 && ($expanded || ($shortened !== [] && min($shortened) <= (int) $thresholds['max_short_token_len'])))) {
                    continue;
                }
                $hits[(int) $candidate['source']['number']] = [
                    ...$candidate,
                    'score' => 95,
                ];
            }
        }

        return $this->select($hits, 'abbreviation', score: 95, minimum: (int) $thresholds['min_auto_score']);
    }

    /**
     * @param  array<int, string>  $keys
     * @param  array<string, mixed>  $sourceIndex
     * @param  array<string, int|float>  $thresholds
     * @return MatchResult
     */
    private function fuzzyResult(array $keys, array $sourceIndex, array $thresholds, string $streamId): array
    {
        $candidatesByNumber = [];
        $queryWords = array_map($this->tokens(...), $keys);
        foreach ($sourceIndex['fuzzy'] as $candidate) {
            $best = null;
            foreach ($keys as $offset => $key) {
                $hit = $this->fuzzyScore($key, $candidate['key'], $thresholds, $queryWords[$offset], $sourceIndex['tokens'][$candidate['key']]);
                if (! $hit) {
                    continue;
                }

                if ($best === null || [$hit['sort_score'], $hit['score']] > [$best['sort_score'], $best['score']]) {
                    $best = [
                        ...$hit,
                        'query' => $key,
                    ];
                }
            }

            if ($best === null) {
                continue;
            }

            $source = $candidate['source'];
            $number = (int) $source['number'];
            if (! isset($candidatesByNumber[$number]) || [$best['sort_score'], $best['score']] > [$candidatesByNumber[$number]['sort_score'], $candidatesByNumber[$number]['score']]) {
                $candidatesByNumber[$number] = [
                    'source' => $source,
                    'key' => $candidate['key'],
                    'query' => $best['query'],
                    'score' => $best['score'],
                    'sort_score' => $best['sort_score'],
                ];
            }
        }

        $candidates = array_values($candidatesByNumber);
        usort($candidates, fn (array $left, array $right): int => [$right['sort_score'], $right['score'], -$right['source']['number']]
            <=> [$left['sort_score'], $left['score'], -$left['source']['number']]);

        $best = $candidates[0] ?? null;
        if (! $best) {
            return $this->unmatched();
        }

        $runner = $candidates[1] ?? null;
        $runnerSortScore = (int) ($runner['sort_score'] ?? 0);
        $margin = (int) $best['sort_score'] - $runnerSortScore;
        $decision = $best['score'] >= (int) $thresholds['min_auto_score'] && $margin >= (int) $thresholds['min_auto_margin']
            ? 'auto_apply'
            : 'needs_review';

        if ($decision === 'needs_review' && $runner && $best['score'] >= (int) $thresholds['min_auto_score']) {
            $decision = $this->siblingMarginAllowsAuto($best, $runner, $sourceIndex) ? 'auto_apply' : 'needs_review';
        }

        $reason = $this->fuzzyReviewReason((string) $best['query'], $best['source'], $sourceIndex, $thresholds, $streamId);
        if ($reason !== '') {
            $decision = 'needs_review';
        }
        if ($decision === 'needs_review' && $reason === '') {
            $reason = $best['score'] < (int) $thresholds['min_auto_score']
                ? 'Candidate score is below the automatic matching threshold.'
                : 'Candidate does not have a sufficient lead over other source channels.';
        }

        return $this->matched($decision, 4, 'fuzzy:'.$best['key'], $best['source'], (int) $best['score'], array_slice($candidates, 0, 5), $reason);
    }

    /**
     * @param  SourceEntry  $source
     * @param  list<MatchCandidate>  $candidates
     * @return MatchResult
     */
    private function matched(string $decision, int $tier, string $matchedOn, array $source, int $score = 100, array $candidates = [], string $reason = ''): array
    {
        if (($source['guide_valid'] ?? true) === false) {
            $decision = 'needs_review';
            $reason = 'Source channel number is absent from the selected guide.';
        }
        if ($decision === 'needs_review' && $reason === '') {
            $reason = count($candidates) > 1
                ? 'Name identifies more than one source channel.'
                : 'Name variant needs confirmation before automatic matching.';
        }

        return [
            'decision' => $decision,
            'tier' => $tier,
            'score' => $score,
            'matched_on' => $matchedOn,
            'source' => $source,
            'candidates' => $candidates,
            'review_reason' => $reason,
        ];
    }

    /**
     * @param  list<MatchCandidate>  $candidates
     */
    private function candidateSummary(array $candidates): string
    {
        return implode(' | ', array_map(
            fn (array $candidate): string => "{$candidate['source']['name']} ({$candidate['source']['number']}) score={$candidate['score']}",
            $candidates,
        ));
    }

    /**
     * @param  array<string, mixed>  $index
     * @param  array<string, mixed>  $source
     */
    private function indexValue(array &$index, string $bucket, string $key, array $source): void
    {
        if ($key === '') {
            return;
        }

        $index[$bucket][$key][(int) $source['number']] = $source;
        $index['by_compact'][CountryRulesRepository::compactKey($key)][(int) $source['number']] = $source;
        // The same normalized alias can appear in both the source and guide.
        // Index its variants once while preserving the exact lookup buckets.
        $variantId = $source['number'].':'.$key;
        if (isset($index['fuzzy'][$variantId])) {
            return;
        }
        foreach ($this->initialVariants($key) as $variant) {
            $index['by_initials'][$variant][(int) $source['number']] = $source;
        }
        $labelKey = $this->labelKey($key, $index['rules']['label_pattern'] ?? '~(?!)~');
        if ($labelKey !== '') {
            $index['by_label'][$labelKey][(int) $source['number']] = $source;
            $index['label_keys'][$labelKey][(int) $source['number']][] = $key;
        }
        $index['fuzzy'][$variantId] = [
            'key' => $key,
            'source' => $source,
        ];
        $index['tokens'][$key] ??= $this->tokens($key);
    }

    /** Initials retain an unchanged identifying word and all service numbers. */
    private function initialVariants(string $key): array
    {
        $words = preg_split('/\s+|(?<=\p{L})(?=\d)|(?<=\d)(?=\p{L})/u', $key) ?: [];
        $variants = [];
        for ($start = 0; $start < count($words) - 1; $start++) {
            for ($length = 2; $length <= min(4, count($words) - $start); $length++) {
                $span = array_slice($words, $start, $length);
                $context = [...array_slice($words, 0, $start), ...array_slice($words, $start + $length)];
                if ($context === [] || preg_match('/^[\p{L}\p{M} ]+$/u', implode(' ', $span)) !== 1
                    || ! array_filter($context, fn (string $word): bool => mb_strlen($word, 'UTF-8') > 2 && preg_match('/^[\p{L}\p{M}]+$/u', $word) === 1)) {
                    continue;
                }
                $initials = implode('', array_map(fn (string $word): string => mb_substr($word, 0, 1, 'UTF-8'), $span));
                $variant = implode('', [...array_slice($words, 0, $start), $initials, ...array_slice($words, $start + $length)]);
                $variants[] = $variant;
            }
        }

        return array_values(array_unique($variants));
    }

    private function labelKey(string $value, string $pattern): string
    {
        return CountryRulesRepository::compactKey((string) preg_replace($pattern, '', $value));
    }

    private function compatibleLabels(string $query, array $candidates, string $pattern): bool
    {
        preg_match_all($pattern, $query, $queryLabels);
        foreach ($candidates as $candidate) {
            preg_match_all($pattern, $candidate, $sourceLabels);
            // A label may be omitted or added; replacing one label with a
            // different one can identify a different service.
            if (array_diff($queryLabels[0], $sourceLabels[0]) === []
                || array_diff($sourceLabels[0], $queryLabels[0]) === []) {
                return true;
            }
        }

        return false;
    }

    private function identityMarkers(string $value): array
    {
        preg_match_all('/\p{Nd}+/u', $value, $numbers);
        preg_match_all('/\+\p{Nd}*/u', $value, $timeshifts);

        return [$numbers[0], $timeshifts[0]];
    }

    /**
     * @param  array<string, int|float>  $thresholds
     * @param  array<int, string>  $queryWords
     * @param  array<int, string>  $candidateWords
     * @return array{score: int, sort_score: int}|null
     */
    private function fuzzyScore(string $query, string $candidate, array $thresholds, array $queryWords, array $candidateWords): ?array
    {
        // Score with token sort/set, full-ratio, and partial-ratio paths to mirror the Python reference.
        $threshold = (int) $thresholds['fuzzy_threshold'];
        sort($queryWords);
        sort($candidateWords);
        $sortScore = $this->similarityRatio(implode(' ', $queryWords), implode(' ', $candidateWords));
        $bestScore = $sortScore >= $threshold ? $sortScore : null;
        $sortFloor = (int) $thresholds['sort_floor'];
        $queryTokens = count($queryWords);
        $candidateTokens = count($candidateWords);

        if (
            $queryTokens >= 2
            && $candidateTokens >= (int) $thresholds['min_set_tokens']
            && ($queryTokens <= $candidateTokens || $sortScore >= $sortFloor)
            && ($setScore = $this->tokenSetRatio($queryWords, $candidateWords)) >= $threshold
        ) {
            $bestScore = max($bestScore ?? 0, $setScore);
        }

        $ratioScore = $this->similarityRatio($query, $candidate);
        $lengthRatio = $this->lengthRatio($query, $candidate);
        if (
            $ratioScore >= $threshold
            && $lengthRatio >= (float) $thresholds['min_ratio_len_ratio']
            && ($ratioScore >= (int) $thresholds['min_ratio_score'] || $sortScore >= $sortFloor)
        ) {
            $bestScore = max($bestScore ?? 0, $ratioScore);
        }

        if (
            $lengthRatio >= (float) $thresholds['min_partial_len_ratio']
            && min(mb_strlen($query, 'UTF-8'), mb_strlen($candidate, 'UTF-8')) >= (int) $thresholds['min_partial_len']
            && $ratioScore >= (int) $thresholds['min_partial_ratio_score']
            && $sortScore >= $sortFloor
            && ($partialScore = $this->partialRatio($query, $candidate)) >= $threshold
        ) {
            $bestScore = max($bestScore ?? 0, $partialScore);
        }

        if ($bestScore === null) {
            return null;
        }

        return [
            'score' => (int) $bestScore,
            'sort_score' => $sortScore,
        ];
    }

    /**
     * @param  array<string, mixed>  $best
     * @param  array<string, mixed>  $runner
     * @param  array<string, mixed>  $sourceIndex
     */
    private function siblingMarginAllowsAuto(array $best, array $runner, array $sourceIndex): bool
    {
        // Closely named sibling channels may auto-apply only when the query contains the distinguishing tail token.
        $bestNorm = (string) ($sourceIndex['norm_by_number'][(int) $best['source']['number']] ?? '');
        $runnerNorm = (string) ($sourceIndex['norm_by_number'][(int) $runner['source']['number']] ?? '');
        $bestWords = $this->tokens($bestNorm);
        $runnerWords = $this->tokens($runnerNorm);
        $sharedPrefix = 0;

        foreach ($bestWords as $index => $word) {
            if (($runnerWords[$index] ?? null) !== $word) {
                break;
            }

            $sharedPrefix++;
        }

        $queryWords = array_fill_keys($this->tokens((string) $best['query']), true);
        $bestTail = array_slice($bestWords, $sharedPrefix);

        if ($sharedPrefix < max(count($bestWords) - 1, 1) || $bestTail === []) {
            return false;
        }

        foreach ($bestTail as $word) {
            if (isset($queryWords[$word])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $sourceIndex
     * @param  array<string, int|float>  $thresholds
     */
    private function fuzzyReviewReason(string $query, array $source, array $sourceIndex, array $thresholds, string $streamId): string
    {
        // Strong scores can still be unsafe when both sides carry unrelated extra tokens.
        $sourceNorm = (string) ($sourceIndex['norm_by_number'][(int) $source['number']] ?? '');
        // Digits identify distinct channels even when the remaining name is
        // almost identical (History2/History, TNT Sports 1/2, and +1 feeds).
        [$queryNumbers, $queryPlus] = $this->identityMarkers($query);
        [$sourceNumbers, $sourcePlus] = $this->identityMarkers($sourceNorm);
        if ($queryPlus !== $sourcePlus) {
            return 'Plus or timeshift suffix differs from the source channel.';
        }
        if ($queryNumbers !== $sourceNumbers && ! $this->samePrimaryService($query, $sourceNorm, $streamId, $sourceIndex['rules'])) {
            return self::NUMBERED_SERVICE_MISMATCH;
        }

        $queryTokens = array_fill_keys($this->tokens($query), true);
        $sourceTokens = array_fill_keys($this->tokens($sourceNorm), true);
        $shared = array_intersect_key($queryTokens, $sourceTokens);
        $queryOnly = array_keys(array_diff_key($queryTokens, $shared));
        $sourceOnly = array_keys(array_diff_key($sourceTokens, $shared));

        if ($queryOnly !== [] && $sourceOnly !== [] && ! $this->hasRelatedToken($queryOnly, $sourceOnly, $thresholds)) {
            return 'Name contains distinguishing words not supported by the candidate.';
        }

        return '';
    }

    /**
     * @param  array<int, string>  $queryOnly
     * @param  array<int, string>  $sourceOnly
     * @param  array<string, int|float>  $thresholds
     */
    private function hasRelatedToken(array $queryOnly, array $sourceOnly, array $thresholds): bool
    {
        foreach ($queryOnly as $queryToken) {
            foreach ($sourceOnly as $sourceToken) {
                // A one-letter change in a short identifier can name a
                // completely different broadcaster, even with shared words.
                if (preg_match('/^[\p{L}\p{M}]+$/u', $queryToken.$sourceToken) === 1
                    && min(mb_strlen($queryToken, 'UTF-8'), mb_strlen($sourceToken, 'UTF-8')) <= max(3, (int) $thresholds['max_short_token_len'])) {
                    continue;
                }

                if ($this->editDistance($queryToken, $sourceToken) <= 1
                    && $this->similarityRatio($queryToken, $sourceToken) >= (int) $thresholds['min_token_similarity']) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $leftTokens  Sorted words, including duplicates.
     * @param  array<int, string>  $rightTokens  Sorted words, including duplicates.
     */
    private function tokenSetRatio(array $leftTokens, array $rightTokens): int
    {
        $leftTokens = array_unique($leftTokens);
        $rightTokens = array_unique($rightTokens);

        $shared = array_values(array_intersect($leftTokens, $rightTokens));
        $leftDiff = array_values(array_diff($leftTokens, $shared));
        $rightDiff = array_values(array_diff($rightTokens, $shared));

        if ($shared === []) {
            return 0;
        }

        $sharedText = implode(' ', $shared);
        $leftText = implode(' ', [...$shared, ...$leftDiff]);
        $rightText = implode(' ', [...$shared, ...$rightDiff]);

        return max(
            $this->similarityRatio($sharedText, $leftText),
            $this->similarityRatio($sharedText, $rightText),
            $this->similarityRatio($leftText, $rightText),
        );
    }

    private function partialRatio(string $left, string $right): int
    {
        [$short, $long] = mb_strlen($left, 'UTF-8') <= mb_strlen($right, 'UTF-8') ? [$left, $right] : [$right, $left];
        $length = mb_strlen($short, 'UTF-8');

        if ($length === 0) {
            return 0;
        }

        if (str_contains($long, $short)) {
            return 100;
        }

        $best = 0;
        $lastOffset = mb_strlen($long, 'UTF-8') - $length;
        for ($offset = 0; $offset <= $lastOffset; $offset++) {
            $best = max($best, $this->similarityRatio($short, mb_substr($long, $offset, $length, 'UTF-8')));
        }

        return $best;
    }

    private function lengthRatio(string $left, string $right): float
    {
        $leftLength = mb_strlen($left, 'UTF-8');
        $rightLength = mb_strlen($right, 'UTF-8');

        return min($leftLength, $rightLength) / max($leftLength, $rightLength, 1);
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $value): array
    {
        return array_values(array_filter(explode(' ', $value), fn (string $token): bool => $token !== ''));
    }

    private function similarityRatio(string $left, string $right): int
    {
        if ($left === '' && $right === '') {
            return 100;
        }

        if ($left === '' || $right === '') {
            return 0;
        }

        $maxLength = max(mb_strlen($left, 'UTF-8'), mb_strlen($right, 'UTF-8'));
        $score = (int) round((1 - ($this->editDistance($left, $right) / $maxLength)) * 100);

        return max(0, min(100, $score));
    }

    /** Count character edits; UTF-8 bytes must not inflate similarity. */
    private function editDistance(string $left, string $right): int
    {
        if (mb_check_encoding($left.$right, 'ASCII')) {
            return levenshtein($left, $right);
        }

        $right = mb_str_split($right, 1, 'UTF-8');
        $previous = range(0, count($right));
        foreach (mb_str_split($left, 1, 'UTF-8') as $i => $character) {
            $row = [$i + 1];
            foreach ($right as $j => $other) {
                $row[] = min($row[$j] + 1, $previous[$j + 1] + 1, $previous[$j] + ($character !== $other));
            }
            $previous = $row;
        }

        return $previous[count($right)];
    }

    /**
     * @return MatchResult
     */
    private function unmatched(int $score = 0, string $reason = 'No confident name or alias match in the selected source.'): array
    {
        return [
            'decision' => 'unmatched',
            'tier' => null,
            'score' => $score,
            'matched_on' => null,
            'source' => null,
            'candidates' => [],
            'review_reason' => $reason,
        ];
    }
}
