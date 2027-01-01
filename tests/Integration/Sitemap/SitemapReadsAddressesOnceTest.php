<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\DiscoveryFoundation\Contracts\PublicUrlContributor;
use Capell\DiscoveryFoundation\Data\PublicUrlData;
use Capell\SiteDiscovery\Support\Sitemap\XmlSitemapGenerator;
use Capell\SiteDiscovery\Tests\SiteDiscoveryTestCase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

uses(SiteDiscoveryTestCase::class);

it('asks the packages for their addresses once for a site with several domains', function (): void {
    Storage::fake('local');

    $languages = Language::factory()->count(3)->create();
    $site = Site::factory()->language($languages[0])->create();

    foreach ($languages as $number => $language) {
        SiteDomain::factory()->create([
            'site_id' => $site->id,
            'language_id' => $language->id,
            'domain' => 'part-' . $number . '.example.test',
            'scheme' => 'https',
            'path' => null,
        ]);
    }

    $source = new class($site, $languages) implements PublicUrlContributor
    {
        public int $readings = 0;

        /** @param Collection<int, Language> $languages */
        public function __construct(private readonly Site $site, private readonly Collection $languages) {}

        /** @return Collection<int, PublicUrlData> */
        public function publicUrls(): Collection
        {
            $this->readings++;

            return $this->languages->toBase()->map(fn (Language $language, int $number): PublicUrlData => new PublicUrlData(
                canonicalUrl: 'https://part-' . $number . '.example.test/contributed',
                sourcePackage: 'capell-app/test',
                site: $this->site,
                language: $language,
            ));
        }
    };
    app()->instance('sitemap-reads-once-source', $source);
    app()->tag(['sitemap-reads-once-source'], PublicUrlContributor::TAG);

    $generator = resolve(XmlSitemapGenerator::class);
    $generator->process($site);

    expect($source->readings)->toBe(1);

    foreach ($site->siteDomains()->get() as $domain) {
        $directory = config()->string('capell.sitemap.directory');

        expect(Storage::disk('local')->get($directory . '/' . $domain->getDomainKey() . '.xml'))
            ->toContain('https://' . $domain->domain . '/contributed');
    }

    // The next build reads them afresh.
    $generator->process($site);

    expect($source->readings)->toBeGreaterThan(1);
});
