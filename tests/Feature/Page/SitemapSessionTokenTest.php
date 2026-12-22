<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Frontend\Support\Security\PublicHtmlSafetyInspector;
use Capell\Frontend\Support\Security\PublicLivewireScripts;
use Capell\SiteDiscovery\Support\Creator\SitemapPageCreator;
use Capell\SiteDiscovery\Tests\SiteDiscoveryTestCase;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\get;

use Symfony\Component\HttpFoundation\Cookie;

uses(SiteDiscoveryTestCase::class, TestingFrontend::class);

// Bug caught: the sitemap page carried the visitor's CSRF token in Livewire's script tag, so the
// shared HTML cache refused to store it. It has nothing to submit, so it must carry none.
it('renders the sitemap page without the visitor session token, so the shared HTML cache can store it', function (): void {
    $languages = Language::factory()->count(1)->create();
    $site = Site::factory()->withTranslations($languages)->create();
    $sitemapPage = resolve(SitemapPageCreator::class)->createSitemapPage($site, $languages);

    session()->start();
    session()->regenerateToken();
    $visitorToken = csrf_token();

    $pageUrl = $sitemapPage->pageUrl;

    throw_unless($pageUrl instanceof PageUrl, RuntimeException::class, 'Expected the sitemap page to have a page URL.');

    $html = (string) get($pageUrl->full_url)->assertOk()->getContent();

    expect($visitorToken)->toBeString()->not->toBe('')
        ->and($html)->toContain('data-update-uri')
        ->and($html)->not->toContain($visitorToken)
        ->and($html)->toMatch('/<script\b[^>]*data-livewire-csrf-endpoint="[^"]+"/')
        ->and($html)->not->toMatch('/<meta\b[^>]*name="csrf-token"/')
        ->and(resolve(PublicHtmlSafetyInspector::class)->containsBakedCsrfToken($html))->toBeFalse();
});

function sitemapStoredCopyPart(string $pattern, string $html): string
{
    throw_unless(preg_match($pattern, $html, $matches) === 1, RuntimeException::class, 'The stored copy of the sitemap page lacks ' . $pattern);

    return $matches[1];
}

/**
 * Plays the browser against the HTML the shared cache would hand a second visitor: reads the empty
 * token placeholder and the endpoint named in the page, fetches that visitor's own token the way
 * the page's script does, and sends a Livewire update with it.
 */
it('lets a second visitor update the Sitemap from a copy of the page rendered for the first, with no 419', function (): void {
    $languages = Language::factory()->count(1)->create();
    $site = Site::factory()->withTranslations($languages)->create();
    $sitemapPage = resolve(SitemapPageCreator::class)->createSitemapPage($site, $languages);
    $pageUrl = $sitemapPage->pageUrl;

    throw_unless($pageUrl instanceof PageUrl, RuntimeException::class, 'Expected the sitemap page to have a page URL.');

    // The first visitor renders the page that the cache would store.
    $storedCopy = (string) get($pageUrl->full_url)->assertOk()->getContent();

    $endpoint = sitemapStoredCopyPart('/<script\b[^>]*data-livewire-csrf-endpoint="([^"]+)"/', $storedCopy);
    $updateUri = sitemapStoredCopyPart('/<script\b(?=[^>]*\bdata-update-uri=)[^>]*\bdata-update-uri="([^"]+)"/', $storedCopy);
    $snapshot = html_entity_decode(sitemapStoredCopyPart('/wire:snapshot="([^"]+)"/', $storedCopy), ENT_QUOTES);
    $sessionCookieName = config('session.cookie');

    throw_unless(is_string($sessionCookieName), RuntimeException::class, 'Expected a session cookie name.');

    expect($storedCopy)->toContain('capellLivewireCsrfHydration');

    $update = fn (string $token, string $sessionCookie): TestResponse => $this
        ->withHeaders(['X-Livewire' => '1', 'Accept' => 'application/json'])
        ->withCookie($sessionCookieName, $sessionCookie)
        ->postJson($updateUri, [
            '_token' => $token,
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => [],
                'calls' => [['path' => '', 'method' => '$refresh', 'params' => []]],
            ]],
        ]);

    // Laravel skips CSRF checks while the environment is "testing"; this test is about those checks.
    app()['env'] = 'production';

    // A different visitor, in a session of their own, asks the endpoint named in the page for a token.
    $tokenResponse = $this->getJson($endpoint)->assertOk();
    $secondVisitorToken = $tokenResponse->json('token');
    $sessionCookie = $tokenResponse->getCookie($sessionCookieName);

    throw_unless(is_string($secondVisitorToken), RuntimeException::class, 'Expected the token endpoint to answer with a token.');

    throw_unless($sessionCookie instanceof Cookie, RuntimeException::class, 'Expected the token endpoint to start the visitor a session.');

    $secondVisitorCookie = $sessionCookie->getValue();

    throw_unless(is_string($secondVisitorCookie), RuntimeException::class, 'Expected a session cookie value.');

    expect($secondVisitorToken)->not->toBe('');

    // Without a token, or with another visitor's, Livewire answers 419: the checks are really on.
    $update('', $secondVisitorCookie)->assertStatus(419);
    $update('another-visitors-token', $secondVisitorCookie)->assertStatus(419);

    // With the token the page's script fetched, the update goes through.
    $update($secondVisitorToken, $secondVisitorCookie)->assertOk();
});

