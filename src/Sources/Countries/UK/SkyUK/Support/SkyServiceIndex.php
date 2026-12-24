<?php

namespace AppLocalPlugins\GuideLink\Sources\Countries\UK\SkyUK\Support;

use App\Models\Epg;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Optional companion to the XMLTV file already imported by M3U Editor. */
final class SkyServiceIndex
{
    private const MAX_BYTES = 262144;

    private ?array $lastRequest = null;

    private ?array $lastIndex = null;

    /** @return array<int, string>|null One complete set of TV identities or none. */
    public function ids(array $guide, string $region): ?array
    {
        $ref = $guide['epg'];
        if (empty($ref['uuid'])) {
            return null;
        }

        // Only use the authorised guide's sibling. Never copy credentials or
        // query parameters, follow redirects, or use a paid scraper.
        $epg = Epg::query()->whereKey($ref['id'])->where('uuid', $ref['uuid'])->first();
        if (! $epg || $epg->processing || ! preg_match('~^https?://[a-zA-Z0-9._-]+(?::[0-9]+)?/(?:[a-zA-Z0-9_-]+/)*sky\.xml$~D', (string) $epg->url)) {
            return null;
        }

        try {
            $path = Storage::disk('local')->path($epg->file_path);
            if (! is_file($path)) {
                return null;
            }
            $header = file_get_contents($path, false, null, 0, 128);
            if (! preg_match('/^<tv date="([0-9]{14} \+0000)">/', (string) $header, $date)) {
                return null;
            }

            $url = substr($epg->url, 0, -4).'.services.json';
            $index = $this->fetch($url, $date[1]);
        } catch (Throwable) {
            // Neither a missing companion nor a network failure should block sync.
            return null;
        }

        if (($index['version'] ?? null) !== 1 || ($index['xmltv_date'] ?? null) !== $date[1]
            || ($index['region'] ?? null) !== (int) $region || ! is_array($index['services'] ?? null)) {
            return null;
        }

        return SkyServiceIds::fromIndex($index['services'], $guide['map'], $guide['labels']);
    }

    /** Reuse even a failed lookup across playlists sharing this import in one action. */
    private function fetch(string $url, string $date): ?array
    {
        if ($this->lastRequest === [$url, $date]) {
            return $this->lastIndex;
        }
        $this->lastRequest = [$url, $date];
        $this->lastIndex = null;
        $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(4)
            ->withOptions(['stream' => true, 'read_timeout' => 4])->get($url);
        $body = $response->toPsrResponse()->getBody();
        try {
            if (! $response->ok()) {
                return null;
            }
            $bytes = Utils::copyToString($body, self::MAX_BYTES + 1);
            if (strlen($bytes) > self::MAX_BYTES) {
                return null;
            }
            $index = json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);

            return $this->lastIndex = is_array($index) ? $index : null;
        } finally {
            $body->close();
        }
    }
}
