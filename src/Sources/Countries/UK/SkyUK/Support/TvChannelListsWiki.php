<?php

namespace AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support;

use JsonException;
use RuntimeException;

/** Read TVCL's two Sky Q revisions. No remote template expansion or HTML fallback. */
final class TvChannelListsWiki
{
    private const CHANNELS = 'List of channels on Sky Q (United Kingdom & Ireland)';

    private const REGIONS = 'Additional information for List of channels on Sky (UK and Ireland)';

    public static function url(): string
    {
        return 'https://www.tvchannellists.com/wiki/api.php?'.http_build_query([
            'action' => 'query',
            'prop' => 'revisions',
            'titles' => self::CHANNELS.'|'.self::REGIONS,
            'rvslots' => 'main',
            'rvprop' => 'ids|timestamp|content|contentmodel',
            'redirects' => 1,
            'format' => 'json',
            'formatversion' => 2,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{regions: string, channels: string} */
    public static function read(string $body): array
    {
        try {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('TV Channel Lists did not return valid MediaWiki JSON.');
        }

        $pages = $data['query']['pages'] ?? null;
        if (isset($data['error']) || ! is_array($pages) || ! array_is_list($pages) || count($pages) !== 2) {
            throw new RuntimeException('TV Channel Lists must return both Sky Q articles.');
        }

        // MediaWiki returns pages in its own order, regardless of the titles parameter.
        $articles = [];
        foreach ($pages as $page) {
            $name = $page['title'] ?? null;
            $slot = $page['revisions'][0]['slots']['main'] ?? null;
            $text = $slot['content'] ?? null;
            if (! in_array($name, [self::CHANNELS, self::REGIONS], true) || isset($articles[$name])
                || isset($page['missing']) || isset($page['invalid']) || ($slot['contentmodel'] ?? '') !== 'wikitext'
                || ! is_string($text) || trim($text) === '') {
                throw new RuntimeException('TV Channel Lists returned a missing, duplicate or invalid Sky Q revision.');
            }
            $articles[$name] = $text;
        }

        return [
            'regions' => self::tables($articles[self::REGIONS], 'region mapping'),
            'channels' => self::tables($articles[self::CHANNELS], 'channels on electronic programme guide'),
        ];
    }

    /**
     * Narrow adapter for TVCL's line-oriented tables. Keep only headings, cells
     * and numeric spans so the existing Sky region and channel readers can be reused.
     */
    private static function tables(string $text, string $section): string
    {
        $text = preg_replace('/<!--.*?-->/s', '', $text) ?? '';
        $active = false;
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
                $html .= self::cell($tag, $cell[2], $sortName);
            }
        }
        if ($inTable || ! str_contains($html, '</table>')) {
            throw new RuntimeException("TV Channel Lists has missing or incomplete tables in [{$section}].");
        }

        return $html;
    }

    private static function cell(string $tag, string $value, string &$sortName): string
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

        // A logo's sort key gives the canonical channel name when the next
        // cell is a changing brand template such as {{SpMainEv}}.
        if (preg_match('/\{\{sort\|([^|]*)\|/i', $value, $sort)) {
            $sortName = trim($sort[1]);
            $value = '';
        } elseif (preg_match('/^\{\{(?!Res\b|Play\b|font color\b)[^|{}]+\}\}/i', $value, $template)) {
            if ($sortName === '') {
                throw new RuntimeException('TV Channel Lists has a channel template without a sort label.');
            }
            $value = $sortName.substr($value, strlen($template[0]));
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
