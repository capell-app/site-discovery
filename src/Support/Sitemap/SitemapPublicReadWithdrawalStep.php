<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Support\Sitemap;

use Capell\Core\Models\Site;
use Capell\SiteDiscovery\Actions\ForgetSitemapPageListAction;
use Capell\SiteDiscovery\Actions\RequestSiteSitemapRegenerationAction;

/**
 * Published sitemaps stop being served once eligibility changes (their
 * recorded revision no longer matches), so every affected site is regenerated
 * under the new rules. A failure leaves the step owed, and Core retries it.
 */
final class SitemapPublicReadWithdrawalStep
{
    public const string KEY = 'site-discovery.sitemaps';

    public function __invoke(?int $siteId): void
    {
        Site::query()
            ->enabled()
            ->when($siteId !== null, static fn ($query) => $query->whereKey($siteId))
            ->lazyById()
            ->each(static function (Site $site): void {
                // The list goes at once: the files follow later, and a visitor may ask in between.
                ForgetSitemapPageListAction::run($site->id);
                RequestSiteSitemapRegenerationAction::run($site);
            });
    }
}
