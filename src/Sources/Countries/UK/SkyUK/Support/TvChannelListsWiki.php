<?php

namespace AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support;

use JsonException;
use RuntimeException;

/** Fetch all Sky Q inputs in one revisions query. Never follow a template over HTTP. */
final class TvChannelListsWiki
{
    private const CHANNELS = 'List of channels on Sky Q (United Kingdom & Ireland)';

    private const REGIONS = 'Additional information for List of channels on Sky (UK and Ireland)';

    private const CHANGES = 'Template:SkyEPGChanges';

    // TVCL's name transclusions. The EPG table owns the slot assignments and
    // the template bodies own the names. No logo or formatting templates.
    private const NAME_TEMPLATES = [
        'CinPrem', 'CinSelect', 'CinHits', 'CinFamily', 'CinAction', 'CinGreats',
        'CinComedy', 'CinThriller', 'CinDrama', 'CinSci',
        'Movies24', 'Movies24+', 'GreatRomance', 'Clubland', 'NOW70s', 'NOW80s',
        'NOW90s00s', 'NOWRock', 'SpMainEv', 'SpPremL', 'SpFootball', 'SpPlus',
        'SpCricket', 'SpGolf', 'SpF1', 'SpTennis', 'SpNews', 'SpAction',
        'SpRacing', 'SpMix', 'NickToons', 'NickJrToo', 'QVCExtra',
    ];

