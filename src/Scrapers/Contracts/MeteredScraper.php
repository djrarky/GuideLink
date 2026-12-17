<?php

namespace AppLocalPlugins\GuideLink\Scrapers\Contracts;

interface MeteredScraper
{
    /** Safe numeric billing metadata from the most recent request, including failures. */
    public function requestMetrics(): array;
}
