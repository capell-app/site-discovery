<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Listeners\Sitemap;

use Capell\Core\Actions\Extensions\RunUnderPackageAdmissionAction;
use Capell\Core\Events\PageSaved;
use Capell\Core\Facades\CapellCore;
use Capell\SiteDiscovery\Actions\NotifyPageUrlChangesAction;
use Capell\SiteDiscovery\Actions\RequestSiteSitemapRegenerationAction;
use Capell\SiteDiscovery\Providers\SiteDiscoveryServiceProvider;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Every save has its own job, and they may run side by side: asking for the sitemap is one atomic claim per site, so
 * a burst of saves still builds it once. A lock here only made the jobs of a large import wait for each other until
 * they had no tries left.
 */
class RegenerateSitemapsOnPageSaved implements ShouldQueueAfterCommit
{
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function shouldQueue(PageSaved $event): bool
    {
        return CapellCore::isPackageEnabled(SiteDiscoveryServiceProvider::$packageName);
    }

    public function handle(PageSaved $event): void
    {
        RunUnderPackageAdmissionAction::run(SiteDiscoveryServiceProvider::$packageName, function () use ($event): void {
            $site = $event->page->site;

            if ($site === null) {
                return;
            }

            RequestSiteSitemapRegenerationAction::run($site);
            NotifyPageUrlChangesAction::run($event->page);
        });
    }

    public function failed(PageSaved $event, ?Throwable $exception): void
    {
        Log::error('Queued page save sitemap update failed permanently.', [
            'page_id' => $event->page->getKey(),
            'site_id' => $event->page->site_id,
            'exception_class' => $exception instanceof Throwable ? $exception::class : null,
            'exception_code' => $exception?->getCode(),
        ]);
    }
}
