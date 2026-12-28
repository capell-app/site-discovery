<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\SiteDiscovery\Data\SitemapPageData;
use Capell\SiteDiscovery\Support\Sitemap\SitemapChainBuilder;
use Capell\SiteDiscovery\Tests\SiteDiscoveryTestCase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

uses(SiteDiscoveryTestCase::class);

/**
 * @return Collection<int, SitemapPageData>
 */
function sitemapChainChildren(SitemapPageData $page): Collection
{
    throw_unless($page->children instanceof Collection, RuntimeException::class, 'Expected sitemap page data to have children.');

    return $page->children;
}

function sitemapChainLastModified(SitemapPageData $page): CarbonImmutable
{
    throw_unless($page->lastModified instanceof CarbonImmutable, RuntimeException::class, 'Expected sitemap page data to have a last modified timestamp.');

    return $page->lastModified;
}

function sitemapChainFirstChild(SitemapPageData $page): SitemapPageData
{
    $child = sitemapChainChildren($page)->first();

    throw_unless($child instanceof SitemapPageData, RuntimeException::class, 'Expected sitemap page data to have a child.');

    return $child;
}

/** The factories give a page and its words dates of their own; put both on one known day. */
function sitemapChainEditedOn(Page $page, string $date): Page
{
    $dates = ['created_at' => $date, 'updated_at' => $date];
    $page->newQuery()->whereKey($page->getKey())->toBase()->update([...$dates, 'visible_from' => $date]);
    $page->translations()->toBase()->update($dates);

    return $page->refresh()->load(['translation', 'pageUrl', 'parent.translation', 'parent.pageUrl']);
}

it('builds a single node without ancestors', function (): void {
    $page = Page::factory()
        ->published()
        ->withTranslations()
        ->create([
            'parent_id' => null,
            'meta' => [
                'cache_time' => 'daily',
                'priority' => 0.8,
            ],
        ]);

    $page->refresh();
    $page->load(['translation', 'pageUrl']);

    /** @var Collection<int, SitemapPageData> $children */
    $children = new Collection([
        new SitemapPageData(label: 'Child 1', url: '/child-1'),
        new SitemapPageData(label: 'Child 2', url: '/child-2'),
    ]);

    $result = SitemapChainBuilder::build($page, $children);

    expect($result)->toBeInstanceOf(SitemapPageData::class)
        ->pageId->toBe($page->id)
        ->label->toBe($page->translation->label)
        ->url->toBe($page->pageUrl->full_url)
        ->changeFrequency->toBe('daily')
        ->priority->toBe(0.8)
        ->editUrl->toBeNull()
        ->children->toHaveCount(2)
        ->and($result->lastModified)->not->toBeNull();
});

it('builds a chain with a single ancestor', function (): void {
    $parent = Page::factory()
        ->published()
        ->withTranslations()
        ->create([
            'parent_id' => null,
            'name' => 'Parent Page',
        ]);

    $parent->refresh();
    $parent->load(['translation', 'pageUrl']);

    $child = Page::factory()
        ->published()
        ->parent($parent)
        ->withTranslations()
        ->create(['name' => 'Child Page']);

    $child->refresh();
    $child->load(['translation', 'pageUrl', 'parent.translation', 'parent.pageUrl']);

    /** @var Collection<int, SitemapPageData> $grandchildren */
    $grandchildren = new Collection([
        new SitemapPageData(label: 'Grandchild 1', url: '/grandchild-1'),
    ]);

    $result = SitemapChainBuilder::build($child, $grandchildren);

    expect($result)->toBeInstanceOf(SitemapPageData::class)
        ->pageId->toBe($parent->id)
        ->label->toBe($parent->translation->label)
        ->url->toBe($parent->pageUrl->full_url)
        ->children->toHaveCount(1);

    $firstChild = sitemapChainFirstChild($result);

    expect($firstChild)->toBeInstanceOf(SitemapPageData::class)
        ->pageId->toBe($child->id)
        ->label->toBe($child->translation->label)
        ->url->toBe($child->pageUrl->full_url)
        ->children->toHaveCount(1);

    $grandchild = sitemapChainFirstChild($firstChild);

    expect($grandchild)->toBeInstanceOf(SitemapPageData::class)
        ->label->toBe('Grandchild 1')
        ->url->toBe('/grandchild-1');
});

it('builds a chain with multiple ancestors', function (): void {
    $grandparent = Page::factory()
        ->published()
        ->withTranslations()
        ->create([
            'parent_id' => null,
            'name' => 'Grandparent Page',
        ]);

    $grandparent->refresh();
    $grandparent->load(['translation', 'pageUrl']);

    $parent = Page::factory()
        ->published()
        ->parent($grandparent)
        ->withTranslations()
        ->create(['name' => 'Parent Page']);

    $parent->refresh();
    $parent->load(['translation', 'pageUrl', 'parent']);

    $child = Page::factory()
        ->published()
        ->parent($parent)
        ->withTranslations()
        ->create(['name' => 'Child Page']);

    $child->refresh();
    $child->load(['translation', 'pageUrl', 'parent.translation', 'parent.pageUrl', 'parent.parent.translation', 'parent.parent.pageUrl']);

    /** @var Collection<int, SitemapPageData> $children */
    $children = new Collection([
        new SitemapPageData(label: 'Leaf Item', url: '/leaf'),
    ]);

    $result = SitemapChainBuilder::build($child, $children);

    expect($result)->toBeInstanceOf(SitemapPageData::class)
        ->pageId->toBe($grandparent->id)
        ->label->toBe($grandparent->translation->label)
        ->children->toHaveCount(1);

    $firstChild = sitemapChainFirstChild($result);

    expect($firstChild)->toBeInstanceOf(SitemapPageData::class)
        ->pageId->toBe($parent->id)
        ->label->toBe($parent->translation->label)
        ->children->toHaveCount(1);

    $secondChild = sitemapChainFirstChild($firstChild);

    expect($secondChild)->toBeInstanceOf(SitemapPageData::class)
        ->pageId->toBe($child->id)
        ->label->toBe($child->translation->label)
        ->children->toHaveCount(1);

    $leaf = sitemapChainFirstChild($secondChild);

    expect($leaf)->toBeInstanceOf(SitemapPageData::class)
        ->label->toBe('Leaf Item')
        ->url->toBe('/leaf');
});

