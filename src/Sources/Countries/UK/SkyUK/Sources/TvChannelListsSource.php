<?php

namespace AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Sources;

use AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support\AbstractChannelSource;
use AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support\RegionParser;
use AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support\TvChannelListsChanges;
use AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support\TvChannelListsWiki;
use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;
use AppLocalPlugins\GuideLink\Support\UhdVariants;
use DOMElement;
use RuntimeException;

class TvChannelListsSource extends AbstractChannelSource
{
    private const SECTION_CATEGORIES = [
        'entertainment & documentaries' => 'Entertainment',
        'secondary entertainment & documentaries' => 'Entertainment',
        'movies' => 'Movies',
        'secondary movies' => 'Movies',
        'music' => 'Music',
        'sports' => 'Sports',
        'secondary sports' => 'Sports',
        'interactive sports' => 'Sports',
        'news' => 'News',
        'secondary news' => 'News',
        'religion' => 'Religion',
        'kids' => 'Children',
        'secondary kids' => 'Children',
        'shopping' => 'Shopping',
        'international' => 'International',
        'secondary international' => 'International',
        'adult' => 'Adult',
        'regional & interactive' => 'Entertainment',
        'other' => 'Entertainment',
        'ultra hd & hdr' => 'Entertainment',
    ];

    private readonly RegionParser $mapping;

    private readonly TvChannelListsChanges $changes;

    /** @var array<int, array{section: string, category: string, table: DOMElement}> */
    private readonly array $sections;

    public static function definition(): array
    {
        return ['url' => TvChannelListsWiki::url(), 'format' => 'json'];
    }

    public function __construct(CountryRulesRepository $countryRules, string $body)
    {
        parent::__construct($countryRules, $body);
        $articles = TvChannelListsWiki::read($body);
        $this->mapping = new RegionParser($articles['regions'], $this->html);
        $this->changes = new TvChannelListsChanges($articles['changes'], $this->html, $countryRules);
        $document = $this->html->document($articles['channels']);
        $this->sections = $this->sectionTables($document, ['h2', 'h3', 'h4'], self::SECTION_CATEGORIES);
        if ($this->sections === []) {
            throw new RuntimeException('TV Channel Lists returned no Sky Q channel tables.');
        }
    }

    public function region(int|string $selection): array
    {
        return $this->mapping->resolve($selection);
    }

    public function channelsForRegion(int|string $selection): array
    {
        $region = $this->region($selection);
        $rules = $this->countryRules->resolve(['country' => 'uk'], []);
        $ireland = ($region['country'] ?? '') === 'Ireland';
        $tokens = $this->regions->tokens($region);
        $regionValues = $this->regions->values($region, $tokens, $rules);
        $countryTokens = $this->countryTokens($rules);
        $regionalRenames = [];
        $regionalAliases = [];
        $parsed = [];

        foreach ($this->sections as $section) {
            $table = $section['table'];
            $category = $section['category'];
            $isRegional = str_contains($section['section'], 'regional');
            if ($ireland && $isRegional) {
                continue; // This table lists UK-only regional alternates.
            }
            $grid = $this->html->cellGrid($table);
            $headers = array_map($this->html->text(...), $grid[0] ?? []);
            $nameColumn = $this->html->findColumn($headers, ['channel name']);
            if ($nameColumn < 0) {
                throw new RuntimeException('TV Channel Lists is missing a channel name column.');
            }

            if ($isRegional) {
                // Regional rows build rename/alias maps first; main entries are renamed after all rows are parsed.
                [$rows, $renames, $aliases] = $this->regionalRows($table, $nameColumn, $regionValues, $countryTokens, $rules);
                $parsed = [...$parsed, ...$rows];
                $regionalRenames = [...$regionalRenames, ...$renames];
                $this->mergeRegionalAliases($regionalAliases, $aliases);

                continue;
            }

            $parsed = [...$parsed, ...$this->standardRows($grid, $headers, $nameColumn, $ireland, $tokens, $category, $rules)];
        }

        $entries = $this->postProcessor->finish($parsed, $regionalRenames, $regionalAliases);

        return $this->changes->apply($entries, $this->regions, $ireland ? ['Ire', 'Ireland'] : $tokens, $rules);
    }

