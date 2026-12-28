<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Support\Sitemap;

use Capell\Core\Contracts\Pageable;

/**
 * Reads the sitemap settings an editor saved with a page. The form stores its choices as text and an import can store
 * anything, so an odd or blank value counts as not set: one page must never stop the whole site's sitemap.
 */
final class SitemapPageSettings
{
    private const string DEFAULT_CHANGE_FREQUENCY = 'always';

    private const float DEFAULT_PRIORITY = 0.5;

    public static function changeFrequency(Pageable $page): string
    {
        $cacheTime = $page->meta['cache_time'] ?? null;

        return is_string($cacheTime) && trim($cacheTime) !== '' ? trim($cacheTime) : self::DEFAULT_CHANGE_FREQUENCY;
    }

    public static function priority(Pageable $page): float
    {
        $priority = $page->meta['priority'] ?? null;

        return is_numeric($priority) ? (float) $priority : self::DEFAULT_PRIORITY;
    }
}
