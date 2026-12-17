<?php

namespace AppLocalPlugins\GuideLink\Scrapers\Backends;

use AppLocalPlugins\GuideLink\Scrapers\Contracts\MeteredScraper;
use AppLocalPlugins\GuideLink\Scrapers\Contracts\ScraperClient;
use Illuminate\Support\Facades\Http;

class ScrapeDoScraper implements MeteredScraper, ScraperClient
{
    private array $metrics = [];

    public function fetch(string $url, string $format, string $apiKey, int $timeoutSeconds): string
    {
        $this->metrics = [];
        $response = Http::timeout($timeoutSeconds)
            ->get('https://api.scrape.do/', [
                'token' => $apiKey,
                'url' => $url,
                'super' => $format === 'json' ? 'false' : 'true',
                'geoCode' => 'GB',
                'render' => $format === 'json' ? 'false' : 'true',
                'blockResources' => 'false',
            ]);
        $this->metrics = ['http_status' => $response->status()];
        foreach (['credits_used' => 'Scrape.do-Request-Cost', 'credits_remaining' => 'Scrape.do-Remaining-Credits'] as $key => $header) {
            $value = $response->header($header);
            if (is_string($value) && ctype_digit($value)) {
                $this->metrics[$key] = (int) $value;
            }
        }

        return $response->throw()->body();
    }

    public function requestMetrics(): array
    {
        return $this->metrics;
    }
}