it('uses default values when meta is not set', function (): void {
    $page = Page::factory()
        ->published()
        ->withTranslations()
        ->create([
            'parent_id' => null,
            'meta' => [],
        ]);

    $page->refresh();
    $page->load(['translation', 'pageUrl']);

    $result = SitemapChainBuilder::build($page);

    expect($result)->changeFrequency->toBe('always')
        ->priority->toBe(0.5);
});

it('dates a page by the last edit of the page or its words, not by when the sitemap is built', function (string $edited): void {
    $page = sitemapChainEditedOn(Page::factory()->published()->withTranslations()->create(['parent_id' => null]), '2026-03-01 09:00:00');

    $this->travelTo('2027-03-05 09:00:00');
    $edited === 'page' ? $page->update(['name' => 'Renamed page']) : $page->translations()->sole()->update(['title' => 'Reworded page']);

    $this->travelTo('2027-04-01 09:00:00');
    $page->refresh()->load(['translation', 'pageUrl']);

    expect(sitemapChainLastModified(SitemapChainBuilder::build($page))->toDateString())->toBe('2027-03-05');
})->with(['page', 'words']);

it('keeps the date of a page and its parent when they are saved without a change', function (): void {
    $parent = sitemapChainEditedOn(Page::factory()->published()->withTranslations()->create(['parent_id' => null]), '2026-03-01 09:00:00');
    $page = sitemapChainEditedOn(Page::factory()->published()->withTranslations()->create(['parent_id' => $parent->id]), '2026-03-02 09:00:00');

    $this->travelTo('2027-04-01 09:00:00');
    foreach ([$parent, $page] as $saved) {
        $saved->save();
        $saved->translations()->sole()->save();
    }

    $result = SitemapChainBuilder::build($page->refresh()->load(['translation', 'pageUrl', 'parent.translation', 'parent.pageUrl']));

    expect(sitemapChainLastModified($result)->toDateString())->toBe('2026-03-01')
        ->and(sitemapChainLastModified(sitemapChainFirstChild($result))->toDateString())->toBe('2026-03-02');
});

it('preserves meta values through ancestor chain', function (): void {
    $parent = Page::factory()
        ->published()
        ->withTranslations()
        ->create([
            'parent_id' => null,
            'meta' => [
                'cache_time' => 'weekly',
                'priority' => 0.9,
            ],
        ]);

    $parent->refresh();
    $parent->load(['translation', 'pageUrl']);

    $child = Page::factory()
        ->published()
        ->parent($parent)
        ->withTranslations()
        ->create([
            'meta' => [
                'cache_time' => 'hourly',
                'priority' => 0.7,
            ],
        ]);

    $child->refresh();
    $child->load(['translation', 'pageUrl', 'parent.translation', 'parent.pageUrl']);

    $result = SitemapChainBuilder::build($child);

    expect($result)->changeFrequency->toBe('weekly')
        ->priority->toBe(0.9);

    $firstChild = sitemapChainFirstChild($result);

    expect($firstChild)->changeFrequency->toBe('hourly')
        ->priority->toBe(0.7);
});

it('handles empty children array', function (): void {
    $page = Page::factory()
        ->published()
        ->withTranslations()
        ->create(['parent_id' => null]);

    $page->refresh();
    $page->load(['translation', 'pageUrl']);

    $result = SitemapChainBuilder::build($page);

    expect($result->children)->toBeNull();
});

it('hangs the children from the nearest page that has a url when the starting page has none', function (): void {
    $parent = Page::factory()->published()->withTranslations()->create(['parent_id' => null, 'name' => 'Parent Page']);
    $child = Page::factory()->published()->parent($parent)->withTranslations()->create(['name' => 'Child Page']);
    $child->pageUrls()->delete();
    $child->refresh();

    /** @var Collection<int, SitemapPageData> $children */
    $children = new Collection([new SitemapPageData(label: 'Grandchild', url: '/grandchild')]);

    $nodes = SitemapChainBuilder::buildFromNearestPageWithUrl($child, $children);

    $top = $nodes->first();

    expect($nodes)->toHaveCount(1)
        ->and($top)->toBeInstanceOf(SitemapPageData::class)
        ->and($top?->pageId)->toBe($parent->id);

    throw_unless($top instanceof SitemapPageData, RuntimeException::class, 'Expected a sitemap node.');

    expect(sitemapChainFirstChild($top)->url)->toBe('/grandchild');
});

it('returns the children flat when no page in the chain has a url', function (): void {
    $page = Page::factory()->published()->withTranslations()->create(['parent_id' => null]);
    $page->pageUrls()->delete();
    $page->refresh();

    /** @var Collection<int, SitemapPageData> $children */
    $children = new Collection([new SitemapPageData(label: 'Only child', url: '/only-child')]);

    expect(SitemapChainBuilder::buildFromNearestPageWithUrl($page, $children)->pluck('url')->all())->toBe(['/only-child']);
});
