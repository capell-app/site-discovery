<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Bridges\HtmlCache;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\HtmlCache\Actions\ClearCachedUrlsForModelAction;
use Capell\HtmlCache\Support\Cache\OutdatedStoredPages;
use Capell\SiteDiscovery\Support\Sitemap\SitemapPageType;
use Illuminate\Contracts\Database\Eloquent\Builder;

use function Illuminate\Support\defer;

use Illuminate\Support\Facades\DB;

/**
 * Clears the stored copies of a site's Sitemap page, in every language. The page names the site's other pages from a
 * list, not as records, so nothing ties its stored copy to a page that leaves the site. No other stored page goes.
 */
final class ClearStoredSitemapPages
{
    public static function forSite(int $siteId): void
    {
        if (! CapellCore::isPackageAvailable('capell-app/html-cache')) {
            return;
        }

        // Its files alone are not enough: before HTML Cache is installed its table is absent, and clearing fails.
        if (! CapellCore::isPackageInstalled('capell-app/html-cache')) {
            return;
        }

        // The name makes one clear of many: one save changes a page, its words and its addresses.
        DB::afterCommit(static function () use ($siteId): void {
            defer(static function () use ($siteId): void {
                $app = app();

                Page::query()
                    ->where('site_id', $siteId)
                    ->whereHas('blueprint', static fn (Builder $blueprint): Builder => $blueprint->where('key', SitemapPageType::Key))
                    ->get(['id'])
                    ->each(static function (Page $page) use ($app): void {
                        // Not left to a queue worker, so a page that is gone leaves the list too. An older HTML Cache does not bind it.
                        $app->bound(OutdatedStoredPages::class)
                            ? $app->make(OutdatedStoredPages::class)->clearModel($page->getMorphClass(), $page->id)
                            : ClearCachedUrlsForModelAction::dispatch($page->getMorphClass(), $page->id);
                    });
            }, 'capell-site-discovery:sitemap-page-of-site-' . $siteId, always: true);
        });
    }
}
