<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\SiteDomain;
use Capell\SiteDiscovery\Support\Sitemap\XmlSitemapGenerator;
use Capell\SiteDiscovery\Tests\SiteDiscoveryTestCase;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\get;

uses(SiteDiscoveryTestCase::class);

/**
 * A new site with one page, at an address that may have belonged to another site before.
 *
 * @return array{SiteDomain, string}
 */
function publishedSiteAt(string $host): array
{
    $language = Language::factory()->create();
    $domain = SiteDomain::factory()->state([
        'domain' => $host,
        'language_id' => $language->getKey(),
        'scheme' => 'https',
        'path' => null,
    ])->create();
    $page = Page::factory()->site($domain->site)->withTranslations(collect([$language]))->create();

    resolve(XmlSitemapGenerator::class)->process($domain->site);

    return [$domain, $page->pageUrls->load('siteDomain')->sole()->full_url];
}

beforeEach(function (): void {
    Storage::fake('local');
});

it('stops serving the sitemap of a site that was switched off, and serves it again afterwards', function (): void {
    [$domain, $address] = publishedSiteAt('closed.example.test');

    get('https://closed.example.test/sitemap.xml')->assertOk()->assertSee($address, escape: false);

    $domain->site->update(['status' => false]);
    get('https://closed.example.test/sitemap.xml')->assertNotFound();

    $domain->site->update(['status' => true]);
    get('https://closed.example.test/sitemap.xml')->assertOk()->assertSee($address, escape: false);
});

it('stops serving the sitemap of a deleted site', function (): void {
    [$domain] = publishedSiteAt('deleted.example.test');
    $site = $domain->site;

    $domain->delete();
    $site->delete();

    get('https://deleted.example.test/sitemap.xml')->assertNotFound();
});

it('serves the sitemap of the site that has the address now', function (): void {
    [$formerDomain, $formerAddress] = publishedSiteAt('shared.example.test');
    $formerDomain->delete();

    [, $address] = publishedSiteAt('shared.example.test');

    get('https://shared.example.test/sitemap.xml')
        ->assertOk()
        ->assertSee($address, escape: false)
        ->assertDontSee($formerAddress, escape: false);
});
