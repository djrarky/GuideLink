<?php

namespace AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support;

use AppLocalPlugins\GuideLink\Sources\Contracts\ChannelSource;
use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;
use DOMDocument;
use DOMElement;

abstract class AbstractChannelSource implements ChannelSource
{
    protected readonly ChannelNameExtractor $names;

    protected readonly ChannelPostProcessor $postProcessor;

    private readonly string $checksum;

    protected readonly HtmlTable $html;

    protected readonly RegionRules $regions;

    public function __construct(protected readonly CountryRulesRepository $countryRules, string $body)
    {
        // Preserve the existing single-feed checksum format (empty region body).
        $this->checksum = hash('sha256', "\0".$body);
        $this->html = new HtmlTable;
        $this->regions = new RegionRules;
        $this->names = new ChannelNameExtractor($this->html);
        $this->postProcessor = new ChannelPostProcessor($this->countryRules);
    }

    public function checksum(): string
    {
        return $this->checksum;
    }

    /**
     * @param  array<int, string>  $headingTags
     * @param  array<string, string>  $categories
     * @return array<int, array{section: string, category: string, table: DOMElement}>
     */
    protected function sectionTables(DOMDocument $document, array $headingTags, array $categories): array
    {
        $tables = [];
        foreach ($this->html->elements($document, $headingTags) as $heading) {
            $section = $this->html->sectionName($heading);
            if (! isset($categories[$section])) {
                continue;
            }

            $table = $this->html->nextSortableTable($heading);
            if ($table) {
                $tables[] = [
                    'section' => $section,
                    'category' => $categories[$section],
                    'table' => $table,
                ];
            }
        }

        return $tables;
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<int, string>
     */
    protected function countryTokens(array $rules): array
    {
        return array_values(array_map(
            fn (mixed $token): string => strtolower((string) $token),
            $rules['country_tokens'] ?? [],
        ));
    }

    /**
     * @param  array<string, array<int, string>>  $target
     * @param  array<string, array<int, string>>  $aliases
     */
    protected function mergeRegionalAliases(array &$target, array $aliases): void
    {
        foreach ($aliases as $name => $values) {
            $target[$name] = [...($target[$name] ?? []), ...$values];
        }
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    protected function regionalSuffix(string $exclusion, array $rules): string
    {
        return trim($this->countryRules->substitute(ucwords($exclusion), $rules['excl_suffix_cleanup'] ?? [], 'i'));
    }

    /**
     * @return array<int, string>
     */
    protected function regionalParts(string $exclusion): array
    {
        return array_values(array_filter(array_map(
            fn (string $part): string => trim($part),
            preg_split('/[,&]/', strtolower($exclusion)) ?: [],
        )));
    }

    /**
     * @param  array<int, string>  $parts
     * @param  array<int, string>  $regionValues
     */
    protected function isOwnRegion(string $exclusion, array $parts, array $regionValues, array $rules): bool
    {
        if ($regionValues === []) {
            return false;
        }

        $values = array_map(
            fn (string $value): string => strtolower(CountryRulesRepository::normalizeSeparators($value, $rules)),
            [$exclusion, ...$parts],
        );

        return array_intersect($values, $regionValues) !== [];
    }

    protected function entry(int $number, string $name, string $category, array $aliases = []): array
    {
        return [
            'number' => $number,
            'name' => $name,
            'category' => $category,
            'aliases' => array_values(array_filter($aliases, fn (string $alias): bool => $alias !== '')),
            'stream_id' => '',
            'guide_valid' => true,
        ];
    }
}
