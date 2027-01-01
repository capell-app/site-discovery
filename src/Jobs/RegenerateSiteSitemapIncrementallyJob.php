<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Jobs;

use Capell\Core\Models\Site;
use Capell\SiteDiscovery\Actions\GenerateSitemapIncrementallyAction;
use Capell\SiteDiscovery\Actions\RequestSiteSitemapRegenerationAction;
use Capell\SiteDiscovery\Exceptions\SitemapGenerationRunningException;
use Capell\SiteDiscovery\Exceptions\SitemapPublicReadRevisionChangedException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class RegenerateSiteSitemapIncrementallyJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** Waits in a row before the job reports the build: at one a minute, twice as long as the lock of a dead build lives. */
    private const int MAX_WAITS = 30;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    /** A stopped worker leaves the build's lock behind, so a retry would only find it and ask again without end. */
    public bool $failOnTimeout = true;

    public int $uniqueFor;

    public function __construct(
        public readonly int $siteId,
    ) {
        $this->uniqueFor = $this->uniqueSeconds();
    }

    public function handle(): void
    {
        // The debounce claim ends as the run starts: a page saved while it runs, or in the grace window after
        // it, must queue another run rather than be swallowed by a claim that has already done its job.
        Cache::forget(RequestSiteSitemapRegenerationAction::pendingKey($this->siteId));

        $site = Site::query()->find($this->siteId);

        // The site may have lost its last domain since the request: there is nothing to
        // publish, and a new domain requests a fresh regeneration.
        if (! $site instanceof Site || ! $site->siteDomains()->exists()) {
            return;
        }

        $waitsKey = 'capell-site-discovery:sitemap-regeneration:waits:' . $this->siteId;

        try {
            GenerateSitemapIncrementallyAction::run($site);
            Cache::forget($waitsKey);
        } catch (SitemapGenerationRunningException|SitemapPublicReadRevisionChangedException $exception) {
            // Another build is still running, or pages keep changing under this one, as during a large import. That
            // build may have read the pages before the last change, so ask again for later instead of giving up.
            $request = resolve(RequestSiteSitemapRegenerationAction::class);

            throw_unless($request->canAskAgainLater(), $exception);

            // A build that is stopped every time (time limit, memory) leaves its lock behind. Asking again without end
            // would hide that from the owner.
            Cache::add($waitsKey, 0, now()->addHours(2));
            throw_if((int) Cache::increment($waitsKey) > self::MAX_WAITS, $exception);

            Log::warning('capell: the sitemap could not be built now and is asked for again', ['site_id' => $this->siteId, 'reason' => $exception->getMessage()]);

            $request->handle($site);
        }
    }

    public function uniqueId(): string
    {
        return 'capell-site-discovery:sitemap-regeneration:' . $this->siteId;
    }

    private function uniqueSeconds(): int
    {
        $seconds = config('capell-site-discovery.event_sitemap_regeneration.unique_for_seconds', 900);

        return is_numeric($seconds) ? max(60, (int) $seconds) : 900;
    }
}
