<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Capell\SiteDiscovery\Support\Creator\SitemapPageCreator;
use Capell\SiteDiscovery\Tests\SiteDiscoveryHtmlCacheTestCase;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\get;
use function Pest\Laravel\withCookie;
use function Pest\Laravel\withSession;

use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

uses(SiteDiscoveryHtmlCacheTestCase::class, TestingFrontend::class);

/*
 * The Sitemap page lists the same pages for everyone, so a signed-out visitor who already has a session must get the
 * stored copy. Their own visit never stores it. Nothing here is configured by the site owner.
 */
beforeEach(function (): void {
    Storage::fake('page_cache');
    app()->forgetInstance(HtmlCacheStore::class);
    config()->set('capell-html-cache.enabled', true);
    config()->set('capell-html-cache.write_enabled', true);
    config()->set('capell.disable_cache', false);
    config()->set('session.cookie', 'capell_session');
    config()->set('auth.guards.customer', ['driver' => 'session', 'provider' => 'users']);
});

/**
 * @return array{url: string, file: string, page: Page}
 */
function anonymousSessionSitemap(string $address = '/sitemap'): array
{
    $domain = SiteDomain::factory()->default()->create(['domain' => 'session-sitemap.example.test', 'path' => null, 'scheme' => 'https']);
    $page = resolve(SitemapPageCreator::class)->createSitemapPage($domain->site, $domain->site->languages);
    PageUrl::query()->where('pageable_id', $page->getKey())->where('pageable_type', $page->getMorphClass())->update(['url' => $address]);
    // Making the pages is an earlier request, whose waiting work ends before a visitor comes.
    resolve(DeferredCallbackCollection::class)->invoke();

    return [
        'url' => 'https://session-sitemap.example.test' . $address,
        'file' => resolve(HtmlCachePathResolver::class)->pathForUrl($address, $domain),
        'page' => $page,
    ];
}

/**
 * A request from a visitor whose session cookie names a live session holding the given data.
 *
 * @param  array<string, mixed>  $session
 * @return TestResponse<SymfonyResponse>
 */
function visitSitemapWithSession(string $url, array $session = []): TestResponse
{
    withSession($session);

    session()->regenerateToken();
    // Saved as the previous request would have left it, so a flashed message is waiting to be shown.
    session()->save();

    return withCookie('capell_session', session()->getId())->get($url);
}

function storedSitemap(string $file): ?string
{
    return Storage::disk('page_cache')->exists($file) ? (string) Storage::disk('page_cache')->get($file) : null;
}

it('never stores the Sitemap from the visit of someone who already has a session', function (array $session): void {
    ['url' => $url, 'file' => $file] = anonymousSessionSitemap();

    $response = visitSitemapWithSession($url, $session)->assertOk();

    expect((string) $response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and(storedSitemap($file))->toBeNull();
})->with([
    'nothing in the session' => [[]],
    'a basket in the session' => [['shop.basket' => 'basket-of-one-visitor']],
]);

it('serves the stored Sitemap to a signed-out visitor who already has a session', function (): void {
    // The site owner chose this address; nothing knows it as "/sitemap".
    ['url' => $url, 'file' => $file] = anonymousSessionSitemap('/plan-du-site');
    get($url)->assertOk();
    $stored = storedSitemap($file);

    // A basket changes nothing on this page.
    $response = visitSitemapWithSession($url, ['shop.basket' => 'basket-of-one-visitor'])->assertOk();

    expect($stored)->toBeString()
        ->and($response->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and($response->getContent())->toBe($stored)
        ->and($response->headers->getCookies())->toBe([]);
});

it('keeps the Sitemap private while the session carries a message or a validation error', function (array $session): void {
    ['url' => $url, 'file' => $file] = anonymousSessionSitemap();

    $miss = visitSitemapWithSession($url, $session)->assertOk();
    expect((string) $miss->headers->get('Cache-Control'))->toContain('no-store')
        ->and(storedSitemap($file))->toBeNull();

    $this->flushSession();
    $this->defaultCookies = [];
    get($url)->assertOk();
    expect(storedSitemap($file))->toBeString();

    $withCopy = visitSitemapWithSession($url, $session)->assertOk();
    expect($withCopy->headers->get('X-Frontend-Cache'))->not->toBe('HIT')
        ->and((string) $withCopy->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
})->with([
    'flashed message' => [['notice' => 'Saved', '_flash' => ['old' => [], 'new' => ['notice']]]],
    'validation error' => [fn (): array => ['errors' => (new ViewErrorBag)->put('default', new MessageBag(['email' => ['Enter an email address.']]))]],
    'old form input' => [['_old_input' => ['email' => 'visitor@example.test']]],
]);

it('lets a private path or a bypass rule win over the declared page type', function (array $config): void {
    ['url' => $url, 'file' => $file] = anonymousSessionSitemap();
    get($url)->assertOk();
    expect(storedSitemap($file))->toBeString();
    config($config);

    $response = visitSitemapWithSession($url)->assertOk();

    expect($response->headers->get('X-Frontend-Cache'))->not->toBe('HIT')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
})->with([
    'private path' => [['capell-html-cache.anonymous_session_cookie.private_paths' => ['sitemap']]],
    'bypass path' => [['capell-html-cache.bypass.paths' => ['/sitemap']]],
    'bypass cookie' => [['capell-html-cache.bypass.cookies' => ['capell_session']]],
]);

it('treats a visitor signed in through another guard on the Sitemap as on any page', function (): void {
    ['url' => $url, 'file' => $file] = anonymousSessionSitemap();
    $session = ['login_customer_' . sha1(SessionGuard::class) => User::factory()->create()->getAuthIdentifier()];

    $miss = visitSitemapWithSession($url, $session)->assertOk();
    expect((string) $miss->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and(storedSitemap($file))->toBeNull();

    $this->flushSession();
    $this->defaultCookies = [];
    get($url)->assertOk();

    $hit = visitSitemapWithSession($url, $session)->assertOk();
    expect($hit->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and((string) $hit->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')->not->toContain('public');
});
