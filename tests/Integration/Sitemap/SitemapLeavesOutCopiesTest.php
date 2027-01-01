<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\SiteDiscovery\Actions\BuildPublicSitemapTreeAction;
use Capell\SiteDiscovery\Actions\BuildPublicUrlRepairQueueAction;
use Capell\SiteDiscovery\Data\PublicUrlRepairItemData;
use Capell\SiteDiscovery\Data\SitemapPageData;
use Capell\SiteDiscovery\Enums\PublicUrlOutput;
use Capell\SiteDiscovery\Support\Sitemap\XmlSitemapGenerator;
use Capell\SiteDiscovery\Tests\SiteDiscoveryTestCase;
use Illuminate\Support\Facades\Storage;

uses(SiteDiscoveryTestCase::class);

beforeEach(function (): void {
    Storage::fake('local');
    config(['capell.sitemap.disk' => 'local', 'capell.sitemap.directory' => 'sitemaps_test']);
    $language = Language::factory()->createOne();
    $this->site = Site::factory()->language($language)->withTranslations($language)->createOne();
    $this->makePage = fn (string $title, array $with = [], ?Page $parent = null): Page => Page::factory()->site($this->site)
        ->withTranslations($language, ['title' => $title], str($title)->slug()->toString())
        ->when($parent instanceof Page, fn ($factory) => $factory->parent($parent))
        ->published()
        ->createOne($with);
    $this->address = static fn (Page $page): string => (string) $page->pageUrls()->with('siteDomain')->firstOrFail()->full_url;
    $this->choice = static fn (Page $main): array => ['canonical_pageable_type' => $main->getMorphClass(), 'canonical_pageable_id' => $main->id];
    $this->listed = function (): array {
        (new XmlSitemapGenerator)->generate($this->site->refresh());
        $xml = implode('', array_map(static fn (string $path): string => (string) Storage::disk('local')->get($path), Storage::disk('local')->allFiles('sitemaps_test')));
        preg_match_all('#<url>\s*<loc>([^<]+)</loc>#', $xml, $matches);

        return array_values(array_unique($matches[1]));
    };
});

it('lists the main page only, and the pages below a copy', function (): void {
    $main = ($this->makePage)('Main page');
    $copy = ($this->makePage)('Copy page', ['meta' => ($this->choice)($main)]);
    $below = ($this->makePage)('Below the copy', [], $copy);

    expect(($this->listed)())->toContain(($this->address)($main), ($this->address)($below))->not->toContain(($this->address)($copy));

    $domain = $this->site->siteDomains()->with('language')->firstOrFail();
    $tree = BuildPublicSitemapTreeAction::run($this->site, $domain, $domain->language);

    expect($tree->map(fn (SitemapPageData $page): string => $page->url)->all())
        ->toContain(($this->address)($main), ($this->address)($below))->not->toContain(($this->address)($copy));

    // Nobody is asked to repair a page that is left out on purpose.
    $toRepair = collect(BuildPublicUrlRepairQueueAction::run()->items)
        ->filter(fn (PublicUrlRepairItemData $item): bool => $item->affects(PublicUrlOutput::Sitemap))
        ->map(fn (PublicUrlRepairItemData $item): string => $item->row->canonicalUrl)
        ->all();

    expect($toRepair)->not->toContain(($this->address)($copy));
});

it('lists a copy again when its main page cannot stand for it', function (string $state): void {
    $main = ($this->makePage)('Main page');
    $copy = ($this->makePage)('Copy page', ['meta' => ($this->choice)($main)]);

    expect(($this->listed)())->not->toContain(($this->address)($copy));

    match ($state) {
        'draft' => $main->update(['visible_from' => now()->addYears(100)]),
        'ended' => $main->update(['visible_until' => now()->subDay()]),
        'deleted' => $main->delete(),
        'names another page' => $main->update(['meta' => ($this->choice)(($this->makePage)('Third page'))]),
        default => $main->update(['meta' => ['canonical_url' => 'https://elsewhere.example/main']]),
    };

    expect(($this->listed)())->toContain(($this->address)($copy));
})->with(['draft', 'ended', 'deleted', 'names another page', 'names another address']);
