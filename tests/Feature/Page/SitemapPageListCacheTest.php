<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\SiteDiscovery\Support\Creator\SitemapPageCreator;
use Capell\SiteDiscovery\Tests\SiteDiscoveryTestCase;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\get;

uses(SiteDiscoveryTestCase::class, TestingFrontend::class);

// The visitor Sitemap page reads its page list from a payload cached for an hour. A page that is created,
// retitled or deleted must reach the next request, whether or not the shared HTML cache is switched on.
beforeEach(function (): void {
    config()->set('capell.disable_cache', false);
});

/** @return array{site: Site, languages: Collection<int, Language>, url: string} */
function sitemapPageListSurface(bool $htmlCache): array
{
    config()->set('capell-html-cache.enabled', $htmlCache);
    $languages = Language::factory()->count(1)->create();
    $site = Site::factory()->withTranslations($languages)->create();
    $sitemapPage = resolve(SitemapPageCreator::class)->createSitemapPage($site, $languages);
    $pageUrl = $sitemapPage->pageUrl;

    throw_unless($pageUrl instanceof PageUrl, RuntimeException::class, 'Expected the sitemap page to have a page URL.');

    return ['site' => $site, 'languages' => $languages, 'url' => $pageUrl->full_url];
}

dataset('html cache', ['html cache on' => true, 'html cache off' => false]);

it('lists a page created after the Sitemap page was first rendered', function (bool $htmlCache): void {
    ['site' => $site, 'languages' => $languages, 'url' => $url] = sitemapPageListSurface($htmlCache);
    expect((string) get($url)->assertOk()->getContent())->not->toContain('Freshly created page');

    Page::factory()->site($site)->withTranslations($languages, ['title' => 'Freshly created page'])->create(['name' => 'Freshly created page']);

    expect((string) get($url)->assertOk()->getContent())->toContain('Freshly created page');
})->with('html cache');

it('shows a page title edited after the Sitemap page was first rendered', function (bool $htmlCache): void {
    ['site' => $site, 'languages' => $languages, 'url' => $url] = sitemapPageListSurface($htmlCache);
    $page = Page::factory()->site($site)->withTranslations($languages, ['title' => 'Original page title'])->create(['name' => 'Original page title']);
    expect((string) get($url)->assertOk()->getContent())->toContain('Original page title');

    $page->translations()->get()->each(fn (Translation $translation): bool => $translation->update(['title' => 'Retitled page']));

    $html = (string) get($url)->assertOk()->getContent();
    expect($html)->toContain('Retitled page')->not->toContain('Original page title');
})->with('html cache');

it('drops a page deleted after the Sitemap page was first rendered', function (bool $htmlCache): void {
    ['site' => $site, 'languages' => $languages, 'url' => $url] = sitemapPageListSurface($htmlCache);
    $page = Page::factory()->site($site)->withTranslations($languages, ['title' => 'Doomed page'])->create(['name' => 'Doomed page']);
    expect((string) get($url)->assertOk()->getContent())->toContain('Doomed page');

    $page->delete();

    expect((string) get($url)->assertOk()->getContent())->not->toContain('Doomed page');
})->with('html cache');

it('keeps a rolled-back retitle out of the Sitemap page', function (): void {
    ['site' => $site, 'languages' => $languages, 'url' => $url] = sitemapPageListSurface(false);
    $page = Page::factory()->site($site)->withTranslations($languages, ['title' => 'Kept page title'])->create(['name' => 'Kept page title']);
    expect((string) get($url)->assertOk()->getContent())->toContain('Kept page title');

    // A visitor request that lands while an edit is still uncommitted must not rebuild the list from that edit.
    DB::beginTransaction();
    $page->translations()->get()->each(fn (Translation $translation): bool => $translation->update(['title' => 'Rolled back title']));
    get($url)->assertOk();
    DB::rollBack();

    $html = (string) get($url)->assertOk()->getContent();
    expect($html)->toContain('Kept page title')->not->toContain('Rolled back title');
});

it('shows a retitle once the transaction that made it commits', function (): void {
    ['site' => $site, 'languages' => $languages, 'url' => $url] = sitemapPageListSurface(false);
    $page = Page::factory()->site($site)->withTranslations($languages, ['title' => 'Before commit title'])->create(['name' => 'Before commit title']);
    expect((string) get($url)->assertOk()->getContent())->toContain('Before commit title');

    DB::transaction(function () use ($page, $url): void {
        $page->translations()->get()->each(fn (Translation $translation): bool => $translation->update(['title' => 'After commit title']));
        get($url)->assertOk();
    });

    $html = (string) get($url)->assertOk()->getContent();
    expect($html)->toContain('After commit title')->not->toContain('Before commit title');
});