    /**
     * @param  list<list<DOMElement>>  $grid
     * @param  list<string>  $headers
     * @param  list<string>  $tokens
     */
    private function standardRows(array $grid, array $headers, int $nameColumn, bool $ireland, array $tokens, string $category, array $rules): array
    {
        // A spanning EPG heading covers different sets of columns per genre.
        // Resolve the market after expanding rowspans, including continuation rows.
        $grouped = strtolower($headers[0] ?? '') === 'epg';
        $columns = $grouped ? array_map($this->html->text(...), $grid[1] ?? []) : $headers;
        $columns = array_map('strtolower', $columns);
        $numberColumn = array_search($ireland ? 'ire' : 'uk', $columns, true);
        if ($numberColumn === false) {
            if (in_array('eng', $columns, true)) {
                return []; // Hidden four-digit event services have no UK channel slot.
            }
            throw new RuntimeException('TV Channel Lists is missing the selected EPG column.');
        }

        $regionColumn = $ireland ? -1 : $this->html->findColumn($columns, ['region']);
        $notesColumn = $this->html->findColumn($headers, ['notes']);
        $rows = [];
        foreach (array_slice($grid, $grouped ? 2 : 1) as $cells) {
            $numberCell = $cells[$numberColumn] ?? null;
            if (! $numberCell || ! preg_match('/^([1-9]\d{2})(?:\s*\([^)]*\))?$/D', $this->html->text($numberCell), $number)) {
                continue;
            }
            if ($regionColumn >= 0 && isset($cells[$regionColumn])
                && ! $this->regions->applies($this->html->text($cells[$regionColumn]), $tokens, $rules)) {
                continue;
            }
            $nameCell = $cells[$nameColumn] ?? null;
            if (! $nameCell) {
                throw new RuntimeException('TV Channel Lists has a numbered row without a name cell.');
            }
            [$name, $alias] = $this->names->channel($nameCell);
            // Two broadcasters can time-share one numbered service with an explicit EPG label.
            if (isset($cells[$notesColumn]) && preg_match('/^Labelled (.+)$/D', $this->html->text($cells[$notesColumn]), $label)) {
                $name = $label[1];
            }
            $name = UhdVariants::withoutBadge($name);
            if ($name === '' || strlen($name) > 80) {
                throw new RuntimeException('TV Channel Lists has an invalid numbered channel name.');
            }
            $entry = $this->entry((int) $number[1], $name, $category, $alias !== '' ? [$alias] : []);
            if ($nameCell->hasAttribute('data-sort-alias')) {
                $entry['_sort_alias'] = $nameCell->getAttribute('data-sort-alias');
            }
            $entry['_uhd'] = $nameCell->hasAttribute('data-uhd') || UhdVariants::isUhd($this->html->text($nameCell));
            $rows[] = $entry;
        }

        return $rows;
    }

    /**
     * @param  array<int, string>  $regionValues
     * @param  array<int, string>  $countryTokens
     * @param  array<string, mixed>  $rules
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, string>, 2: array<string, array<int, string>>}
     */
    private function regionalRows(DOMElement $table, int $nameColumn, array $regionValues, array $countryTokens, array $rules): array
    {
        $rows = [];
        $renames = [];
        $aliases = [];

        foreach ($this->html->grid($table) as $gridRow) {
            // The resolved grid makes TVChannelLists regional rowspan/colspan rows behave like Python lists.
            if (count($gridRow) < 3 || preg_match('/^([1-9]\d{2})$/D', trim($gridRow[0]), $matches) !== 1) {
                continue;
            }

            $number = (int) $matches[1];
            $exclusion = strtolower(trim($gridRow[1] ?? ''));
            if ($exclusion === '' && ! empty($gridRow[$nameColumn])) {
                $rows[] = $this->entry($number, trim($gridRow[$nameColumn]), 'Entertainment');

                continue;
            }
            if (! str_starts_with($exclusion, 'excl.')) {
                continue;
            }
            $exclusion = trim(substr($exclusion, 5));

            $name = trim((string) ($gridRow[$nameColumn] ?? ''));
            $name = preg_replace('/\s*(HD|SD|UHD|4K)\b/i', '', $name) ?? $name;
            preg_match('/\s*\(([^)]+)\)\s*$/', $name, $feed);
            $name = preg_replace('/\s*\([^)]+\)\s*$/', '', $name) ?? $name;
            $name = trim($name);
            if ($name === '') {
                continue;
            }

            $suffix = trim($feed[1] ?? '') ?: $this->regionalSuffix($exclusion, $rules);
            $parts = $this->regionalParts($exclusion);
            $isOwnRegion = $this->isOwnRegion($exclusion, $parts, $regionValues, $rules);
            $isCountryCompound = count($parts) > 1 && count(array_diff($parts, $countryTokens)) === 0;

            if ($isOwnRegion) {
                if ($suffix !== '') {
                    if ($isCountryCompound) {
                        foreach ($parts as $part) {
                            $aliases[strtolower($name)][] = $name.' '.ucwords($part);
                        }
                    } else {
                        $renames[strtolower($name)] = $name.' '.$suffix;
                    }
                }
            } else {
                $rows[] = $this->entry(
                    $number,
                    $suffix === '' ? $name : $name.' '.$suffix,
                    'Regional',
                );
            }
        }

        return [$rows, $renames, $aliases];
    }
}
