<?php

declare(strict_types=1);

use Capell\Core\Actions\PageSavedAction;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\SiteDiscovery\Contracts\DiscoverableUrlSource;
use Capell\SiteDiscovery\Contracts\UrlChangeNotifier;
use Capell\SiteDiscovery\Data\UrlChangeNotificationResultData;
use Capell\SiteDiscovery\Tests\SiteDiscoveryTestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\get;

uses(SiteDiscoveryTestCase::class);

beforeEach(function (): void {
    if (! Schema::hasTable('jobs')) {
        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedSmallInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }

    config([
        'queue.default' => 'database',
        'queue.failed.driver' => 'null',
        'capell.sitemap.disk' => 'array',
        'capell.sitemap.directory' => 'sitemaps_many_saves_test',
        'capell.sitemap.xml_path' => '/sitemap.xml',
        // A second worker in the same process cannot outwait the first one.
        'capell.sitemap.lock_wait_seconds' => 0,
    ]);
    Storage::fake('array');

    $language = Language::factory()->create();
    $this->site = Site::factory()->recycle($language)->withTranslations()->create();
    $this->site->siteDomains()->delete();
    SiteDomain::factory()->create([
        'site_id' => $this->site->id,
        'language_id' => $language->id,
        'scheme' => 'https',
        'domain' => 'example.com',
        'path' => null,
    ]);

    $this->failures = [];
    Event::listen(JobFailed::class, function (JobFailed $event): void {
        $this->failures[] = $event->job->resolveName() . ': ' . $event->exception->getMessage();
    });

    workTheSitemapQueue();
    $this->travel(5)->minutes();
    workTheSitemapQueue();
    Cache::flush();
});

/** What a queue worker does until no job is due. */
function workTheSitemapQueue(): void
{
    $queue = resolve('queue')->connection('database');

    for ($turn = 0; $turn < 200 && $queue->pendingSize('default') > 0; $turn++) {
        resolve('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0));
    }
}

function savePageForSitemap(Site $site): Page
{
    $page = Page::factory()->site($site)->withTranslations()->create();
    PageSavedAction::run($page, ['title' => 'Updated title']);

    return $page;
}

function sitemapAddressOf(Page $page): string
{
    return '<loc>' . $page->pageUrls()->firstOrFail()->full_url . '</loc>';
}

it('lists every page after many saves at once, with no failed job', function (): void {
    // Telling a search engine takes a while. Meanwhile other workers take the jobs of the other pages.
    $slowNotifier = new class implements UrlChangeNotifier
    {
        private bool $busy = false;

        public function notify(Site $site, Language $language, Collection $urls, ?SiteDomain $domain = null): UrlChangeNotificationResultData
        {
            if (! $this->busy) {
                $this->busy = true;

                foreach (range(1, 6) as $ignored) {
                    workTheSitemapQueue();
                    Date::setTestNow(now()->addSeconds(11));
                }

                $this->busy = false;
            }

            return new UrlChangeNotificationResultData(notifier: 'slow', urls: array_values($urls->all()), accepted: true);
        }
    };
    app()->instance('test.slow-notifier', $slowNotifier);
    app()->tag(['test.slow-notifier'], UrlChangeNotifier::TAG);

    $pages = collect(range(1, 5))->map(fn (): Page => savePageForSitemap($this->site));

    workTheSitemapQueue();
    $this->travel(2)->minutes();
    workTheSitemapQueue();

    expect($this->failures)->toBe([]);

    $xml = (string) get('https://example.com/sitemap.xml')->assertOk()->getContent();
    foreach ($pages as $page) {
        expect($xml)->toContain(sitemapAddressOf($page));
    }
});

it('lists a page saved while a long build of the sitemap was running', function (): void {
    // An import goes on while the sitemap is built, and the build is still running when the next one is due.
    $source = new class implements DiscoverableUrlSource
    {
        public ?Page $lastPage = null;

        public function discover(Site $site, Language $language, ?SiteDomain $domain = null): Collection
        {
            if (! $this->lastPage instanceof Page) {
                $this->lastPage = savePageForSitemap($site);
                workTheSitemapQueue();
                Date::setTestNow(now()->addSeconds(61));
                workTheSitemapQueue();
            }

            return collect();
        }
    };
    app()->instance('test.slow-source', $source);
    app()->tag(['test.slow-source'], 'capell-site-discovery:discoverable-url-sources');

    $firstPage = savePageForSitemap($this->site);
    workTheSitemapQueue();
    $this->travel(61)->seconds();
    workTheSitemapQueue();

    $lastPage = $source->lastPage;
    throw_unless($lastPage instanceof Page, RuntimeException::class, 'No page was saved during the build.');

    // The import is over: nothing else asks for the sitemap again.
    foreach (range(1, 3) as $ignored) {
        $this->travel(2)->minutes();
        workTheSitemapQueue();
    }

    expect($this->failures)->toBe([]);

    get('https://example.com/sitemap.xml')
        ->assertOk()
        ->assertSee(sitemapAddressOf($firstPage), escape: false)
        ->assertSee(sitemapAddressOf($lastPage), escape: false);
});
