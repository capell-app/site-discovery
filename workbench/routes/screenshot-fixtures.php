<?php

declare(strict_types=1);

use Capell\ScreenshotFixtures\FixtureState;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;
use Workbench\App\Actions\BuildDiscoveryScreenshotFixtureAction;
use Workbench\App\Filament\Pages\DiscoveryScreenshotFixturePage;

// FixtureState is the capture checkout's own class; an installed copy of the package has none, so it stays closed.
if (! (class_exists(FixtureState::class) && FixtureState::isSelectedRecordStateApplication())) {
    return;
}

Route::get('/screenshot-fixtures/site-discovery/{screen}', static function (string $screen): View {
    // FixtureState is the capture checkout's own class; an installed copy of the package has none, so it stays closed.
    abort_unless(class_exists(FixtureState::class) && FixtureState::isSelectedRecordStateApplication(), 404);

    return view('capell-site-discovery::screenshots.sitemap', [
        'fixture' => resolve(BuildDiscoveryScreenshotFixtureAction::class)->handle(),
        'screen' => $screen,
    ]);
})->whereIn('screen', ['html-sitemap-page', 'xml-sitemap-output']);

Route::middleware(['web', 'auth'])->get('/screenshot-fixtures/site-discovery/public-url-registry-page', static function (): RedirectResponse {
    // FixtureState is the capture checkout's own class; an installed copy of the package has none, so it stays closed.
    abort_unless(class_exists(FixtureState::class) && FixtureState::isSelectedRecordStateApplication(), 404);

    return redirect(DiscoveryScreenshotFixturePage::getUrl(panel: 'admin'));
});

app()->booted(static function (): void {
    $panel = Filament::getPanel('admin') ?? throw new RuntimeException('The site discovery screenshot fixtures need the admin panel.');
    $panel->pages([DiscoveryScreenshotFixturePage::class]);
    Route::name('filament.' . $panel->getId() . '.')
        ->prefix($panel->getPath())
        ->middleware([...$panel->getMiddleware(), ...$panel->getAuthMiddleware()])
        ->group(static function () use ($panel): void {
            DiscoveryScreenshotFixturePage::registerRoutes($panel);
        });
});
