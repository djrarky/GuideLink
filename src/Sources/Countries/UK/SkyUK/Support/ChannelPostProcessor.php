<?php

namespace AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support;

use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;

class ChannelPostProcessor
{
    public function __construct(
        private readonly CountryRulesRepository $countries = new CountryRulesRepository,
    ) {}

    /**
     * @param  array<int, array{number: int, name: string, category: string, aliases: array<int, string>, stream_id: string, guide_valid: bool}>  $parsed
     * @param  array<string, string>|null  $regionalRenames
     * @param  array<string, array<int, string>>|null  $regionalAliases
     * @return array<int, array{number: int, name: string, category: string, aliases: array<int, string>, stream_id: string, guide_valid: bool, uhd?: bool}>
     */
    public function finish(
        array $parsed,
        ?array $regionalRenames = null,
        ?array $regionalAliases = null,
    ): array {
        $deduped = $this->removeSimulcasts($this->dedupeByNumber($parsed));
        $this->applyRegionalNames($deduped, $regionalRenames, $regionalAliases);

        foreach ($deduped as &$entry) {
            unset($entry['_source_priority'], $entry['_uhd']);
        }
        unset($entry);
        usort($deduped, fn (array $left, array $right): int => $left['number'] <=> $right['number']);

        return $deduped;
    }

    /**
     * @param  array<int, array<string, mixed>>  $parsed
     * @return array<int, array<string, mixed>>
     */
    private function dedupeByNumber(array $parsed): array
    {
        $byNumber = [];
        $priorities = [];
        $rules = $this->countries->resolve(['country' => 'uk'], []);
        foreach ($parsed as $entry) {
            $number = (int) $entry['number'];
            $priority = (int) ($entry['_source_priority'] ?? 1);
            $priorities[$number] = max($priority, $priorities[$number] ?? $priority);
        }
        foreach ($parsed as $entry) {
            $number = (int) $entry['number'];
            if ((int) ($entry['_source_priority'] ?? 1) !== $priorities[$number]) {
                continue;
            }
            if (! isset($byNumber[$number])) {
                $byNumber[$number] = $entry;

                continue;
            }
            if ($this->countries->lookupKey($entry['name'], $rules) !== $this->countries->lookupKey($byNumber[$number]['name'], $rules)) {
                throw new \RuntimeException("Source contains conflicting services at channel number [{$number}]. Refusing to combine their identities.");
            }

            if (strcasecmp($entry['name'], $byNumber[$number]['name']) !== 0) {
                $byNumber[$number]['aliases'][] = $entry['name'];
            }

            $byNumber[$number]['aliases'] = array_values(array_unique([
                ...$byNumber[$number]['aliases'],
                ...$entry['aliases'],
            ]));
        }

        return array_values($byNumber);
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @return array<int, array<string, mixed>>
     */
    private function removeSimulcasts(array $entries): array
    {
        $lowestByName = [];
        foreach ($entries as $entry) {
            $quality = (int) ($entry['_uhd'] ?? false);
            foreach ([$entry['name'], ...$entry['aliases']] as $name) {
                $key = strtolower((string) $name);
                if ($key !== '' && $entry['number'] < ($lowestByName[$quality][$key] ?? PHP_INT_MAX)) {
                    $lowestByName[$quality][$key] = $entry['number'];
                }
            }
        }

        $kept = [];
        foreach ($entries as $entry) {
            $quality = (int) ($entry['_uhd'] ?? false);
            $key = strtolower($entry['name']);
            if (($lowestByName[$quality][$key] ?? $entry['number']) !== $entry['number']) {
                continue;
            }
            // Keep one numbered UHD companion. A standalone UHD service keeps
            // its existing canonical name and remains matchable without a badge.
            if ($quality && isset($lowestByName[0][$key])) {
                $entry['uhd'] = true;
                $entry['name'] .= ' UHD';
            }
            $kept[] = $entry;
        }

        return $kept;
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @param  array<string, string>|null  $regionalRenames
     * @param  array<string, array<int, string>>|null  $regionalAliases
     */
    private function applyRegionalNames(array &$entries, ?array $regionalRenames, ?array $regionalAliases): void
    {
        foreach ($entries as &$entry) {
            $key = strtolower((string) $entry['name']);
            if (($entry['category'] ?? '') !== 'Regional' && isset($regionalRenames[$key])) {
                $entry['name'] = $regionalRenames[$key];
                $key = strtolower((string) $entry['name']);
            }

            if (isset($regionalAliases[$key])) {
                $entry['aliases'] = array_values(array_unique([
                    ...$entry['aliases'],
                    ...$regionalAliases[$key],
                ]));
            }
        }
        unset($entry);
    }
}
