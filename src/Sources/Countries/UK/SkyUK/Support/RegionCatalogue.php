<?php

namespace AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support;

use AppLocalPlugins\GuideLink\Support\JsonFile;

/** Versioned Sky region identities and primary service IDs; no network lookup. */
final class RegionCatalogue
{
    public function resolve(int|string|null $selection): array
    {
        $regions = JsonFile::read(dirname(__DIR__).'/sky-regions.json', 'Sky region catalogue')['regions'];
        $selection = trim((string) ($selection ?? 1));
        foreach ($regions as $region) {
            if ((string) $region['num'] === $selection) {
                return $region;
            }
        }
        // Prefer a region name over a broader BBC/ITV area shared by several IDs.
        foreach (['name', 'bbc_one', 'itv'] as $field) {
            $matches = array_values(array_filter($regions, fn (array $region): bool => strcasecmp($region[$field], $selection) === 0));
            if ($matches !== []) {
                // Equivalent names can refer to multiple IDs with identical feeds.
                if (count(array_unique(array_map(fn (array $r): string => json_encode($r['services']), $matches))) > 1) {
                    throw new \RuntimeException("Sky region [{$selection}] is ambiguous; select its region number.");
                }

                return $matches[0];
            }
        }

        throw new \RuntimeException("Sky region [{$selection}] was not found in the bundled region catalogue.");
    }
}
