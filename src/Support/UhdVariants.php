<?php

namespace AppLocalPlugins\GuideLink\Support;

/** Keep the guide's HD/UHD numbering even when the listings assume a UHD subscription. */
final class UhdVariants
{
    private const BADGE = '/(?:UHD|\bUltra[\s-]*HD|\b4K|\b2160p)\b/i';

    /** Alias conflicts are local to the same matcher index. */
    public static function ownerKey(array $entry, string $key): string
    {
        return ! empty($entry['uhd']) ? 'uhd:'.$key : $key;
    }

    public static function isUhd(string $name): bool
    {
        // Sky appends the badge to short labels too, e.g. SkySpDartsUHD.
        return preg_match(self::BADGE, $name) === 1;
    }

    public static function withoutBadge(string $name): string
    {
        return trim(preg_replace(self::BADGE, ' ', $name) ?? $name);
    }

    public static function labelled(array $names): bool
    {
        foreach ($names as $name) {
            if (self::isUhd($name)) {
                return true;
            }
        }

        return false;
    }

    private static function standardLabel(array $names): bool
    {
        foreach ($names as $name) {
            if (! self::isUhd($name) && preg_match('/(?:HD|SD)\b/i', $name)) {
                return true;
            }
        }

        return false;
    }

    /** Only pair identical service names. Never move a service to an unrelated guide number. */
    public static function align(array $entries, array $guideMap, array $guideAliases): array
    {
        if (! in_array(true, array_column($entries, 'uhd'), true)) {
            return $entries;
        }

        $standard = [];
        foreach ($entries as $i => $entry) {
            if (empty($entry['uhd'])) {
                $standard[strtolower($entry['name'])] = $i;
            }
        }

        foreach ($entries as $i => $entry) {
            if (empty($entry['uhd'])) {
                continue;
            }
            $name = self::withoutBadge($entry['name']);
            $other = $standard[strtolower($name)] ?? null;
            if ($other === null) {
                continue;
            }
            $uhdNumber = $entry['number'];
            $standardNumber = $entries[$other]['number'];
            // The secondary range can be classified as Entertainment even for sport.
            $category = $uhdNumber < $standardNumber ? $entry['category'] : $entries[$other]['category'];
            $entries[$i]['category'] = $entries[$other]['category'] = $category;
            if (! isset($guideMap[$uhdNumber], $guideMap[$standardNumber])) {
                // One guide slot is enough for the original unqualified service.
                if (isset($guideMap[$uhdNumber])) {
                    $entries[$other]['number'] = $uhdNumber;
                }
                unset($entries[$i]);

                continue;
            }

            $listedUhd = $guideAliases[$uhdNumber] ?? [];
            $listedStandard = $guideAliases[$standardNumber] ?? [];
            if (self::labelled($listedStandard) && ! self::labelled($listedUhd)) {
                $entries[$i]['number'] = $standardNumber;
                $entries[$other]['number'] = $uhdNumber;
            } elseif (! self::labelled($listedUhd) && self::standardLabel($listedUhd)) {
                // A region can carry HD and SD repeats instead of a UHD pair.
                $entries[$other]['number'] = min($standardNumber, $uhdNumber);
                unset($entries[$i]);
            }
        }

        usort($entries, fn (array $a, array $b): int => $a['number'] <=> $b['number']);

        return $entries;
    }
}
