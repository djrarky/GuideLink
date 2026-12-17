<?php

namespace AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Sources;

use AppLocalPlugins\GuideLink\Sources\Contracts\ChannelSource;
use AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support\ChannelPostProcessor;
use AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support\HtmlTable;
use AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support\RegionCatalogue;
use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;
use AppLocalPlugins\GuideLink\Support\JsonFile;

/** ViewersVault's own Sky Q lists, with primary regional feeds selected by SID. */
class ViewersVaultSource implements ChannelSource
{
    public const UK_URL = 'https://tvguide.viewersvault.com/json/channels-skyq-uk.json';

    public const IRELAND_URL = 'https://tvguide.viewersvault.com/json/channels-skyq-ireland.json';

    public function __construct(private readonly CountryRulesRepository $countries) {}

    public function definition(): array
    {
        return ['url' => self::UK_URL, 'format' => 'json'];
    }

    public function parseChannels(string $content, array $region, array $rules): array
    {
        try {
            $channels = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('ViewersVault did not return valid channel JSON.');
        }
        if (! is_array($channels) || ! array_is_list($channels) || $channels === []) {
            throw new \RuntimeException('ViewersVault channel JSON must be a non-empty list.');
        }
        $region = (new RegionCatalogue)->resolve($region['num'] ?? null);
        $services = $region['services'];
        if ($region['country'] !== 'Ireland') {
            $channels = $this->correctKnownPositions($channels);
        }
        $bySid = [];
        $parsed = [];
        foreach ($channels as $channel) {
            if (! is_array($channel) || ! is_int($channel['sid'] ?? null) || $channel['sid'] <= 0
                || ! is_string($channel['name'] ?? null) || trim($channel['name']) === ''
                || (! is_int($channel['number'] ?? null) && ! is_string($channel['number'] ?? null))) {
                throw new \RuntimeException('ViewersVault channel JSON contains a malformed service.');
            }
            $bySid[$channel['sid']] ??= $channel;
            if (in_array($channel['sid'], $services, true)) {
                continue; // Promote this service to its regional slot, once, below.
            }
            $number = $this->number($channel['number'], $region);
            if ($number === null || isset($services[$number])) {
                continue;
            }
            $category = $this->category($number);
            if ($category !== null) {
                $parsed[] = $this->entry($number, $channel, $category);
            }
        }
        foreach ($services as $number => $sid) {
            if (! isset($bySid[$sid])) {
                throw new \RuntimeException("ViewersVault is missing required regional service [{$sid}] for region [{$region['num']}] channel [{$number}].");
            }
            $entry = $this->entry((int) $number, $bySid[$sid], 'Entertainment');
            // Keep the generic main-channel identity without assigning it to the
            // alternative regional services elsewhere in the guide.
            if ((int) $number < 300 && preg_match('/^(BBC One|BBC Two|ITV1|STV|UTV)\b/', $entry['name'], $match) === 1) {
                $entry['aliases'][] = $match[1].((int) $number === 203 ? ' +1' : '');
            }
            $parsed[] = $entry;
        }

        return (new ChannelPostProcessor(new HtmlTable, $this->countries))->finish($this->unambiguousAliases($parsed));
    }

    /** Short broadcast labels must not borrow another service's current identity. */
    private function unambiguousAliases(array $entries): array
    {
        $rules = $this->countries->resolve(['country' => 'uk'], []);
        $names = [];
        $owners = [];
        foreach ($entries as $entry) {
            $key = $this->countries->lookupKey($entry['name'], $rules);
            $names[$key] = true;
            foreach ($entry['aliases'] as $alias) {
                $owners[$this->countries->lookupKey($alias, $rules)][$key] = true;
            }
        }
        foreach ($entries as &$entry) {
            $key = $this->countries->lookupKey($entry['name'], $rules);
            $entry['aliases'] = array_values(array_filter($entry['aliases'], function (string $alias) use ($rules, $names, $owners, $key): bool {
                $aliasKey = $this->countries->lookupKey($alias, $rules);

                return $aliasKey !== $key && ! isset($names[$aliasKey]) && count($owners[$aliasKey]) === 1;
            }));
        }

        return $entries;
    }

    /** Only correct a verified obsolete pair; later upstream changes take precedence. */
    private function correctKnownPositions(array $channels): array
    {
        $corrections = JsonFile::read(dirname(__DIR__).'/viewersvault-corrections.json', 'ViewersVault corrections')['numbers'];
        $indices = [];
        foreach ($corrections as $correction) {
            $matches = array_keys(array_filter($channels, fn (mixed $channel): bool => is_array($channel)
                && ($channel['sid'] ?? null) === $correction['sid']
                && ($channel['number'] ?? null) === $correction['from']
                && ($channel['name'] ?? null) === $correction['name']));
            if (count($matches) !== 1) {
                return $channels;
            }
            $indices[] = [$matches[0], $correction['to']];
        }
        foreach ($indices as [$index, $number]) {
            $channels[$index]['number'] = $number;
        }

        return $channels;
    }

