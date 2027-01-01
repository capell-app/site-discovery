<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\SiteDiscovery\Actions\BuildPublicSitemapTreeAction;
use Capell\SiteDiscovery\Tests\SiteDiscoveryTestCase;
use Illuminate\Support\Facades\Cache;

uses(SiteDiscoveryTestCase::class);

it('lists the pages of a site without holding the text of all of them', function (): void {
    // Catches: the Sitemap page of a site with 600 pages needing more than the 128 MB many servers give PHP.
    $pages = 30;
    $textOfAPage = 512 * 1024;
    $language = Language::factory()->english(isDefault: true)->createOne();
    $site = Site::factory()->language($language)->withTranslations($language)->createOne();
    $domain = $site->siteDomains()->firstOrFail();

    for ($page = 1; $page <= $pages; $page++) {
        Page::factory()->site($site)->withTranslations($language, slug: '/page-' . $page)->createOne();
    }

    Cache::flush();
    // Once with little text, so that the classes this loads are not counted.
    expect(BuildPublicSitemapTreeAction::run($site, $domain, $language))->toHaveCount($pages);

    Translation::query()->where('translatable_type', (new Page)->getMorphClass())->update(['content' => str_repeat('x', $textOfAPage)]);
    Cache::flush();
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();

    expect(BuildPublicSitemapTreeAction::run($site, $domain, $language))->toHaveCount($pages)
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(intdiv($pages * $textOfAPage, 2));
});
