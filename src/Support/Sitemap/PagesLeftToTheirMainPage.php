<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Support\Sitemap;

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\DiscoveryFoundation\Data\PublicUrlRegistryEntryData;
use Capell\SiteDiscovery\Actions\DiscoverPublicPagesAction;
use Capell\SiteDiscovery\Data\DiscoverablePageData;
use Illuminate\Support\Collection;

/**
 * Pages that name another page as their main version. A sitemap lists the main one only. The copy is listed again as
 * soon as its main page cannot be: it is a draft, closed, deleted, kept from search engines or names another page itself.
 */
final class PagesLeftToTheirMainPage
{
    /**
     * @return array<int, string> page id => address
     */
    public static function of(Site $site, Language $language): array
    {
        // Few sites have such a page, and listing the pages of a site takes several queries.
        $hasChoice = Page::query()->where('site_id', $site->getKey())->whereNotNull('meta->canonical_pageable_id')->exists();

        return $hasChoice ? self::among(DiscoverPublicPagesAction::run($site, $language, withText: false)) : [];
    }

    /**
     * @param  Collection<int, PublicUrlRegistryEntryData>  $entries
     * @return array<string, true> address without a closing slash => true
     */
    public static function addressesIn(Collection $entries): array
    {
        $addresses = [];

        foreach ($entries->unique(static fn (PublicUrlRegistryEntryData $entry): string => $entry->siteId . '|' . $entry->languageId) as $entry) {
            $site = $entry->siteId === null ? null : Site::query()->find($entry->siteId);
            $language = $entry->languageId === null ? null : Language::query()->find($entry->languageId);

            if ($site instanceof Site && $language instanceof Language) {
                foreach (self::of($site, $language) as $address) {
                    $addresses[rtrim($address, '/')] = true;
                }
            }
        }

        return $addresses;
    }

    /**
     * @param  Collection<int, DiscoverablePageData>  $listed  every page the sitemap of a site can list
     * @return array<int, string> page id => address
     */
    public static function among(Collection $listed): array
    {
        $byId = $listed->keyBy(static fn (DiscoverablePageData $data): int => $data->pageId);

        return $listed
            ->filter(static function (DiscoverablePageData $data) use ($byId): bool {
                $main = $byId->get(self::mainPageId($data));

                return self::ownAddress($data) === null
                    && $main instanceof DiscoverablePageData
                    && self::mainPageId($main) === null
                    && in_array(self::ownAddress($main), [null, rtrim($main->url, '/')], true);
            })
            ->mapWithKeys(static fn (DiscoverablePageData $data): array => [$data->pageId => $data->url])
            ->all();
    }

    private static function mainPageId(DiscoverablePageData $data): ?int
    {
        $meta = $data->page?->meta;
        $id = data_get($meta, 'canonical_pageable_id');

        return is_numeric($id) && (int) $id !== $data->pageId && data_get($meta, 'canonical_pageable_type') === $data->page?->getMorphClass()
            ? (int) $id
            : null;
    }

    /** The address typed for a page, which goes before the page chosen for it. */
    private static function ownAddress(DiscoverablePageData $data): ?string
    {
        $address = data_get($data->page?->meta, 'canonical_url');

        return is_string($address) && trim($address) !== '' ? rtrim(trim($address), '/') : null;
    }
}
