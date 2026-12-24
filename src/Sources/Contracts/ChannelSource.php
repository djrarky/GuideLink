<?php

namespace AppLocalPlugins\GuideLink\Sources\Contracts;

use AppLocalPlugins\GuideLink\Support\CountryRulesRepository;

interface ChannelSource
{
    public function __construct(CountryRulesRepository $countryRules, string $body);

    /** @return array{url: string, format: string} */
    public static function definition(): array;

    public function checksum(): string;

    /** @return array<string, mixed> */
    public function region(int|string $selection): array;

    /** @return array<int, array{number: int, name: string, category: string, aliases: array<int, string>, stream_id: string, guide_valid: bool, uhd?: bool}> */
    public function channelsForRegion(int|string $selection): array;
}
