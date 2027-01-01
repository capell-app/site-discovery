<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Listeners\Sitemap;

use Capell\Core\Actions\Extensions\RunUnderPackageAdmissionAction;
use Capell\Core\Events\SiteCreated;
use Capell\Core\Facades\CapellCore;
use Capell\SiteDiscovery\Actions\RequestSiteSitemapRegenerationAction;
use Capell\SiteDiscovery\Providers\SiteDiscoveryServiceProvider;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Facades\Log;
use Throwable;

class RegenerateSitemapsOnSiteCreated implements ShouldQueueAfterCommit
{
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function shouldQueue(SiteCreated $event): bool
    {
        return CapellCore::isPackageEnabled(SiteDiscoveryServiceProvider::$packageName);
    }

    public function handle(SiteCreated $event): void
    {
        RunUnderPackageAdmissionAction::run(SiteDiscoveryServiceProvider::$packageName, function () use ($event): void {
            // A site can be created before any domain is attached. The request then does nothing,
            // and the first domain asks for the sitemap.
            RequestSiteSitemapRegenerationAction::run($event->site);
        });
    }

    public function failed(SiteCreated $event, ?Throwable $exception): void
    {
        Log::error('Queued site creation sitemap update failed permanently.', [
            'site_id' => $event->site->getKey(),
            'exception_class' => $exception instanceof Throwable ? $exception::class : null,
            'exception_code' => $exception?->getCode(),
        ]);
    }
}
