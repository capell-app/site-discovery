<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Bridges\HtmlCache;

use Capell\Core\Facades\CapellCore;
use Capell\HtmlCache\Support\Cache\AnonymousSessionPages;
use Capell\SiteDiscovery\Support\Sitemap\SitemapPageType;
use Illuminate\Contracts\Foundation\Application;

/**
 * The visitor Sitemap page lists the same public pages for everyone, so a visitor's session
 * never changes it. This tells the HTML cache so, when that package is present.
 */
final class ShareSitemapWithAnonymousSessions
{
    public static function register(Application $app): void
    {
        if (! CapellCore::isPackageAvailable('capell-app/html-cache')) {
            return;
        }

        // An HTML Cache release from before this registry does not bind it.
        if (! $app->bound(AnonymousSessionPages::class)) {
            return;
        }

        $app->make(AnonymousSessionPages::class)->declarePageType(SitemapPageType::Key);
    }
}
