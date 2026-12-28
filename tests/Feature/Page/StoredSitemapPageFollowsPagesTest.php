<?php

declare(strict_types=1);

use Capell\Core\Data\PublicModelWithdrawalData;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\HtmlCache\Actions\ClearCachedUrlsForModelAction;
use Capell\HtmlCache\Providers\HtmlCacheServiceProvider;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Capell\SiteDiscovery\Support\Creator\SitemapPageCreator;
use Capell\SiteDiscovery\Support\Sitemap\SitemapPublicReadWithdrawalStep;
use Capell\SiteDiscovery\Tests\SiteDiscoveryHtmlCacheTestCase;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\get;

uses(SiteDiscoveryHtmlCacheTestCase::class, TestingFrontend::class);

beforeEach(function (): void {
    Storage::fake('page_cache');
    app()->forgetInstance(HtmlCacheStore::class);
    config()->set('capell-html-cache.enabled', true);
    config()->set('capell-html-cache.write_enabled', true);
    config()->set('capell.disable_cache', false);
    $languages = Language::factory()->count(1)->create();
    $this->site = Site::factory()->withTranslations($languages)->create();
    $address = resolve(SitemapPageCreator::class)->createSitemapPage($this->site, $languages)->pageUrl;
    throw_unless($address instanceof PageUrl, RuntimeException::class, 'Expected the sitemap page to have a page URL.');
    $this->address = $address->full_url;
    $this->makePage = fn (array $dates = []): Page => Page::factory()->site($this->site)->withTranslations($languages, ['title' => 'Summer fair'])
        ->create(['name' => 'Summer fair', ...$dates]);
});

/** What the next visitor reads, once the work that waits for the end of a request is done. */
function storedSitemapPageText(string $address): string
{
    resolve(DeferredCallbackCollection::class)->invoke();
    $response = get($address)->assertOk();
    resolve(DeferredCallbackCollection::class)->invoke();

    return (string) $response->getContent();
}

it('leaves a page out of the stored Sitemap page when it goes', function (Closure $leave): void {
    $page = ($this->makePage)();
    expect(storedSitemapPageText($this->address))->toContain('Summer fair');
    expect(get($this->address)->headers->get('X-Frontend-Cache'))->toBe('HIT');

    $leave($page);

    expect(storedSitemapPageText($this->address))->not->toContain('Summer fair');
})->with([
    'unpublished' => [static fn (Page $page): bool => $page->update(['visible_until' => now()->subMinute()])],
    'deleted' => [static fn (Page $page): ?bool => $page->delete()],
    'at a planned time' => [static function (Page $page): void {
        Page::query()->whereKey($page->getKey())->update(['visible_until' => now()->subMinute()]);
        event(new FrontendSurrogateKeysInvalidated(['page-' . $page->id], PublicModelWithdrawalData::forModel($page)));
    }],
]);

it('names a page in the stored Sitemap page when it comes or changes', function (): void {
    expect(storedSitemapPageText($this->address))->not->toContain('Summer fair');

    $page = ($this->makePage)();
    expect(storedSitemapPageText($this->address))->toContain('Summer fair');

    $page->delete();
    expect(storedSitemapPageText($this->address))->not->toContain('Summer fair');

    $page->restore();
    expect(storedSitemapPageText($this->address))->toContain('Summer fair');

    $page->translations()->firstOrFail()->update(['title' => 'Winter fair']);
    expect(storedSitemapPageText($this->address))->toContain('Winter fair')->not->toContain('Summer fair');
});

it('clears the Sitemap page and no other for one change, and also when what visitors may read changes', function (): void {
    $page = ($this->makePage)();
    storedSitemapPageText($this->address);
    $other = $page->pageUrls()->whereNull('type')->firstOrFail()->full_url;
    get($other)->assertOk();
    expect(get($other)->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and(get($this->address)->headers->get('X-Frontend-Cache'))->toBe('HIT');

    resolve(SitemapPublicReadWithdrawalStep::class)($this->site->id);
    resolve(DeferredCallbackCollection::class)->invoke();

    expect(get($other)->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and(get($this->address)->headers->get('X-Frontend-Cache'))->toBe('MISS');
});

it('queues work for the stored Sitemap page only while HTML Cache is installed', function (bool $isInstalled): void {
    resolve(DeferredCallbackCollection::class)->invoke();
    CapellCore::forcePackageInstalled(HtmlCacheServiceProvider::$packageName, $isInstalled);
    expect(CapellCore::isPackageAvailable(HtmlCacheServiceProvider::$packageName))->toBeTrue();
    Queue::fake();

    resolve(SitemapPublicReadWithdrawalStep::class)($this->site->id);
    resolve(DeferredCallbackCollection::class)->invoke();

    if ($isInstalled) {
        ClearCachedUrlsForModelAction::assertPushed();
    } else {
        ClearCachedUrlsForModelAction::assertNotPushed();
    }
})->with(['installed' => [true], 'in the code base only' => [false]]);
