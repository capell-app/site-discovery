<?php

declare(strict_types=1);

use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Frontend\Support\Security\PublicHtmlSafetyInspector;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Capell\SiteDiscovery\Support\Creator\SitemapPageCreator;
use Capell\SiteDiscovery\Tests\SiteDiscoveryHtmlCacheTestCase;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

uses(SiteDiscoveryHtmlCacheTestCase::class, TestingFrontend::class);

// Bug caught: the Site Discovery manifest declared its output not cacheable, so the visitor Sitemap page was sent
// no-store and never stored, although it lists the same public pages for every visitor. This runs the manifest as
// shipped (no override) so the declaration itself is what is tested.
beforeEach(function (): void {
    Storage::fake('page_cache');
    app()->forgetInstance(HtmlCacheStore::class);
    config()->set('capell-html-cache.enabled', true);
    config()->set('capell-html-cache.write_enabled', true);
    config()->set('capell.disable_cache', false);
});

/**
 * @return array{domain: SiteDomain, url: string, path: string}
 */
function cacheableSitemapSurface(): array
{
    $domain = SiteDomain::factory()->default()->create(['domain' => 'cacheable-sitemap.example.test', 'path' => null, 'scheme' => 'https']);
    $sitemapPage = resolve(SitemapPageCreator::class)->createSitemapPage($domain->site, $domain->site->languages);
    $pageUrl = $sitemapPage->pageUrl;

    throw_unless($pageUrl instanceof PageUrl, RuntimeException::class, 'Expected the sitemap page to have a page URL.');

    // Making the pages is an earlier request, whose waiting work ends before a visitor comes.
    resolve(DeferredCallbackCollection::class)->invoke();

    $path = (string) parse_url($pageUrl->full_url, PHP_URL_PATH);

    return ['domain' => $domain, 'url' => 'https://cacheable-sitemap.example.test' . $path, 'path' => $path];
}

it('declares the Site Discovery manifest cacheable', function (): void {
    $manifest = resolve(CapellPackageRegistry::class)->get('capell-app/site-discovery');

    expect($manifest)->not->toBeNull()
        ->and($manifest?->performance->cacheSafety->cacheable)->toBeTrue()
        ->and($manifest?->performance->cacheSafety->sensitiveOutput)->toBeFalse();
});

it('stores the Sitemap page in the shared HTML cache with nothing that belongs to one visitor', function (): void {
    ['domain' => $domain, 'url' => $url, 'path' => $path] = cacheableSitemapSurface();
    $file = resolve(HtmlCachePathResolver::class)->pathForUrl($path, $domain);

    // An anonymous visitor renders the page that the cache then stores for everyone.
    $first = get($url)->assertOk();

    expect($first->headers->get('X-Frontend-Cache'))->toBe('MISS')
        ->and((string) $first->headers->get('Cache-Control'))->not->toContain('no-store')
        ->and(Storage::disk('page_cache')->exists($file))->toBeTrue();

    $cached = (string) Storage::disk('page_cache')->get($file);

    expect($cached)->not->toMatch('/<meta\b[^>]*name="csrf-token"[^>]*content="[^"]+"/')
        ->and(resolve(PublicHtmlSafetyInspector::class)->containsBakedCsrfToken($cached))->toBeFalse();

    // A signed-in visitor with a live session is handed the same stored copy, with none of their own details in it.
    $visitor = User::factory()->create(['name' => 'Visitor Vera', 'email' => 'vera.private@example.test']);
    actingAs($visitor);
    session()->start();
    session()->regenerateToken();

    $visitorToken = csrf_token();

    $second = get($url)->assertOk();

    expect($visitorToken)->not->toBe('')
        ->and($second->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and($second->getContent())->toBe($cached)
        ->and($second->getContent())->not->toContain($visitorToken)
        ->and($second->getContent())->not->toContain('Visitor Vera')
        ->and($second->getContent())->not->toContain('vera.private@example.test');
});

// The page reads no query string. The only one the module knows, ?p=N, picks a chunk of the XML download, and it is
// not on the cache's allow-list, so such a request is rendered fresh and never stored under the plain page's key.
it('keeps a query-string request for the Sitemap out of the stored copy of the plain page', function (): void {
    ['domain' => $domain, 'url' => $url, 'path' => $path] = cacheableSitemapSurface();
    $file = resolve(HtmlCachePathResolver::class)->pathForUrl($path, $domain);

    get($url . '?p=2&utm_source=newsletter')->assertOk();

    expect(Storage::disk('page_cache')->exists($file))->toBeFalse();

    get($url)->assertOk();

    expect(Storage::disk('page_cache')->exists($file))->toBeTrue();
    expect(get($url . '?p=2&utm_source=newsletter')->assertOk()->headers->get('X-Frontend-Cache'))->not->toBe('HIT');
});

// The XML sitemap is a file generated per domain and revalidated on every fetch ('public, no-cache'); it is the
// same for everyone.
it('serves the XML sitemap the same to every visitor', function (): void {
    config([
        'capell.sitemap.disk' => 'array',
        'capell.sitemap.directory' => 'sitemaps_cache_test',
        'capell.sitemap.xml_path' => '/sitemap.xml',
    ]);
    Storage::fake('array');
    $domain = SiteDomain::factory()->default()->create(['domain' => 'cacheable-sitemap.example.test', 'path' => null, 'scheme' => 'https']);
    $xml = '<?xml version="1.0" encoding="UTF-8"?><urlset><url><loc>https://cacheable-sitemap.example.test/about</loc></url></urlset>';
    Storage::disk('array')->put('sitemaps_cache_test/' . $domain->getDomainKey() . '.xml', $xml);

    $anonymous = get('https://cacheable-sitemap.example.test/sitemap.xml')->assertOk();

    actingAs(User::factory()->create(['name' => 'Visitor Vera', 'email' => 'vera.private@example.test']));
    $signedIn = get('https://cacheable-sitemap.example.test/sitemap.xml')->assertOk();

    expect($signedIn->getContent())->toBe($anonymous->getContent())
        ->and($signedIn->getContent())->not->toContain('vera.private@example.test')
        ->and($anonymous->headers->get('ETag'))->toBe($signedIn->headers->get('ETag'));
});
