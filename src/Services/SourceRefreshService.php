<?php

namespace AppLocalPlugins\GuideLink\Services;

use App\Plugins\Support\PluginExecutionContext;
use AppLocalPlugins\GuideLink\Scrapers\ScraperRegistry;
use AppLocalPlugins\GuideLink\Sources\Contracts\ChannelSource;
use AppLocalPlugins\GuideLink\Sources\Contracts\SourceRequest;
use AppLocalPlugins\GuideLink\Sources\SourceRegistry;
use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;
use AppLocalPlugins\GuideLink\Support\RunCancelled;
use AppLocalPlugins\GuideLink\Support\RunProgress;
use AppLocalPlugins\GuideLink\Support\SourceRefreshFailed;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Fetch and validate registered sources, preserving the last-good parsed cache.
 */
class SourceRefreshService
{
    /** @var array<string, ChannelSource|Throwable>|null Shared only within an explicit profile batch. */
    private ?array $batchSources = null;

    public function __construct(
        private readonly CountryRulesRepository $countryRules,
        private readonly SourceCacheService $cache,
        private readonly ScraperRegistry $scrapers = new ScraperRegistry,
    ) {}

    public function forBatch(): self
    {
        $batch = clone $this;
        $batch->batchSources = [];

        return $batch;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{summary: array<string, mixed>, entries: array<int, array<string, mixed>>}
     */
    public function refresh(array $payload, PluginExecutionContext $context): array
    {
        RunProgress::checkCancellation($context);
        $config = $this->cache->config($payload, []);
        $alerts = new NativeAlertService;
        $sourceValidated = false;
        try {
            $this->countryRules->resolve($payload, []);
            $request = SourceRequest::fromConfig($config);
            $request->assertSupported();
            $sourceValidated = true;

            if (($cached = $this->cache->readFresh($config)) !== null) {
                $context->info('Using fresh parsed source cache.', [
                    'source_cache_path' => $cached['path'],
                    'channel_count' => count($cached['entries']),
                    'fetched_at' => $cached['metadata']['fetched_at'] ?? null,
                ]);

                return $this->cachedResult($cached, staleFallback: false);
            }

            $result = $this->refreshFromSource($config, $request, $context);
            if (! $result['summary']['source']['from_cache']) {
                $alerts->sourceRecovered($config, $context);
            }

            return $result;
        } catch (RunCancelled $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            RunProgress::checkCancellation($context);
            if (! $sourceValidated) {
                $alerts->sourceFailed($config, $exception, false, $context);
                throw new SourceRefreshFailed($exception->getMessage());
            }
            try {
                $cached = $this->cache->readLastGood($config);
            } catch (Throwable) {
                $alerts->sourceFailed($config, $exception, false, $context);
                throw new SourceRefreshFailed($exception->getMessage());
            }

            $alerts->sourceFailed($config, $exception, true, $context);
            $context->warning('Source refresh failed; continuing with the parsed last-good cache.', [
                'source_cache_path' => $cached['path'],
                'channel_count' => count($cached['entries']),
                'error' => $exception->getMessage(),
            ]);

            return $this->cachedResult($cached, staleFallback: true, error: $exception->getMessage());
        }
    }

    /** @param array<string, mixed> $config */
    private function loadSource(array $config, SourceRequest $request, PluginExecutionContext $context): ChannelSource
    {
        // Only the regional selection varies between otherwise identical profiles.
        // A failed fetch also counts as the batch's one attempt.
        $feed = $config;
        unset($feed['region']);
        $key = hash('sha256', json_encode($feed, JSON_THROW_ON_ERROR));
        if (isset($this->batchSources[$key])) {
            $source = $this->batchSources[$key];
            if ($source instanceof Throwable) {
                throw $source;
            }

            return $source;
        }

        try {
            $scraper = $this->scrapers->make($config['scraping_api']);
            if ($this->scrapers->requiresApiKey($config['scraping_api']) && $config['scraping_api_key'] === '') {
                throw new \RuntimeException("Scraper API key is required for [{$config['scraping_api']}].");
            }
            $registry = new SourceRegistry($this->countryRules, fn (string $url, string $format): string => $this->cache->fetchFresh(
                $scraper, $context, [...$config, 'max_retries' => 1], $url, $format,
            ));
            $source = $registry->source($request->provider, $request->source);
        } catch (RunCancelled $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            if ($this->batchSources !== null) {
                $this->batchSources[$key] = $exception;
            }
            throw $exception;
        }
        if ($this->batchSources !== null) {
            $this->batchSources[$key] = $source;
        }

        return $source;
    }

    /** @param array<string, mixed> $config */
    private function refreshFromSource(
        array $config,
        SourceRequest $request,
        PluginExecutionContext $context,
    ): array {
        $revision = $this->cache->revision($config);
        $context->checkpoint(15, 'Loading source lineup and region mapping.', [
            'provider' => $request->provider,
            'provider_source' => $request->source,
            'region' => $request->region,
        ], log: true);

        $source = $this->loadSource($config, $request, $context);
        $region = $source->region($request->region);
        $context->checkpoint(40, 'Parsing channel lineup.', [
            'provider' => $request->provider,
            'provider_source' => $request->source,
            'region_name' => $region['name'] ?? '',
        ], log: true);

        $entries = $source->channelsForRegion($request->region);
        $previousCount = $this->cache->previousCount($config);

        $metadata = [
            'country' => $request->country,
            'provider' => $request->provider,
            'provider_source' => $request->source,
            'region' => $request->region,
            'region_name' => $region['name'] ?? '',
            'region_fields' => $region,
            'scraper' => $config['scraping_api'],
            'fetched_at' => now()->toIso8601String(),
            'validated_at' => now()->toIso8601String(),
            'channel_count' => count($entries),
            'previous_channel_count' => $previousCount,
            'source_checksum' => $source->checksum(),
            'source_version' => 1,
        ];

        // Use the host's shared lock only for publishing, never across network
        // requests. A slow fetch must not replace a snapshot another run published.
        return Cache::lock('guidelink:source-publish:'.hash('sha256', $this->cache->parsedPath($config)), 30)
            ->block(5, function () use ($config, $revision, $entries, $previousCount, $metadata, $context): array {
                RunProgress::checkCancellation($context);
                if ($this->cache->revision($config) !== $revision) {
                    $cached = $this->cache->readLastGood($config);
                    $context->info('Another refresh published this source while it was being fetched; retaining the newer cache.');

                    return $this->cachedResult($cached, staleFallback: false);
                }
                $this->validate($entries, $previousCount, $config);
                $path = $this->cache->writeLastGood($config, $entries, $metadata);

                return [
                    'summary' => [
                        'source' => [
                            ...$metadata,
                            'from_cache' => false,
                            'stale_fallback' => false,
                            'last_good_cache_path' => $path,
                        ],
                    ],
                    'entries' => $entries,
                ];
            });
    }

    /**
     * @param  array{metadata: array<string, mixed>, entries: array<int, array<string, mixed>>, path: string}  $cached
     * @return array{summary: array<string, mixed>, entries: array<int, array<string, mixed>>}
     */
    private function cachedResult(array $cached, bool $staleFallback, ?string $error = null): array
    {
        $source = [
            ...$cached['metadata'],
            'channel_count' => count($cached['entries']),
            'from_cache' => true,
            'stale_fallback' => $staleFallback,
            'last_good_cache_path' => $cached['path'],
        ];

        if ($error !== null) {
            $source['refresh_error'] = $error;
        }

        return [
            'summary' => ['source' => $source],
            'entries' => $cached['entries'],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @param  array<string, mixed>  $config
     */
    private function validate(array $entries, int $previousCount, array $config): void
    {
        $count = count($entries);
        if ($count < (int) $config['min_channels']) {
            throw new \RuntimeException("Source parsed only {$count} channel(s); minimum is {$config['min_channels']}.");
        }

        if ($previousCount > 0 && $count < $previousCount) {
            $drop = (($previousCount - $count) / $previousCount) * 100;
            if ($drop > (int) $config['max_drop_percent']) {
                throw new \RuntimeException('Source channel count dropped '.round($drop)."% ({$previousCount} to {$count}); refusing to replace last-good cache.");
            }
        }
    }
}
