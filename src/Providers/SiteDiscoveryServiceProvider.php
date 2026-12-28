<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Providers;

use Capell\Admin\Contracts\AdminTools\AdminToolItem;
use Capell\Admin\Contracts\Extenders\ResourceHeaderActionExtender;
use Capell\Admin\Contracts\Extenders\SiteHeaderActionExtender;
use Capell\Admin\Contracts\Extenders\SiteRecordActionExtender;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Actions\RegisterBlazeOptimizedViewsAction;
use Capell\Core\Data\RenderableDefinitionData;
use Capell\Core\Enums\BlueprintSubjectEnum;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Enums\RenderableTypeEnum;
use Capell\Core\Events\CapellInstalled;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Events\PageDeleted;
use Capell\Core\Events\PageSaved;
use Capell\Core\Events\SiteCreated;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\Packages\RouteGroupIsolation;
use Capell\Core\Support\PublicRead\PublicReadWithdrawalSteps;
use Capell\Core\Support\Renderables\RenderableRegistry;
use Capell\SiteDiscovery\Bridges\HtmlCache\ShareSitemapWithAnonymousSessions;
use Capell\SiteDiscovery\Console\Commands\XmlSitemapCommand;
use Capell\SiteDiscovery\Contracts\DiscoveryOutputSource;
use Capell\SiteDiscovery\Contracts\UrlChangeNotifier;
use Capell\SiteDiscovery\Filament\Extenders\Page\SitemapResourceHeaderActionExtender;
use Capell\SiteDiscovery\Filament\Extenders\Site\SitemapSiteHeaderActionExtender;
use Capell\SiteDiscovery\Filament\Extenders\Site\SitemapSiteRecordActionExtender;
use Capell\SiteDiscovery\Filament\Pages\PublicUrlRegistryPage;
use Capell\SiteDiscovery\Listeners\Sitemap\EnsureSitemapPagesAfterCapellInstalled;
use Capell\SiteDiscovery\Listeners\Sitemap\ForgetSitemapPageListOnPageChange;
use Capell\SiteDiscovery\Listeners\Sitemap\RegenerateSitemapsOnPageDeleted;
use Capell\SiteDiscovery\Listeners\Sitemap\RegenerateSitemapsOnPageSaved;
use Capell\SiteDiscovery\Listeners\Sitemap\RegenerateSitemapsOnSiteCreated;
use Capell\SiteDiscovery\Listeners\Sitemap\RegenerateSitemapsOnSiteDomainCreated;
use Capell\SiteDiscovery\Livewire\Page\Sitemap as SitemapLivewireComponent;
use Capell\SiteDiscovery\Livewire\Tools\SitemapTool;
use Capell\SiteDiscovery\Support\AdminTools\SitemapAdminTool;
use Capell\SiteDiscovery\Support\Creator\SitemapPageCreator;
use Capell\SiteDiscovery\Support\DiscoveryOutputRegistry;
use Capell\SiteDiscovery\Support\IndexNow\IndexNowUrlChangeNotifier;
use Capell\SiteDiscovery\Support\Interceptors\SitemapPageTypeInterceptor;
use Capell\SiteDiscovery\Support\Sitemap\Pages\PagesSitemap;
use Capell\SiteDiscovery\Support\Sitemap\SitemapPageRegistry;
use Capell\SiteDiscovery\Support\Sitemap\SitemapPageType;
use Capell\SiteDiscovery\Support\Sitemap\SitemapPublicReadWithdrawalStep;
use Capell\SiteDiscovery\Support\Sitemap\SitemapThrottle;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\View\Factory;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;
use Illuminate\Support\Collection;
use Illuminate\View\FileViewFinder;
use Livewire\Livewire;
use Override;
use Spatie\LaravelPackageTools\Package;

