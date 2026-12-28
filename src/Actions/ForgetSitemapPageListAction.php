<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Actions;

use Capell\Core\Enums\CacheEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\SiteDiscovery\Bridges\HtmlCache\ClearStoredSitemapPages;
use Capell\SiteDiscovery\Support\Sitemap\Pages\PagesSitemap;
use Illuminate\Support\Facades\Cache;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Drops the cached page list the Sitemap page and the XML sitemap read, so the next request rebuilds it, and the
 * stored copies of the Sitemap page made from it. Without a language it covers every language the site is served in.
 *
 * @method static void run(int $siteId, ?int $languageId = null)
 */
final class ForgetSitemapPageListAction
{
    use AsFake;
    use AsObject;

    public function handle(int $siteId, ?int $languageId = null): void
    {
        foreach ($this->languageIds($siteId, $languageId) as $id) {
            Cache::forget(CacheEnum::sitemapPages($siteId, $id));

            foreach (PagesSitemap::payloadCacheKeys($siteId, $id) as $key) {
                Cache::forget($key);
            }
        }

        ClearStoredSitemapPages::forSite($siteId);
    }

    /**
     * @return list<int>
     */
    private function languageIds(int $siteId, ?int $languageId): array
    {
        if ($languageId !== null) {
            return [$languageId];
        }

        $site = Site::query()->with(['language', 'siteDomains.language'])->find($siteId);

        if (! $site instanceof Site) {
            return [];
        }

        return array_values($site->getAllLanguages()
            ->map(fn (Language $language): int => $language->id)
            ->all());
    }
}
