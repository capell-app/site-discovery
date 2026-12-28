<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\SiteDiscovery\Data\SitemapPageData;
use Capell\SiteDiscovery\Support\Sitemap\SitemapChainBuilder;
use Capell\SiteDiscovery\Tests\SiteDiscoveryTestCase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

uses(SiteDiscoveryTestCase::class);

it('serializes last modified dates with atom formatting', function (): void {
    $lastModified = CarbonImmutable::parse('2026-03-15 09:30:00', 'UTC');

    $data = new SitemapPageData(
        label: 'Example page',
        url: 'https://example.test/example-page',
        lastModified: $lastModified,
    );

    expect($data->lastModified)
        ->toBeInstanceOf(CarbonImmutable::class)
        ->and($data->toArray()['lastModified'])
        ->toBe($lastModified->toAtomString());
});

it('builds sitemap DTOs from prehydrated relations without queries', function (): void {
    $siteDomain = new SiteDomain([
        'scheme' => 'https',
        'domain' => 'example.test',
    ]);
    $pageUrl = new PageUrl([
        'url' => '/example-page',
        'site_id' => 1,
        'language_id' => 1,
    ]);
    $pageUrl->exists = true;
    $pageUrl->setRelation('siteDomain', $siteDomain);

    $page = new Page;
    $page->forceFill([
        'id' => 1,
        'name' => 'Example page',
    ]);
    $page->exists = true;
    $page->setRelation('translation', new Translation(['title' => 'Example page']));
    $page->setRelation('blueprint', new Blueprint);
    $page->setRelation('pageUrl', $pageUrl);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $data = SitemapPageData::fromPage($page);
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($data->label)->toBe('Example page')
        ->and($data->url)->toBe('https://example.test/example-page')
        ->and($queryCount)->toBe(0);
});

it('never lets an odd or blank page setting stop the sitemap', function (mixed $cacheTime, mixed $priority, string $expectedFrequency, float $expectedPriority): void {
    $pageUrl = new PageUrl(['url' => '/example-page', 'site_id' => 1, 'language_id' => 1]);
    $pageUrl->exists = true;
    $pageUrl->setRelation('siteDomain', new SiteDomain(['scheme' => 'https', 'domain' => 'example.test']));

    $page = new Page;
    $page->forceFill(['id' => 1, 'name' => 'Example page', 'meta' => ['cache_time' => $cacheTime, 'priority' => $priority]]);
    $page->exists = true;
    $page->setRelation('translation', new Translation(['title' => 'Example page']));
    $page->setRelation('blueprint', new Blueprint);
    $page->setRelation('pageUrl', $pageUrl);
    $page->setRelation('parent', null);

    foreach ([SitemapPageData::fromPage($page), SitemapChainBuilder::build($page)] as $data) {
        expect($data->changeFrequency)->toBe($expectedFrequency)
            ->and($data->priority)->toBe($expectedPriority);
    }
})->with([
    "the editor's text" => ['weekly', '0.8', 'weekly', 0.8],
    'numbers' => ['daily', 1, 'daily', 1.0],
    'nothing chosen' => [null, null, 'always', 0.5],
    'empty text' => ['', '', 'always', 0.5],
    'words and numbers in the wrong place' => [3600, 'high', 'always', 0.5],
    'lists' => [['weekly'], ['0.8'], 'always', 0.5],
    'on and off' => [true, false, 'always', 0.5],
]);

it('dates a page by its last edit, also when only its words changed', function (?string $pageEdited, ?string $wordsEdited, string $expected): void {
    $page = new Page;
    $page->forceFill(['id' => 1, 'name' => 'Example page', 'created_at' => '2026-01-01 09:00:00', 'updated_at' => $pageEdited]);
    $page->setRelation('translation', new Translation()->forceFill(['title' => 'Example page', 'updated_at' => $wordsEdited]));

    expect(SitemapPageData::resolveLastModified($page)->toDateString())->toBe($expected);
})->with([
    'the words' => ['2026-01-01 09:00:00', '2026-03-05 09:00:00', '2026-03-05'],
    'the page' => ['2026-04-06 09:00:00', '2026-03-05 09:00:00', '2026-04-06'],
    'neither' => [null, null, '2026-01-01'],
]);
