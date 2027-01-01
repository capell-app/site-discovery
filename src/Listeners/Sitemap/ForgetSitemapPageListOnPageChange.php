<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Listeners\Sitemap;

use Capell\Core\Actions\Extensions\RunUnderPackageAdmissionAction;
use Capell\Core\Data\PublicModelWithdrawalData;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Events\PageDeleted;
use Capell\Core\Events\PageSaved;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\SiteDiscovery\Actions\ForgetSitemapPageListAction;
use Capell\SiteDiscovery\Actions\RequestSiteSitemapRegenerationAction;
use Capell\SiteDiscovery\Providers\SiteDiscoveryServiceProvider;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Model;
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

    /**
     * A page that opens or closes at a planned time is not saved then. Core says so with the key of the site, or names
     * the record that left.
     */
    public function onPlannedTime(FrontendSurrogateKeysInvalidated $event): void
    {
        $this->rebuildSitemapFor($event->surrogateKeys);

        if ($event->withdrawal instanceof PublicModelWithdrawalData) {
            $model = Relation::getMorphedModel($event->withdrawal->morphClass) ?? $event->withdrawal->morphClass;

            if (is_a($model, Model::class, true)) {
                $record = $model::query()->withoutGlobalScopes()->whereKey($event->withdrawal->modelKey)->first();
                // Not every record with planned times belongs to a site, such as a widget.
                $this->forget($record?->getAttributes()['site_id'] ?? null);
            }

            return;
        }

        foreach ($event->surrogateKeys as $key) {
            if (preg_match('/^site-(\d+)$/', $key, $matches) === 1) {
                $this->forget($matches[1]);
            }
        }
    }

    /**
     * The XML sitemap is a stored file, so it is built again for a page or article that opened or closed. Core then
     * names both the record and its site. A change of theme or settings names the site alone and moves no address.
     *
     * @param  list<string>  $keys
     */
    private function rebuildSitemapFor(array $keys): void
    {
        if (! array_any($keys, static fn (string $key): bool => preg_match('/^page-\d+$/', $key) === 1)) {
            return;
        }

        foreach ($keys as $key) {
            if (preg_match('/^site-(\d+)$/', $key, $matches) !== 1) {
                continue;
            }

            $siteId = (int) $matches[1];

            RunUnderPackageAdmissionAction::run(SiteDiscoveryServiceProvider::$packageName, static function () use ($siteId): void {
                $site = Site::query()->find($siteId);

                if ($site instanceof Site) {
                    RequestSiteSitemapRegenerationAction::run($site);
                }
            });
        }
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