/**
 * The token Livewire's browser runtime sends: the csrf-token meta tag when the page has one (empty or
 * not), otherwise the runtime script tag's data-csrf attribute.
 */
function sitemapTokenLivewireWouldSend(string $html): string
{
    if (preg_match('/<meta\b[^>]*name="csrf-token"[^>]*>/', $html, $meta) === 1) {
        return preg_match('/\bcontent="([^"]*)"/', $meta[0], $content) === 1 ? $content[1] : '';
    }

    return sitemapStoredCopyPart('/<script\b(?=[^>]*\bdata-update-uri=)[^>]*\bdata-csrf="([^"]*)"/', $html);
}

// The theme that ships today prints Livewire with the stock directive. With the new Frontend a page
// like that must keep working: no empty token meta tag in front of Livewire's own token.
it('updates the Sitemap with its own token when the layout still prints the stock Livewire directive', function (): void {
    $layout = (string) file_get_contents(dirname((string) (new ReflectionClass(PublicLivewireScripts::class))->getFileName(), 4) . '/resources/views/app.blade.php');
    $stock = str_replace('{!! PublicLivewireScripts::render() !!}', '@livewireScripts', $layout, $count);

    throw_unless($count === 1, RuntimeException::class, 'Expected Frontend\'s layout to print Livewire through PublicLivewireScripts::render().');

    $directory = sys_get_temp_dir() . '/capell-stock-layout-' . bin2hex(random_bytes(4));
    mkdir($directory);
    file_put_contents($directory . '/app.blade.php', $stock);
    view()->getFinder()->prependNamespace('capell', [$directory]);
    view()->flushFinderCache();

    $languages = Language::factory()->count(1)->create();
    $site = Site::factory()->withTranslations($languages)->create();
    $sitemapPage = resolve(SitemapPageCreator::class)->createSitemapPage($site, $languages);
    $pageUrl = $sitemapPage->pageUrl;

    throw_unless($pageUrl instanceof PageUrl, RuntimeException::class, 'Expected the sitemap page to have a page URL.');

    $page = get($pageUrl->full_url)->assertOk();
    $html = (string) $page->getContent();
    $sessionCookieName = config('session.cookie');
    $sessionCookie = is_string($sessionCookieName) ? $page->getCookie($sessionCookieName) : null;

    throw_unless($sessionCookie instanceof Cookie, RuntimeException::class, 'Expected the page to start the visitor a session.');

    $token = sitemapTokenLivewireWouldSend($html);

    expect($html)->not->toContain('capellLivewireCsrfHydration')
        ->and($token)->not->toBe('');

    // Laravel skips CSRF checks while the environment is "testing"; this test is about those checks.
    app()['env'] = 'production';

    $this->withHeaders(['X-Livewire' => '1', 'Accept' => 'application/json'])
        ->withCookie((string) $sessionCookieName, (string) $sessionCookie->getValue())
        ->postJson(sitemapStoredCopyPart('/<script\b(?=[^>]*\bdata-update-uri=)[^>]*\bdata-update-uri="([^"]+)"/', $html), [
            '_token' => $token,
            'components' => [[
                'snapshot' => html_entity_decode(sitemapStoredCopyPart('/wire:snapshot="([^"]+)"/', $html), ENT_QUOTES),
                'updates' => [],
                'calls' => [['path' => '', 'method' => '$refresh', 'params' => []]],
            ]],
        ])
        ->assertOk();
});
