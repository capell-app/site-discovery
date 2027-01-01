<?php

declare(strict_types=1);

use Capell\Core\Data\PublicModelWithdrawalData;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\SiteDomain;
use Capell\SiteDiscovery\Jobs\RegenerateSiteSitemapIncrementallyJob;
use Capell\SiteDiscovery\Support\Sitemap\XmlSitemapGenerator;
use Capell\SiteDiscovery\Tests\SiteDiscoveryTestCase;
use Illuminate\Bus\BusServiceProvider;

use function Illuminate\Support\defer;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\get;

uses(SiteDiscoveryTestCase::class);

/**
 * Core announces a planned time with the keys of the page and its site. Nothing saves the page at that moment.
 *
 * @param  array<string, mixed>  $times
 */
function sitemapPageWithPlannedTimes(array $times): Page
{
    Storage::fake('local');
    config()->set('queue.default', 'sync');

    $language = Language::factory()->create();
    $domain = SiteDomain::factory()->state([
        'domain' => 'planned.example.test',
        'language_id' => $language->getKey(),
        'scheme' => 'https',
        'path' => null,
    ])->create();
    $page = Page::factory()->site($domain->site)->withTranslations(collect([$language]))->create($times);

    // What the saves above asked for is done before the planned time comes.
    defer()->invoke();
    resolve(XmlSitemapGenerator::class)->process($domain->site);
    Cache::flush();

    return $page;
}

it('lists a page in the sitemap once its planned time has come', function (): void {
    $page = sitemapPageWithPlannedTimes(['visible_from' => now()->addHour()]);
    $address = $page->pageUrls->load('siteDomain')->sole()->full_url;

    get('https://planned.example.test/sitemap.xml')->assertOk()->assertDontSee($address, escape: false);

    $this->travel(2)->hours();
    event(new FrontendSurrogateKeysInvalidated(['page-' . $page->id, 'site-' . $page->site_id]));
    defer()->invoke();

    get('https://planned.example.test/sitemap.xml')->assertOk()->assertSee($address, escape: false);
});

it('takes a page out of the sitemap once its planned end has come', function (): void {
    $page = sitemapPageWithPlannedTimes(['visible_from' => now()->subDay(), 'visible_until' => now()->addHour()]);
    $address = $page->pageUrls->load('siteDomain')->sole()->full_url;

    get('https://planned.example.test/sitemap.xml')->assertOk()->assertSee($address, escape: false);

    $this->travel(2)->hours();
    event(new FrontendSurrogateKeysInvalidated(
        ['page-' . $page->id, 'site-' . $page->site_id],
        PublicModelWithdrawalData::forModel($page),
    ));
    defer()->invoke();

    get('https://planned.example.test/sitemap.xml')->assertOk()->assertDontSee($address, escape: false);
});

it('does not build the sitemap again for a change that names the site alone', function (): void {
    $page = sitemapPageWithPlannedTimes([]);
    app()->register(BusServiceProvider::class);
    Bus::fake();

    event(new FrontendSurrogateKeysInvalidated(['site-' . $page->site_id]));
    defer()->invoke();

    Bus::assertNotDispatched(RegenerateSiteSitemapIncrementallyJob::class);
});
