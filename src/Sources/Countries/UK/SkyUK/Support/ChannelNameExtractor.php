<?php

namespace AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support;

use DOMElement;

class ChannelNameExtractor
{
    public function __construct(private readonly HtmlTable $html) {}

    /**
     * @return array{0: string, 1: string}
     */
    public function channel(DOMElement $cell): array
    {
        $name = $this->visibleChannelName($cell);
        $name = preg_replace('/\b(HD|SD|UHD|4K)\s*$/i', '', $name) ?? $name;
        $name = str_replace("\xc2\xa0", ' ', $name);
        $name = preg_replace('/[\p{So}\x{FE0F}]/u', '', $name) ?? $name;
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
        $name = trim($name, " \t\n\r\0\x0B.,:;");

        $alias = $this->parentheticalName($cell);
        if ($alias !== '' && preg_match('/\+\s*1$/', $name) && ! preg_match('/\+\s*1$/', $alias)) {
            $alias .= ' +1';
        }

        return [$name, $alias];
    }

    private function parentheticalName(DOMElement $cell): string
    {
        foreach ($cell->getElementsByTagName('small') as $small) {
            if (preg_match('/^\((.+)\)$/', trim($this->html->text($small)), $matches) === 1) {
                return trim($matches[1]);
            }
        }

        return '';
    }

    private function visibleChannelName(DOMElement $cell): string
    {
        $parts = [];
        // The wiki reader keeps the visible text and marks aliases with <small>.
        foreach ($cell->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                $parts[] = trim((string) $child->textContent);
            }
        }

        return implode(' ', $parts);
    }
}
