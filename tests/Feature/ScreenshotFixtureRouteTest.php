<?php

declare(strict_types=1);

use Capell\SiteDiscovery\Tests\SiteDiscoveryTestCase;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Workbench\App\Actions\BuildDiscoveryScreenshotFixtureAction;
use Workbench\App\Filament\Pages\DiscoveryScreenshotFixturePage;

uses(SiteDiscoveryTestCase::class);
uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $this->screenshotEnvironment = [
        'CAPELL_SCREENSHOT_FIXTURE' => getenv('CAPELL_SCREENSHOT_FIXTURE'),
        'CAPELL_SCREENSHOT_APP_PATH' => getenv('CAPELL_SCREENSHOT_APP_PATH'),
    ];
});

// The fixture switches are process environment, so a later package's fixture route would see them.
afterEach(function (): void {
    foreach ($this->screenshotEnvironment as $key => $value) {
        putenv($value === false ? $key : $key . '=' . $value);
    }
});

function selectDisposableDiscoveryFixtureApplication(): void
{
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
}

it('keeps discovery fixtures absent by default', function (string $screen): void {
    putenv('CAPELL_SCREENSHOT_FIXTURE');
    putenv('CAPELL_SCREENSHOT_APP_PATH');
    require __DIR__ . '/../../workbench/routes/screenshot-fixtures.php';

    $this->get('/screenshot-fixtures/site-discovery/' . $screen)->assertNotFound();
})->with(['html-sitemap-page', 'xml-sitemap-output', 'public-url-registry-page']);

it('renders bounded read-only sitemap fixtures in the selected disposable application', function (string $screen, string $marker): void {
    selectDisposableDiscoveryFixtureApplication();
    require __DIR__ . '/../../workbench/routes/screenshot-fixtures.php';

    $this->get('/screenshot-fixtures/site-discovery/' . $screen)
        ->assertOk()
        ->assertSee($marker, false)
        ->assertSee('https://studio.example/workshops')
        ->assertDontSee('wire:snapshot', false);
})->with([
    ['html-sitemap-page', 'data-screenshot-html-sitemap'],
    ['xml-sitemap-output', 'data-screenshot-xml-sitemap'],
]);

it('projects a small representative queue through the real repair action', function (): void {
    $fixture = resolve(BuildDiscoveryScreenshotFixtureAction::class)->handle();
    expect($fixture->queue->totalUrls)->toBe(3)
        ->and($fixture->queue->needsAttentionUrls)->toBe(2)
        ->and($fixture->queue->healthyUrls)->toBe(1)
        ->and($fixture->queue->unavailableUrls)->toBe(0);
    $xml = simplexml_load_string($fixture->xml);
    throw_if($xml === false, RuntimeException::class, 'The fixture sitemap must be valid XML.');
    expect($xml->xpath('//*[local-name()="loc"]'))->toHaveCount(3);
});

it('renders the actual registry page with bounded fixture rows', function (): void {
    $this->actingAsAdmin();
    selectDisposableDiscoveryFixtureApplication();
    $page = Livewire::test(DiscoveryScreenshotFixturePage::class)
        ->assertSee('https://studio.example/workshops')
        ->assertSee('data-public-url-repair-queue', false);
    $instance = $page->instance();
    throw_unless($instance instanceof DiscoveryScreenshotFixturePage, RuntimeException::class, 'The Livewire instance must be the fixture page.');
    expect($instance->queue()->totalUrls)->toBe(3);
});

it('redirects an authenticated fixture request to the workbench registry page', function (): void {
    $this->actingAsAdmin();
    selectDisposableDiscoveryFixtureApplication();
    require __DIR__ . '/../../workbench/routes/screenshot-fixtures.php';

    $this->get('/screenshot-fixtures/site-discovery/public-url-registry-page')
        ->assertRedirect(DiscoveryScreenshotFixturePage::getUrl(panel: 'admin'));
    $this->get(DiscoveryScreenshotFixturePage::getUrl(panel: 'admin'))
        ->assertOk()
        ->assertSee('https://studio.example/workshops');
});

it('rejects the registry component outside local and testing', function (): void {
    $this->actingAsAdmin();
    selectDisposableDiscoveryFixtureApplication();
    app()->instance('env', 'production');

    expect(fn () => resolve(DiscoveryScreenshotFixturePage::class)->mount())->toThrow(NotFoundHttpException::class);
});

it('keeps the registry component closed in an application that is not selected, whatever its flag says', function (): void {
    // The page once trusted the package flag, which testbench.yaml turned on for every local checkout.
    $this->actingAsAdmin();
    config(['capell-site-discovery.screenshot_fixtures_enabled' => true]);
    putenv('CAPELL_SCREENSHOT_FIXTURE');
    putenv('CAPELL_SCREENSHOT_APP_PATH');

    expect(fn () => resolve(DiscoveryScreenshotFixturePage::class)->mount())->toThrow(NotFoundHttpException::class);
});

it('keeps selected fixture routes unavailable outside local and testing', function (): void {
    selectDisposableDiscoveryFixtureApplication();
    require __DIR__ . '/../../workbench/routes/screenshot-fixtures.php';
    app()->instance('env', 'production');

    $this->get('/screenshot-fixtures/site-discovery/html-sitemap-page')->assertNotFound();
});

it('keeps discovery fixtures closed in a selected application that is not disposable', function (string $screen): void {
    // The routes once trusted their own switch, which testbench.yaml turns on for every local checkout, so a
    // developer's own application served them. Only FixtureState decides now, and it wants a disposable application.
    $this->actingAsAdmin();
    config(['capell-site-discovery.screenshot_fixtures_enabled' => true]);
    $application = sys_get_temp_dir() . '/capell-not-disposable-' . bin2hex(random_bytes(6));
    mkdir($application, 0700);
    $basePath = base_path();
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . $application);
    app()->setBasePath((string) realpath($application));

    try {
        require __DIR__ . '/../../workbench/routes/screenshot-fixtures.php';

        $this->get('/screenshot-fixtures/site-discovery/' . $screen)->assertNotFound();
    } finally {
        app()->setBasePath($basePath);
        rmdir($application);
    }
})->with(['html-sitemap-page', 'xml-sitemap-output', 'public-url-registry-page']);
