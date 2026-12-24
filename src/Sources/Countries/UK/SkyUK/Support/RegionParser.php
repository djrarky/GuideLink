<?php

namespace AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support;

use DOMElement;

final class RegionParser
{
    /** @var array<int, array<string, mixed>> */
    private readonly array $regions;

    public function __construct(string $content, private readonly HtmlTable $html = new HtmlTable)
    {
        $this->regions = $this->parse($content);
        if ($this->regions === []) {
            throw new \RuntimeException('TV Channel Lists returned no numbered Sky regions.');
        }
    }

    /** @return array<string, mixed> */
    public function resolve(int|string $selection): array
    {
        $key = trim((string) $selection);
        if (isset($this->regions[$key])) {
            return $this->regions[$key];
        }

        // Area names can span several regions. Prefer the actual Sky region name.
        foreach (['name', 'bbc_one', 'itv'] as $field) {
            $match = null;
            foreach ($this->regions as $region) {
                if ($key === '' || strcasecmp($region[$field], $key) !== 0) {
                    continue;
                }
                // Some region numbers describe exactly the same lineup.
                if ($match !== null && array_diff_assoc($match, $region) !== ['num' => $match['num']]) {
                    throw new \RuntimeException("Sky region [{$key}] is ambiguous. Select its region number.");
                }
                $match ??= $region;
            }
            if ($match !== null) {
                return $match;
            }
        }

        throw new \RuntimeException("Sky region [{$key}] was not found in TV Channel Lists.");
    }

    /** @return array<int, array<string, mixed>> */
    private function parse(string $content): array
    {
        $document = $this->html->document($content);
        $regions = [];
        $country = '';

        foreach ($this->html->elements($document, ['h2', 'h3', 'h4', 'table']) as $element) {
            if ($element->tagName !== 'table') {
                $heading = strtolower($this->html->sectionName($element));
                $country = match (true) {
                    str_contains($heading, 'england') => 'England',
                    str_contains($heading, 'scotland') => 'Scotland',
                    str_contains($heading, 'northern ireland') => 'Northern Ireland',
                    str_contains($heading, 'ireland') => 'Ireland',
                    str_contains($heading, 'wales') => 'Wales',
                    default => '',
                };

                continue;
            }

            if (! $element instanceof DOMElement || ! $this->html->hasClass($element, 'wikitable')) {
                continue;
            }

            $grid = $this->html->grid($element);
            if (count($grid) < 2) {
                continue;
            }

            $headers = $grid[0];
            $numberColumn = $this->html->findColumn($headers, ['region #', 'region']);
            $nameColumn = $this->html->findColumn($headers, ['sky+ app', 'sky region', 'region name']);
            if ($numberColumn < 0 || $nameColumn < 0) {
                continue;
            }

            foreach (array_slice($grid, 1) as $row) {
                $number = trim($row[$numberColumn] ?? '');
                if (! preg_match('/^[1-9]\d*$/D', $number)) {
                    continue;
                }
                if (isset($regions[$number])) {
                    throw new \RuntimeException("TV Channel Lists returned duplicate Sky region [{$number}].");
                }

                $regions[$number] = [
                    'num' => (int) $number,
                    'name' => $row[$nameColumn] ?? '',
                    'country' => $country,
                    'bbc_one' => $row[$this->html->findColumn($headers, ['bbc one'])] ?? '',
                    'bbc_two' => $row[$this->html->findColumn($headers, ['bbc two'])] ?? '',
                    'itv' => $row[$this->html->findColumn($headers, ['stv/itv1 hd', 'itv1 hd', 'stv (or itv1)', 'itv1'])] ?? '',
                    'itv_plus1' => $row[$this->html->findColumn($headers, ['itv1 +1'])] ?? '',
                    'ch4' => $row[$this->html->findColumn($headers, ['channel 4 hd', 'channel 4'])] ?? '',
                    'ch4_plus1' => $row[$this->html->findColumn($headers, ['channel 4 +1'])] ?? '',
                ];
                if ($country === '' || $regions[$number]['name'] === '' || $regions[$number]['bbc_one'] === '') {
                    throw new \RuntimeException("TV Channel Lists returned an incomplete Sky region [{$number}].");
                }
            }
        }

        return $regions;
    }
}
