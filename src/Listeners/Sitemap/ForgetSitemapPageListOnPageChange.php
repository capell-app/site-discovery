<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Listeners\Sitemap;

use Capell\Core\Actions\Extensions\RunUnderPackageAdmissionAction;
use Capell\Core\Events\PageDeleted;
use Capell\Core\Events\PageSaved;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\SiteDiscovery\Actions\ForgetSitemapPageListAction;
use Capell\SiteDiscovery\Providers\SiteDiscoveryServiceProvider;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The Sitemap page lists the pages the site holds, with their titles and addresses. A page, its translation or its
 * address changing changes that list, so each drops the cached copy at once instead of leaving it for the hour it
 * would otherwise live. This is separate from the queued, debounced regeneration of the XML files. It runs after the
 * change commits: forgetting inside the transaction would let a request that lands before the commit cache the old
 * list again, or a rolled-back edit, for the full hour.
 */
final class ForgetSitemapPageListOnPageChange implements ShouldHandleEventsAfterCommit
{
    public function onPageSaved(PageSaved|PageDeleted $event): void
    {
        $this->forget($event->page->site_id);
    }

    public function onPageUrlChanged(PageUrl $pageUrl): void
    {
        $this->forget($pageUrl->site_id);
    }

    public function onTranslationChanged(Translation $translation): void
    {
        if ($translation->translatable_type !== Relation::getMorphAlias(Page::class)) {
            return;
        }

        $this->forget(Page::query()->withTrashed()->whereKey($translation->translatable_id)->value('site_id'));
    }

    private function forget(mixed $siteId): void
    {
        if (! is_numeric($siteId)) {
            return;
        }

        RunUnderPackageAdmissionAction::run(SiteDiscoveryServiceProvider::$packageName, function () use ($siteId): void {
            ForgetSitemapPageListAction::run((int) $siteId);
        });
    }
}