final class SiteDiscoveryServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'capell-site-discovery';

    public static string $packageName = 'capell-app/site-discovery';

    public static PackageTypeEnum $type = PackageTypeEnum::Plugin;

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile()
            ->hasViews(self::$name)
            ->hasTranslations()
            ->hasCommands([
                XmlSitemapCommand::class,
            ]);
    }

    #[Override]
    protected function bootPackage(): self
    {
        $events = $this->app->make(Dispatcher::class);
        $listeners = $events->getRawListeners()[CapellInstalled::class] ?? [];
        if (! is_array($listeners) || ! in_array(EnsureSitemapPagesAfterCapellInstalled::class, $listeners, true)) {
            $events->listen(CapellInstalled::class, EnsureSitemapPagesAfterCapellInstalled::class);
        }

        return $this;
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', self::$name);
        ShareSitemapWithAnonymousSessions::register($this->app);

        $this
            ->registerRoutes()
            ->registerBlazeComponents()
            ->registerAdminExtenders()
            ->registerAdminPages()
            ->registerPageRenderables()
            ->registerPackageLivewireComponents()
            ->registerSitemapPageType()
            ->registerSitemapDefaultPage()
            ->registerSitemapRegistry()
            ->registerDiscoveryOutputRegistry()
            ->registerUrlChangeNotifiers()
            ->registerSitemapEventListeners()
            ->registerIncrementalSitemapSchedule()
            ->registerFrontendViews();
    }

    #[Override]
    protected function bootPackageViews(): self
    {
        if (! $this->isPackageInstalled()) {
            parent::bootPackageViews();
        }

        return $this;
    }

    private function registerRoutes(): self
    {
        SitemapThrottle::register();

        RouteGroupIsolation::run($this->app->make(Router::class), function (): void {
            $this->loadRoutesFrom(__DIR__ . '/../../routes/web.php');
        });

        return $this;
    }

    private function registerBlazeComponents(): self
    {
        RegisterBlazeOptimizedViewsAction::run(__DIR__ . '/../../resources/views/components/pages');

        return $this;
    }

    private function registerAdminExtenders(): self
    {
        $this->app->tag([
            SitemapSiteHeaderActionExtender::class,
        ], SiteHeaderActionExtender::TAG);

        $this->app->tag([
            SitemapResourceHeaderActionExtender::class,
        ], ResourceHeaderActionExtender::TAG);

        $this->app->tag([
            SitemapSiteRecordActionExtender::class,
        ], SiteRecordActionExtender::TAG);

        $this->app->tag([
            SitemapAdminTool::class,
        ], AdminToolItem::TAG);

        return $this;
    }

    private function registerAdminPages(): self
    {
        if (class_exists(CapellAdmin::class)) {
            CapellAdmin::registerExtensionPage(self::$packageName, PublicUrlRegistryPage::class);
        }

        return $this;
    }

    private function registerPackageLivewireComponents(): self
    {
        Livewire::component(SitemapPageType::ComponentView, SitemapLivewireComponent::class);
        Livewire::component('capell-site-discovery.tools.sitemap-tool', SitemapTool::class);

        return $this;
    }

    private function registerPageRenderables(): self
    {
        resolve(RenderableRegistry::class)->register(new RenderableDefinitionData(
            key: SitemapPageType::ComponentView,
            type: RenderableTypeEnum::Page,
            livewire: SitemapPageType::ComponentView,
        ));

        return $this;
    }

    private function registerSitemapPageType(): self
    {
        /** @var class-string<Blueprint> $typeModel */
        $typeModel = Blueprint::class;

        CapellCore::registerModelInterceptor(
            $typeModel,
            interceptorClass: SitemapPageTypeInterceptor::class,
            key: [
                'key' => SitemapPageType::Key,
                'type' => BlueprintSubjectEnum::Page,
            ],
        );

        return $this;
    }

    private function registerSitemapDefaultPage(): self
    {
        CapellCore::addDefaultPage(
            'sitemap',
            __('capell-site-discovery::generic.sitemap'),
            function (Site $site, ?Collection $languages = null): void {
                resolve(SitemapPageCreator::class)->createSitemapPage($site, $languages);
            },
        );

        return $this;
    }

    private function registerSitemapRegistry(): self
    {
        $this->app->singleton(SitemapPageRegistry::class);

        /** @var SitemapPageRegistry $registry */
        $registry = $this->app->make(SitemapPageRegistry::class);
        $registry->register('default', PagesSitemap::class);

        return $this;
    }

    private function registerDiscoveryOutputRegistry(): self
    {
        $this->app->singleton(DiscoveryOutputRegistry::class);

        /** @var DiscoveryOutputRegistry $registry */
        $registry = $this->app->make(DiscoveryOutputRegistry::class);

        foreach ($this->app->tagged('capell-site-discovery:discovery-output-sources') as $source) {
            if ($source instanceof DiscoveryOutputSource) {
                $registry->register($source);
            }
        }

        return $this;
    }

    private function registerUrlChangeNotifiers(): self
    {
        if (config('capell-site-discovery.indexnow.enabled') !== true) {
            return $this;
        }

        $this->app->tag([
            IndexNowUrlChangeNotifier::class,
        ], UrlChangeNotifier::TAG);

        return $this;
    }

    private function registerSitemapEventListeners(): self
    {
        $events = $this->app->make(Dispatcher::class);
        $events->listen(PageSaved::class, RegenerateSitemapsOnPageSaved::class);
        $events->listen(PageDeleted::class, RegenerateSitemapsOnPageDeleted::class);
        $events->listen(PageSaved::class, [ForgetSitemapPageListOnPageChange::class, 'onPageSaved']);
        $events->listen(PageDeleted::class, [ForgetSitemapPageListOnPageChange::class, 'onPageSaved']);
        $events->listen('eloquent.saved: ' . PageUrl::class, [ForgetSitemapPageListOnPageChange::class, 'onPageUrlChanged']);
        $events->listen('eloquent.deleted: ' . PageUrl::class, [ForgetSitemapPageListOnPageChange::class, 'onPageUrlChanged']);
        $events->listen('eloquent.saved: ' . Translation::class, [ForgetSitemapPageListOnPageChange::class, 'onTranslationChanged']);
        $events->listen('eloquent.deleted: ' . Translation::class, [ForgetSitemapPageListOnPageChange::class, 'onTranslationChanged']);
        $events->listen(FrontendSurrogateKeysInvalidated::class, [ForgetSitemapPageListOnPageChange::class, 'onPlannedTime']);
        $this->callAfterResolving(PublicReadWithdrawalSteps::class, static function (PublicReadWithdrawalSteps $steps): void {
            $steps->register(SitemapPublicReadWithdrawalStep::KEY, static fn (?int $siteId) => resolve(SitemapPublicReadWithdrawalStep::class)($siteId));
        });
        $events->listen(SiteCreated::class, RegenerateSitemapsOnSiteCreated::class);
        $events->listen('eloquent.created: ' . SiteDomain::class, RegenerateSitemapsOnSiteDomainCreated::class);

        return $this;
    }

    private function registerIncrementalSitemapSchedule(): self
    {
        $this->registerSchedule(function (Schedule $schedule): void {
            if (config('capell-site-discovery.incremental_sitemap_schedule.enabled', false) !== true) {
                return;
            }

            $frequency = config('capell-site-discovery.incremental_sitemap_schedule.frequency', 'dailyAt');
            $dailyAt = config('capell-site-discovery.incremental_sitemap_schedule.daily_at', '02:30');
            $cron = config('capell-site-discovery.incremental_sitemap_schedule.cron');
            $overlapExpiresAfterMinutes = config('capell-site-discovery.incremental_sitemap_schedule.overlap_expires_after_minutes', 65);

            $event = $schedule
                ->command('capell:xml-sitemap', ['--incremental' => true])
                ->name('capell-site-discovery:incremental-sitemap')
                ->withoutOverlapping(is_int($overlapExpiresAfterMinutes) ? max(10, $overlapExpiresAfterMinutes) : 65)
                ->onOneServer();

            $this->applyIncrementalSitemapScheduleFrequency(
                event: $event,
                frequency: is_string($frequency) ? $frequency : 'dailyAt',
                dailyAt: is_string($dailyAt) && $dailyAt !== '' ? $dailyAt : '02:30',
                cron: is_string($cron) && $cron !== '' ? $cron : null,
            );
        });

        return $this;
    }

    private function applyIncrementalSitemapScheduleFrequency(
        ScheduledEvent $event,
        string $frequency,
        string $dailyAt,
        ?string $cron,
    ): void {
        match ($frequency) {
            'everyFiveMinutes' => $event->everyFiveMinutes(),
            'everyTenMinutes' => $event->everyTenMinutes(),
            'everyFifteenMinutes' => $event->everyFifteenMinutes(),
            'everyThirtyMinutes' => $event->everyThirtyMinutes(),
            'hourly' => $event->hourly(),
            'cron' => $event->cron($cron ?? '30 2 * * *'),
            default => $event->dailyAt($dailyAt),
        };
    }

    private function registerFrontendViews(): self
    {
        $path = $this->package->basePath('/../resources/views');
        $path = realpath($path) ?: $path;

        $finder = $this->app->make(Factory::class)->getFinder();
        if (! $finder instanceof FileViewFinder || ! in_array($path, $finder->getHints()[self::$name] ?? [], true)) {
            parent::bootPackageViews();
        }

        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'capell');
        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'capell-site-discovery');

        return $this;
    }
}