    /** The feed's number field contains display HTML, sometimes several regional slots. */
    private function number(int|string $value, array $region): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        $text = html_entity_decode(strip_tags(preg_replace('/<br\s*\/?\s*>/i', ' ', $value)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('~\(Closing\s+\d{1,2}/\d{1,2}/\d{2,4}\)~i', '', $text);
        preg_match_all('/(?<!\d)([1-9]\d{2,3})(?!\d)/', $text, $matches, PREG_OFFSET_CAPTURE);
        $numbers = [];
        foreach ($matches[1] as $i => [$number, $offset]) {
            $start = $offset + strlen($number);
            $end = $matches[1][$i + 1][1] ?? strlen($text);
            $label = trim(substr($text, $start, $end - $start), " \t\r\n()");
            if ($label === '' || $this->applies($label, $region)) {
                $numbers[] = (int) $number;
            }
        }
        $numbers = array_values(array_unique($numbers));
        if (count($numbers) > 1) {
            throw new \RuntimeException('ViewersVault has ambiguous regional channel numbers.');
        }

        return $numbers[0] ?? null;
    }

    private function applies(string $label, array $region): bool
    {
        $tokens = match ($region['country']) {
            'England' => $region['num'] === 34 ? ['uk', 'eng', 'ci'] : ['uk', 'eng'],
            'Wales' => ['uk', 'wales'],
            'Northern Ireland' => ['uk', 'ni'],
            'Scotland' => $region['num'] === 36 ? ['uk', 'scot', 'scotitvb'] : ['uk', 'scot', 'scotstv'],
            'Ireland' => ['ireland'],
        };
        $label = strtolower($label);
        $label = str_replace(['scot itv border', 'scot border', 'scot stv regions'], ['scotitvb', 'scotitvb', 'scotstv'], $label);
        foreach (explode(',', $label) as $part) {
            $part = trim($part, ' ()');
            if ($part === 'london itv regions only') {
                // The preceding Eng qualifier must not include all England.
                return $region['itv'] === 'London';
            }
        }
        foreach (explode(',', $label) as $part) {
            $part = trim($part, ' ()');
            if ($part === 'eng outside london itv regions') {
                if (in_array('eng', $tokens, true) && $region['itv'] !== 'London') {
                    return true;
                }

                continue;
            }
            [$included, $excluded] = array_pad(preg_split('/\s*\(?\b(?:except|not)\s+/', $part, 2), 2, '');
            $included = trim($included, ' ()');
            $excluded = trim($excluded, ' ()');
            if (! in_array($included, ['uk', 'eng', 'ci', 'wales', 'ni', 'scot', 'scotitvb', 'scotstv', 'ireland'], true)
                || ($excluded !== '' && $excluded !== 'ci')) {
                throw new \RuntimeException("Unrecognized ViewersVault region restriction [{$part}].");
            }
            if (in_array($included, $tokens, true) && ! in_array($excluded, $tokens, true)) {
                return true;
            }
        }

        return false;
    }

    private function category(int $number): ?string
    {
        return match (true) {
            $number >= 101 && $number <= 299 => 'Entertainment',
            $number >= 300 && $number <= 339 => 'Movies',
            $number >= 340 && $number <= 349 => 'Entertainment',
            $number >= 350 && $number <= 399 => 'Music',
            $number >= 401 && $number <= 499 => 'Sports',
            $number >= 501 && $number <= 579 => 'News',
            $number >= 580 && $number <= 599 => 'Religion',
            $number >= 601 && $number <= 639 => 'Children',
            $number >= 640 && $number <= 659 => 'Entertainment',
            $number >= 660 && $number <= 699 => 'Shopping',
            $number >= 701 && $number <= 799 => 'International',
            $number >= 801 && $number <= 899 => 'Entertainment',
            $number >= 900 && $number <= 909 => 'Adult',
            $number >= 951 && $number <= 979 => 'Regional',
            default => null, // Radio, interactive/internal IDs and unnumbered services.
        };
    }

    private function entry(int $number, array $channel, string $category): array
    {
        $name = preg_replace('/(?:\b(?:UHD|HD|SD|4K)\b|(?:UHD|HD|SD|4K)$)/', '', $channel['name']);
        $name = trim(preg_replace('/\s+/u', ' ', $name));

        $aliases = isset($channel['retroName']) && is_string($channel['retroName']) && $number < 800
            && ! preg_match('/^(BBC One|BBC Two|ITV1|STV|UTV)\b/', $name)
            ? [trim(preg_replace('/(?:UHD|HD|SD|4K)$/', '', $channel['retroName']))] : [];
        // ViewersVault's wiki and JSON use these two names for the same SID.
        if ($channel['sid'] === 4461 && $name === 'iON TV') {
            $aliases[] = 'iON Television';
        }

        return ['number' => $number, 'name' => $name, 'category' => $category,
            'aliases' => array_values(array_filter($aliases, fn (string $alias): bool => $alias !== '' && $alias !== $name)), 'stream_id' => '', 'guide_valid' => true];
    }
}
