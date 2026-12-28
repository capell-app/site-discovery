<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\DiscoveryFoundation\Contracts\PublicUrlContributor;
use Capell\DiscoveryFoundation\Data\PublicUrlData;
use Capell\SiteDiscovery\Contracts\DiscoverableUrlSource;
use Capell\SiteDiscovery\Data\DiscoverableUrlData;
use Capell\SiteDiscovery\Support\Sitemap\XmlSitemapGenerator;
use Capell\SiteDiscovery\Tests\SiteDiscoveryTestCase;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(SiteDiscoveryTestCase::class);

beforeEach(function (): void {
    config([
        'capell.sitemap.disk' => 'local',
        'capell.sitemap.directory' => 'sitemaps_test_inc',
        'capell.sitemap.max_urls_per_file' => 50000,
        'capell.sitemap.xml_path' => '/sitemap.xml',
    ]);
    $storage = Storage::disk('local');
    $storage->deleteDirectory('sitemaps_test_inc');
    $storage->makeDirectory('sitemaps_test_inc');
});

afterEach(function (): void {
    Storage::disk('local')->deleteDirectory('sitemaps_test_inc');
});

// ---------------------------------------------------------------------------
// Incremental: first run always regenerates
// ---------------------------------------------------------------------------

it('incremental run always regenerates when no prior state exists', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    Page::factory()->site($site)->withTranslations()->create();

    $regenerated = null;
    (new XmlSitemapGenerator)->processIncremental(
        site: $site,
        end: function (int $total, string $filePath, bool $r) use (&$regenerated): void {
            $regenerated = $r;
        },
    );

    expect($regenerated)->toBeTrue();
});

// ---------------------------------------------------------------------------
// Incremental: second run with identical pages is skipped
// ---------------------------------------------------------------------------

it('incremental run skips domain when no pages changed since last run', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    Page::factory()->site($site)->withTranslations()->create();

    $generator = new XmlSitemapGenerator;

    // First run — builds baseline state
    $generator->processIncremental(site: $site);

    // Second run — nothing changed
    $regenerated = null;
    $generator->processIncremental(
        site: $site,
        end: function (int $total, string $filePath, bool $r) use (&$regenerated): void {
            $regenerated = $r;
        },
    );

    expect($regenerated)->toBeFalse();
});

// ---------------------------------------------------------------------------
// Incremental: regenerates when a page is added
// ---------------------------------------------------------------------------

it('incremental run regenerates when a new page is added', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    Page::factory()->site($site)->withTranslations()->create();

    $generator = new XmlSitemapGenerator;
    $generator->processIncremental(site: $site);

    // Add another page and clear the sitemap page cache so the new page is visible
    Page::factory()->site($site)->withTranslations()->create();
    Cache::flush();

    $regenerated = null;
    $generator->processIncremental(
        site: $site,
        end: function (int $total, string $filePath, bool $r) use (&$regenerated): void {
            $regenerated = $r;
        },
    );

    expect($regenerated)->toBeTrue();
});

// ---------------------------------------------------------------------------
// Incremental: regenerates when a page's lastmod changes
// ---------------------------------------------------------------------------

it('incremental run regenerates when a page lastmod changes', function (Closure $edited): void {
    $language = Language::factory()->create();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    $page = Page::factory()->site($site)->withTranslations()->create();

    $generator = new XmlSitemapGenerator;
    $generator->processIncremental(site: $site);

    // Bump a timestamp that contributes to sitemap lastmod while keeping the page published.
    expect($edited($page)->update(['updated_at' => now()->addDay()]))->toBe(1);
    Cache::flush();

    $regenerated = null;
    $generator->processIncremental(
        site: $site,
        end: function (int $total, string $filePath, bool $r) use (&$regenerated): void {
            $regenerated = $r;
        },
    );

    expect($regenerated)->toBeTrue();
})->with([
    'the page' => static fn (Page $page): Builder => DB::table('pages')->where('id', $page->getKey()),
    'its words' => static fn (Page $page): Builder => DB::table('translations')
        ->where('translatable_type', $page->getMorphClass())
        ->where('translatable_id', $page->getKey()),
]);

// ---------------------------------------------------------------------------
// Incremental: end callback receives correct total and file path
// ---------------------------------------------------------------------------

it('incremental end callback receives total URL count and file path', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    Page::factory()->count(3)->site($site)->withTranslations()->create();

    $endTotal = null;
    $endPath = null;

    (new XmlSitemapGenerator)->processIncremental(
        site: $site,
        end: function (int $total, string $filePath, bool $r) use (&$endTotal, &$endPath): void {
            $endTotal = $total;
            $endPath = $filePath;
        },
    );

    expect($endTotal)->toBe(3)
        ->and($endPath)->toEndWith('.xml');
});

// ---------------------------------------------------------------------------
// Incremental: state file is saved on first run and used on second
// ---------------------------------------------------------------------------

