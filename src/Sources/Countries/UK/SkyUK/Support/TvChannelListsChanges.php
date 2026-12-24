<?php

namespace AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support;

use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;
use AppLocalPlugins\GuideLink\Support\UhdVariants;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Read Sky Q name changes once, then filter by the selected market and slot. */
final class TvChannelListsChanges
{
    private const COLUMNS = [
        'date', 'region', 'devices', 'current epg number', 'current channel name',
        'type of change', 'new epg number', 'new channel name',
    ];

    private array $rows = [];

    public function __construct(string $content, HtmlTable $html, private readonly CountryRulesRepository $countries)
    {
        $found = false;
        foreach ($html->document($content)->getElementsByTagName('table') as $table) {
            $grid = $html->grid($table);
            // The second header row splits "Affects" into Region and Devices.
            $header = array_map('strtolower', array_slice($grid[1] ?? [], 0, 8));
            if ($header !== self::COLUMNS) {
                continue;
            }
            $found = true;
            foreach (array_slice($grid, 2) as $row) {
                if (count($row) < 8) {
                    continue;
                }
                [$date, $market, $device, $number, $current, $type, $destination, $new] = $row;
                if (! in_array($device, ['', 'SkyQ'], true) || ! preg_match('/^[1-9]\d{2}$/D', $number)) {
                    continue;
                }
                $this->rows[$number][] = compact('date', 'market', 'current', 'type', 'destination', 'new');
            }
        }
        if (! $found) {
            throw new RuntimeException('TV Channel Lists is missing the Sky Q change table headers.');
        }
    }

    public function apply(array $entries, RegionRules $regions, array $tokens, array $rules): array
    {
        $today = new DateTimeImmutable('today', new DateTimeZone('Europe/London'));
        $key = fn (array $entry, string $name): string => UhdVariants::ownerKey($entry, $this->countries->lookupKey($name, $rules));
        $owners = [];
        $pending = [];
        foreach ($entries as $i => $entry) {
            foreach ([$entry['name'], ...$entry['aliases']] as $name) {
                $owners[$key($entry, $name)] = true;
            }

            $old = $entry['_sort_alias'] ?? '';
            unset($entries[$i]['_sort_alias']);
            if ($old !== '' && strlen($old) <= 80) {
                $pending[$key($entry, $old)][$i] = ['alias' => $old];
            }
            foreach ($this->rows[$entry['number']] ?? [] as $row) {
                if (! $regions->applies($row['market'], $tokens, $rules)) {
                    continue;
                }

                // Only the first applicable transition describes today's service.
                // A later reversion may refer to a brand that has yet to launch.
                $change = $this->change($entry, $row, $today);
                if ($change !== null) {
                    $candidate = $change['display'] ?? $change['alias'];
                    $pending[$key($entry, $candidate)][$i] = $change;
                }
                break;
            }
        }

        // An earlier row must never win a disputed name by table order.
        foreach ($pending as $label => $claims) {
            if (isset($owners[$label]) || count($claims) !== 1) {
                continue;
            }
            $i = array_key_first($claims);
            $change = $claims[$i];
            $entries[$i]['aliases'][] = $change['alias'];
            if (isset($change['display'])) {
                $entries[$i]['name'] = $change['display'];
            }
        }

        return $entries;
    }

    /** @return array{alias: string, display?: string}|null */
    private function change(array $entry, array $row, DateTimeImmutable $today): ?array
    {
        $type = strtolower($row['type']);
        if (! in_array($type, ['rename', 'temporary rename', 'reversion'], true)
            || ! in_array($row['destination'], ['', (string) $entry['number']], true)) {
            return null;
        }
        $listed = UhdVariants::withoutBadge($entry['name']);
        $timeshift = fn (string $name): bool => preg_match('/\+\s*1$/', $name) === 1;
        foreach ([$row['current'], $row['new']] as $name) {
            if ($name === '' || strlen($name) > 80 || str_contains($name, '??') || $timeshift($name) !== $timeshift($listed)) {
                return null;
            }
        }
        if (strcasecmp($listed, $row['current']) === 0) {
            return ['alias' => $row['new']];
        }

        // TVCL sometimes updates "Current channel name" before the individual
        // template. Only trust a dated return to this exact unbranded listing.
        $date = DateTimeImmutable::createFromFormat('!d/m/y', $row['date'], $today->getTimezone());
        if ($type !== 'reversion' || ! $date || $date->format('d/m/y') !== $row['date'] || $date <= $today
            || empty($entry['_sort_alias']) || $entry['aliases'] || strcasecmp($listed, $row['new']) !== 0) {
            return null;
        }

        return ['alias' => $listed, 'display' => $row['current'].(! empty($entry['uhd']) ? ' UHD' : '')];
    }
}
