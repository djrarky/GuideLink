<?php

namespace AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support;

/** Validate Sky identities independently of matching. Never fetch a logo. */
final class SkyServiceIds
{
    /** @return array<int, string>|null Require a one-to-one match with the imported TV lineup. */
    public static function fromIndex(array $services, array $map, array $labels): ?array
    {
        $ids = [];
        $seen = [];
        foreach ($services as $streamId => $service) {
            $sid = $service['service_id'] ?? null;
            if (! is_string($sid) || ! preg_match('/^[1-9][0-9]{0,9}$/D', $sid) || isset($seen[$sid])
                || ! preg_match('/^([0-9]+)\.uk$/D', (string) $streamId, $slot)) {
                return null;
            }
            $seen[$sid] = true;
            if (str_starts_with($slot[1], '0')) {
                continue; // Radio numbers are deliberately outside GuideLink's TV map.
            }
            $number = (int) $slot[1];
            if (($map[$number] ?? null) !== $streamId || ! is_string($service['name'] ?? null)
                || ($labels[$number] ?? null) !== $service['name']) {
                return null;
            }
            $ids[$number] = $sid;
        }

        return count($ids) === count($map) ? $ids : null;
    }

    private const LOGO = '~^https://d2n0069hmnqmmx\.cloudfront\.net/epgdata/1\.0/newchanlogos/[0-9]+/[0-9]+/skychb([1-9][0-9]{0,9})\.png(?:\?[^#]*)?$~D';

    /**
     * @param  array<int, string>  $map
     * @param  array<int, string>  $icons
     * @return array<int, string> Number to SID, excluding ambiguous services.
     */
    public static function extract(array $map, array $icons): array
    {
        $ids = [];
        foreach ($map as $number => $streamId) {
            if ($streamId === $number.'.uk' && preg_match(self::LOGO, $icons[$number] ?? '', $match)) {
                $ids[$number] = $match[1];
            }
        }

        $counts = array_count_values($ids);

        return array_filter($ids, fn (string $id): bool => $counts[$id] === 1);
    }
}
