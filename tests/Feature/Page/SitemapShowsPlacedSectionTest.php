<?php

declare(strict_types=1);

use Capell\Core\Enums\AssetComponentEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Frontend\Actions\AssertPublicHtmlContainsNoAuthoringSurfaceAction;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Canvas\LayoutCanvasDraftStore;
use Capell\SiteDiscovery\Support\Creator\SitemapPageCreator;
use Capell\SiteDiscovery\Tests\SiteDiscoveryLayoutBuilderTestCase;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\Concerns\TestingFrontend;
use Capell\Tests\Support\SectionInAssetsWidget;

use function Pest\Laravel\get;

uses(SiteDiscoveryLayoutBuilderTestCase::class, CreatesAdminUser::class, TestingFrontend::class);

it('shows a visitor the section an editor placed on the Sitemap page', function (AssetComponentEnum $design): void {
    // Bug caught: the page answered 500, because nothing told the theme how to draw a section.
    $languages = Language::factory()->count(1)->create();
    $site = Site::factory()->withTranslations($languages)->create();
    $page = resolve(SitemapPageCreator::class)->createSitemapPage($site, $languages);
    SectionInAssetsWidget::place($page->layout()->firstOrFail(), $languages->firstOrFail(), 'Opening hours');
    Widget::query()->where('key', 'assets')->sole()->forceFill(['component_item' => $design->value])->save();
    $url = $page->pageUrl;
    throw_unless($url instanceof PageUrl, RuntimeException::class, 'Expected the sitemap page to have a page URL.');

    $response = get($url->full_url)->assertOk()->assertSeeText('Opening hours');

    AssertPublicHtmlContainsNoAuthoringSurfaceAction::run($response->baseResponse);
})->with(AssetComponentEnum::cases());

it('keeps a section visitors may not see off the Sitemap page', function (Closure $attributes): void {
    // Bug caught: the theme drew every item a widget holds, so an unpublished section's title was public.
    $languages = Language::factory()->count(1)->create();
    $site = Site::factory()->withTranslations($languages)->create();
    $page = resolve(SitemapPageCreator::class)->createSitemapPage($site, $languages);
    SectionInAssetsWidget::place($page->layout()->firstOrFail(), $languages->firstOrFail(), 'Not for visitors', $attributes());
    $url = $page->pageUrl;
    throw_unless($url instanceof PageUrl, RuntimeException::class, 'Expected the sitemap page to have a page URL.');

    get($url->full_url)->assertOk()->assertDontSee('Not for visitors');
})->with([
    'expired' => [fn (): array => ['visible_until' => now()->subDay()]],
    'not published yet' => [fn (): array => ['visible_from' => now()->addDay()]],
    'deleted' => [fn (): array => ['deleted_at' => now()]],
    'another site' => [fn (): array => ['site_id' => Site::factory()->create()->id]],
]);

it('names the section on the canvas of the Sitemap page', function (): void {
    // Bug caught: the preview loaded the section without its words, so the canvas drew an empty card.
    $this->actingAsAdmin();
    $languages = Language::factory()->count(1)->create();
    $site = Site::factory()->language($languages->firstOrFail())->withTranslations($languages)->create(['theme_id' => Theme::factory()->create()->getKey()]);
    SiteDomain::query()->whereBelongsTo($site)->update(['default' => true]);
    $page = resolve(SitemapPageCreator::class)->createSitemapPage($site, $languages);
    $layout = $page->layout()->firstOrFail();
    SectionInAssetsWidget::place($layout, $languages->firstOrFail(), 'Opening hours');

    $drafts = resolve(LayoutCanvasDraftStore::class);
    $token = $drafts->newToken();
    $drafts->put($token, auth()->id() ?? 0, $page->id, $layout->id, $layout->refresh()->containers ?? [], [
        'items' => [[WidgetAsset::query()->sole()->only(['id', 'asset_id', 'asset_type', 'meta', 'order', 'occurrence', 'pageable_id', 'pageable_type'])]],
    ]);

    get(route('capell-layout-builder.canvas', ['token' => $token]))->assertOk()->assertSeeText('Opening hours');
});