it('state file is written after incremental run and cleaned up by delete()', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    Page::factory()->site($site)->withTranslations()->create();

    $generator = new XmlSitemapGenerator;
    $generator->processIncremental(site: $site);

    $domain = $site->siteDomains->first();
    $stateFile = 'sitemaps_test_inc/.state/' . $domain->getDomainKey() . '.json';
    expect(Storage::disk('local')->exists($stateFile))->toBeTrue();

    // delete() must remove state alongside the XML
    $generator->delete($site);
    expect(Storage::disk('local')->exists($stateFile))->toBeFalse();
});

// ---------------------------------------------------------------------------
// Full generate() saves state for subsequent incremental runs
// ---------------------------------------------------------------------------

it('full generate() saves a state baseline so the next incremental run can skip', function (): void {
    $language = Language::factory()->create();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    Page::factory()->site($site)->withTranslations()->create();

    $generator = new XmlSitemapGenerator;
    $generator->generate($site);

    $regenerated = null;
    $generator->processIncremental(
        site: $site,
        end: function (int $total, string $filePath, bool $r) use (&$regenerated): void {
            $regenerated = $r;
        },
    );

    expect($regenerated)->toBeFalse();
});

// ---------------------------------------------------------------------------
// Sitemap index: single file when at or below the limit
// ---------------------------------------------------------------------------

it('writes a single urlset file when URLs do not exceed max_urls_per_file', function (): void {
    config(['capell.sitemap.max_urls_per_file' => 100]);

    $language = Language::factory()->create();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    Page::factory()->count(3)->site($site)->withTranslations()->create();

    (new XmlSitemapGenerator)->generate($site);

    $domain = $site->siteDomains->first();
    $storage = Storage::disk('local');
    $mainFile = 'sitemaps_test_inc/' . $domain->getDomainKey() . '.xml';

    expect($storage->exists($mainFile))->toBeTrue();

    $xml = $storage->get($mainFile);
    expect($xml)->toContain('<urlset')
        ->and($xml)->not()->toContain('<sitemapindex');

    // No chunk files
    $chunkFiles = collect($storage->files('sitemaps_test_inc'))
        ->filter(fn (string $f): bool => (bool) preg_match('/-p\d+\.xml$/', basename($f)));
    expect($chunkFiles)->toBeEmpty();
});

// ---------------------------------------------------------------------------
// Sitemap index: splits into chunks + index when limit is exceeded
// ---------------------------------------------------------------------------

it('writes chunk files and a sitemapindex when URLs exceed max_urls_per_file', function (): void {
    config(['capell.sitemap.max_urls_per_file' => 2]);

    $language = Language::factory()->create();
    $siteDomain = SiteDomain::factory()->state([
        'domain' => 'example.com',
        'language_id' => $language->id,
        'scheme' => 'https',
        'path' => null,
    ])->create();
    $site = $siteDomain->site;
    $pageType = Blueprint::factory()->page()->create(['meta' => ['listable' => true, 'sitemap' => true]]);
    Page::factory()->count(5)->site($site)->type($pageType)->withTranslations()->create();

    (new XmlSitemapGenerator)->generate($site);

    $storage = Storage::disk('local');
    $domainKey = $siteDomain->getDomainKey();

    // Main file must be a sitemapindex
    $mainFile = 'sitemaps_test_inc/' . $domainKey . '.xml';
    expect($storage->exists($mainFile))->toBeTrue();
    $indexXml = $storage->get($mainFile);
    expect($indexXml)->toContain('<sitemapindex')
        ->and($indexXml)->not()->toContain('<urlset');

    // Expect 3 chunks: pages 1–2, 3–4, 5
    $chunkFiles = collect($storage->files('sitemaps_test_inc'))
        ->filter(fn (string $f): bool => str_starts_with(basename($f), $domainKey . '-p') && str_ends_with($f, '.xml'));
    expect($chunkFiles)->toHaveCount(3);

    // Each chunk is a valid urlset
    foreach ($chunkFiles as $chunkFile) {
        $chunkXml = $storage->get($chunkFile);
        expect($chunkXml)->toContain('<urlset')
            ->and($chunkXml)->not()->toContain('<sitemapindex');
    }
});

it('sitemapindex <loc> entries use the configured xml_path and ?p=N query parameter', function (): void {
    config([
        'capell.sitemap.max_urls_per_file' => 2,
        'capell.sitemap.xml_path' => '/sitemap.xml',
    ]);

    $language = Language::factory()->create();
    $siteDomain = SiteDomain::factory()->state([
        'domain' => 'example.com',
        'language_id' => $language->id,
        'scheme' => 'https',
        'path' => null,
    ])->create();
    $site = $siteDomain->site;
    $pageType = Blueprint::factory()->page()->create(['meta' => ['listable' => true, 'sitemap' => true]]);
    Page::factory()->count(3)->site($site)->type($pageType)->withTranslations()->create();

    (new XmlSitemapGenerator)->generate($site);

    $mainXml = Storage::disk('local')->get('sitemaps_test_inc/' . $siteDomain->getDomainKey() . '.xml');

    expect($mainXml)
        ->toContain('https://example.com/sitemap.xml?p=1')
        ->toContain('https://example.com/sitemap.xml?p=2');
});

