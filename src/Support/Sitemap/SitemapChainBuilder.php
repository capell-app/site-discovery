<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Support\Sitemap;

use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\SiteDiscovery\Data\SitemapPageData;
use Illuminate\Support\Collection;
use RuntimeException;

final class SitemapChainBuilder
{
    /**
     * Build the ancestor chain starting at the given parent, attaching provided children.
     * Returns the top-level node as a SitemapPageData object.
     *
     * @param  null|Collection<int, SitemapPageData>  $children
     */
    public static function build(Page $page, ?Collection $children = null, bool $withEditUrl = false): SitemapPageData
    {
        $node = new SitemapPageData(
            label: $page->translation->label ?? $page->name,
            url: self::pageUrl($page),
            children: $children,
            lastModified: SitemapPageData::resolveLastModified($page),
            changeFrequency: self::resolveChangeFrequency($page),
            priority: self::resolvePriority($page),
            editUrl: $withEditUrl ? GetEditPageResourceUrlAction::run($page) : null,
            pageableType: $page->getMorphClass(),
            pageId: (int) $page->getKey(),
        );

        $ancestor = $page->parent;
        while ($ancestor !== null) {
            // A page without a URL (its URL row was taken over by a redirect, say) is not a sitemap
            // node. Skip it and keep climbing, so one such page cannot fail the whole site's sitemap.
            if (! $ancestor->pageUrl instanceof PageUrl) {
                $ancestor = $ancestor->parent;

                continue;
            }

            $node = new SitemapPageData(
                label: $ancestor->translation->label ?? $ancestor->name,
                url: self::pageUrl($ancestor),
                children: collect([$node]),
                lastModified: SitemapPageData::resolveLastModified($ancestor),
                changeFrequency: self::resolveChangeFrequency($ancestor),
                priority: self::resolvePriority($ancestor),
                editUrl: $withEditUrl ? GetEditPageResourceUrlAction::run($ancestor) : null,
                pageableType: $ancestor->getMorphClass(),
                pageId: $ancestor->id,
            );

            $ancestor = $ancestor->parent;
        }

        return $node;
    }

    /**
     * Hang the children from the nearest page with a URL, starting at the given page and climbing.
     * Returns the children flat when no page in the chain has a URL.
     *
     * @param  Collection<int, SitemapPageData>  $children
     * @return Collection<int, SitemapPageData>
     */
    public static function buildFromNearestPageWithUrl(?Page $page, Collection $children, bool $withEditUrl = false): Collection
    {
        while ($page instanceof Page && ! $page->pageUrl instanceof PageUrl) {
            $page = $page->parent;
        }

        if (! $page instanceof Page) {
            return $children;
        }

        return collect([self::build($page, $children, $withEditUrl)]);
    }

    private static function resolveChangeFrequency(Page $page): string
    {
        return (string) ($page->meta['cache_time'] ?? 'always');
    }

    private static function resolvePriority(Page $page): float
    {
        return (float) ($page->meta['priority'] ?? 0.5);
    }

    private static function pageUrl(Page $page): string
    {
        $pageUrl = $page->pageUrl;

        throw_unless($pageUrl instanceof PageUrl, RuntimeException::class, 'Sitemap page requires a page URL.');

        return $pageUrl->full_url;
    }
}