    public static function url(): string
    {
        $titles = [self::CHANNELS, self::REGIONS];
        foreach (self::NAME_TEMPLATES as $name) {
            $titles[] = 'Template:'.$name;
        }
        $titles[] = self::CHANGES;

        return 'https://www.tvchannellists.com/wiki/api.php?'.http_build_query([
            'action' => 'query',
            'prop' => 'revisions',
            'titles' => implode('|', $titles),
            'rvslots' => 'main',
            'rvprop' => 'ids|timestamp|content|contentmodel',
            'redirects' => 1,
            'format' => 'json',
            'formatversion' => 2,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{regions: string, channels: string, changes: string} */
    public static function read(string $body): array
    {
        try {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('TV Channel Lists did not return valid MediaWiki JSON.');
        }

        $pages = $data['query']['pages'] ?? null;
        if (isset($data['error']) || ! is_array($pages) || ! array_is_list($pages)) {
            throw new RuntimeException('TV Channel Lists returned an invalid Sky Q response.');
        }

        // MediaWiki returns pages in its own order, regardless of the titles parameter.
        $articles = [];
        foreach ($pages as $page) {
            $name = $page['title'] ?? null;
            $slot = $page['revisions'][0]['slots']['main'] ?? null;
            $text = $slot['content'] ?? null;
            if (! is_string($name) || isset($articles[$name]) || isset($page['invalid']) || isset($page['missing'])
                || (! in_array($name, [self::CHANNELS, self::REGIONS], true) && ! str_starts_with($name, 'Template:'))
                || ($slot['contentmodel'] ?? '') !== 'wikitext'
                || ! is_string($text) || trim($text) === '') {
                throw new RuntimeException('TV Channel Lists returned a missing, duplicate or invalid Sky Q revision.');
            }
            $articles[$name] = $text;
        }

        foreach ([self::CHANNELS, self::REGIONS, self::CHANGES] as $required) {
            if (! isset($articles[$required])) {
                throw new RuntimeException("TV Channel Lists omitted [{$required}].");
            }
        }

        // With redirects=1 the page is keyed by its destination (e.g. Movies24Plus).
        $redirects = array_column($data['query']['redirects'] ?? [], 'to', 'from');
        $names = [];
        foreach (self::NAME_TEMPLATES as $name) {
            $title = 'Template:'.$name;
            $target = $redirects[$title] ?? $title;
            if (str_starts_with($target, 'Template:') && isset($articles[$target])) {
                $names[$name] = $articles[$target];
            }
        }

        return [
            'regions' => self::tables($articles[self::REGIONS], 'region mapping'),
            'channels' => self::tables($articles[self::CHANNELS], 'channels on electronic programme guide', $names),
            'changes' => self::tables(self::included($articles[self::CHANGES]), null),
        ];
    }

    private static function included(string $text): string
    {
        $text = preg_replace('/<!--.*?-->/s', '', $text);
        if (preg_match_all('~<onlyinclude>(.*?)</onlyinclude>~is', $text, $parts) !== 1 || trim($parts[1][0]) === '') {
            throw new RuntimeException('TV Channel Lists returned an invalid template body.');
        }

        return trim($parts[1][0]);
    }

    private static function channelName(string $template): string
    {
        $text = self::included($template);
        $text = trim(preg_replace('~<sup>.*?</sup>~is', '', $text));
        $label = trim(strip_tags(preg_replace('~<small>.*?</small>~is', '', $text)));
        if (str_contains($text, '{{') || $label === '' || str_contains($label, '??')) {
            throw new RuntimeException('Unsupported TV Channel Lists name template.');
        }

        return $text;
    }

    /**
     * Narrow adapter for TVCL's line-oriented tables. Keep only headings, cells
     * and numeric spans so the existing Sky region and channel readers can be reused.
     */
    private static function tables(string $text, ?string $section, array $names = []): string
    {
        $text = preg_replace('/<!--.*?-->/s', '', $text) ?? '';
        $active = $section === null;
        $inTable = false;
        $html = '';
        $sortName = '';
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if (preg_match('/^(={2,4})(?![=])\s*(.*?)\s*\1$/', $line, $heading)) {
                $level = strlen($heading[1]);
                if ($level === 2) {
                    if ($active) {
                        break;
                    }
                    $active = strtolower($heading[2]) === $section;
                } elseif ($active) {
                    $html .= "<h{$level}>".htmlspecialchars(strip_tags($heading[2]))."</h{$level}>\n";
                }

                continue;
            }
            if (! $active || $line === '') {
                continue;
            }

            if (str_starts_with($line, '{|')) {
                if ($inTable) {
                    throw new RuntimeException('Unexpected nested TV Channel Lists table.');
                }
                $inTable = true;
                $sortName = '';
                $html .= "<table class=\"wikitable sortable\">\n<tr>";
            } elseif ($inTable && str_starts_with($line, '|}')) {
                $html .= "</tr></table>\n";
                $inTable = false;
            } elseif ($inTable && str_starts_with($line, '|-')) {
                $sortName = '';
                $html .= "</tr>\n<tr>";
            } elseif ($inTable && preg_match('/^(!+|\|)\s*(.*)$/', $line, $cell)) {
                $tag = $cell[1] === '|' ? 'td' : 'th';
                // The changes template puts several cells on a single line.
                $cells = $section === null ? explode($tag === 'td' ? '||' : '!!', $cell[2]) : [$cell[2]];
                foreach ($cells as $value) {
                    $html .= self::cell($tag, trim($value), $sortName, $names, $section === null);
                }
            }
        }
        if ($inTable || ! str_contains($html, '</table>')) {
            throw new RuntimeException("TV Channel Lists has missing or incomplete tables in [{$section}].");
        }

        return $html;
    }

    private static function cell(string $tag, string $value, string &$sortName, array $names, bool $changes): string
    {
        $attributes = '';
        if (preg_match('/^([a-z]+\s*=[^|]*)\|(.*)$/i', $value, $parts)) {
            $value = trim($parts[2]);
            preg_match_all('/\b(rowspan|colspan)\s*=\s*["\']?(\d+)/i', $parts[1], $spans, PREG_SET_ORDER);
            foreach ($spans as [, $name, $size]) {
                if ((int) $size < 1 || (int) $size > 100) {
                    throw new RuntimeException('TV Channel Lists returned an invalid table span.');
                }
                $attributes .= ' '.$name.'="'.$size.'"';
            }
        }

        if ($changes) {
            // Keep the device column explicit. An empty cell means all platforms.
            $value = str_ireplace(['{{SkyQ}}', '{{SkyGlass}}'], ['SkyQ', 'SkyGlass'], $value);
            if (preg_match('/^\{\{(?!Res\|)/i', $value)) {
                $value = '??';
            }
        } elseif (preg_match('/\{\{sort\|([^|]*)\|/i', $value, $sort)) {
            $sortName = trim($sort[1]);
            $value = '';
        } elseif (preg_match('/^\{\{(?!Res\b|Play\b|font color\b)([^|{}]+)\}\}/i', $value, $template)) {
            $name = trim($template[1]);
            if (! isset($names[$name])) {
                throw new RuntimeException("TV Channel Lists is missing the channel name template [{$name}].");
            }
            // Older caches used this spelling for display. Preserve it only as
            // a matching hint, subject to the same ownership checks as renames.
            $attributes .= ' data-sort-alias="'.htmlspecialchars($sortName).'"';
            $value = self::channelName($names[$name]).substr($value, strlen($template[0]));
        }

        $value = preg_replace('/\[\[File:[^\]]*\]\]/i', '', $value);
        $value = preg_replace('/\[\[(?:[^\]|]+\|)?([^\]]+)\]\]/', '$1', $value);
        $value = preg_replace('/\{\{font color\|[^|]+\|([^}]+)\}\}/i', '$1', $value);
        $value = str_replace(["'''", "''"], '', $value);
        if (preg_match('/\{\{Res\|(?:UHD|UHDR|4K)\}\}/i', $value)) {
            $attributes .= ' data-uhd="1"';
        }
        // A delayed feed can have a distinct brand (e.g. High Street TV 3).
        // When available the sort label tells us whether +1 is part of the name.
        if (str_contains($value, '{{Res|+1}}') && ! preg_match('/\+1\s*\{\{/', $value)
            && ($sortName === '' || preg_match('/\+\s*1$/', $sortName))) {
            $value = str_replace('{{Res|+1}}', ' +1', $value);
        }
        $value = preg_replace('/\{\{[^{}]+\}\}/', '', $value);
        $safe = htmlspecialchars(html_entity_decode(strip_tags($value, ['small', 'br'])));
        $safe = str_replace(['&lt;small&gt;', '&lt;/small&gt;', '&lt;br&gt;'], ['<small>', '</small>', '<br>'], $safe);

        return "<{$tag}{$attributes}>{$safe}</{$tag}>";
    }
}