// ---------------------------------------------------------------------------
// delete() removes chunk files alongside the main file
// ---------------------------------------------------------------------------

it('delete() removes all chunk files for a domain', function (): void {
    config(['capell.sitemap.max_urls_per_file' => 1]);

    $language = Language::factory()->create();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    Page::factory()->count(3)->site($site)->withTranslations()->create();

    $generator = new XmlSitemapGenerator;
    $generator->generate($site);

    $domain = $site->siteDomains->first();
    $domainKey = $domain->getDomainKey();
    $storage = Storage::disk('local');

    $filesBefore = collect($storage->files('sitemaps_test_inc'))
        ->filter(fn (string $f): bool => str_starts_with(basename($f), $domainKey) && str_ends_with($f, '.xml'));
    expect($filesBefore->count())->toBeGreaterThan(1);

    $generator->delete($site);

    $filesAfter = collect($storage->files('sitemaps_test_inc'))
        ->filter(fn (string $f): bool => str_starts_with(basename($f), $domainKey) && str_ends_with($f, '.xml'));
    expect($filesAfter)->toBeEmpty();
});

it('writes contributed URLs only to the matching domain sitemap', function (): void {
    $language = Language::factory()->create();
    $primaryDomain = SiteDomain::factory()->state([
        'domain' => 'example.com',
        'language_id' => $language->id,
        'scheme' => 'https',
        'path' => null,
    ])->create();
    $site = $primaryDomain->site;
    $secondaryDomain = SiteDomain::factory()
        ->for($site)
        ->state([
            'domain' => 'secondary.example.com',
            'language_id' => $language->id,
            'scheme' => 'https',
            'path' => null,
        ])
        ->create();

    app()->instance('site-discovery-sitemap-test-source', new readonly class($site, $language) implements PublicUrlContributor
    {
        public function __construct(
            private Site $site,
            private Language $language,
        ) {}

        /**
         * @return Collection<int, PublicUrlData>
         */
        public function publicUrls(): Collection
        {
            return collect([
                new PublicUrlData(
                    canonicalUrl: 'https://example.com/contributed',
                    sourcePackage: 'capell-app/test',
                    site: $this->site,
                    language: $this->language,
                ),
                new PublicUrlData(
                    canonicalUrl: 'https://secondary.example.com/contributed',
                    sourcePackage: 'capell-app/test',
                    site: $this->site,
                    language: $this->language,
                ),
                new PublicUrlData(
                    canonicalUrl: 'https://wrong.example.com/contributed',
                    sourcePackage: 'capell-app/test',
                    site: $this->site,
                    language: $this->language,
                ),
            ]);
        }
    });
    app()->tag(['site-discovery-sitemap-test-source'], PublicUrlContributor::TAG);

    (new XmlSitemapGenerator)->process($site);

    $storage = Storage::disk('local');
    $primaryXml = $storage->get('sitemaps_test_inc/' . $primaryDomain->getDomainKey() . '.xml');
    $secondaryXml = $storage->get('sitemaps_test_inc/' . $secondaryDomain->getDomainKey() . '.xml');

    expect($primaryXml)
        ->toContain('https://example.com/contributed')
        ->not()->toContain('https://secondary.example.com/contributed')
        ->not()->toContain('https://wrong.example.com/contributed')
        ->and($secondaryXml)
        ->toContain('https://secondary.example.com/contributed')
        ->not()->toContain('https://example.com/contributed')
        ->not()->toContain('https://wrong.example.com/contributed');
});

it('keeps legacy discoverable URL sources in generated sitemaps', function (): void {
    $language = Language::factory()->create();
    $siteDomain = SiteDomain::factory()->state([
        'domain' => 'example.com',
        'language_id' => $language->id,
        'scheme' => 'https',
        'path' => null,
    ])->create();

    app()->instance('site-discovery-legacy-sitemap-test-source', new class implements DiscoverableUrlSource
    {
        /**
         * @return Collection<int, DiscoverableUrlData>
         */
        public function discover(Site $site, Language $language, ?SiteDomain $domain = null): Collection
        {
            return collect([
                new DiscoverableUrlData(loc: 'https://example.com/legacy-contributed'),
            ]);
        }
    });
    app()->tag(['site-discovery-legacy-sitemap-test-source'], 'capell-site-discovery:discoverable-url-sources');

    (new XmlSitemapGenerator)->process($siteDomain->site);

    $xml = Storage::disk('local')->get('sitemaps_test_inc/' . $siteDomain->getDomainKey() . '.xml');

    expect($xml)->toContain('https://example.com/legacy-contributed');
});
