<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Tests;

use Capell\Core\Facades\CapellCore;
use Capell\FoundationTheme\Providers\FoundationThemeServiceProvider;
use Capell\Tests\Support\ManifestProviders;
use Override;

/**
 * Site Discovery does not depend on Layout Builder or a theme. Tests that prove its public pages show the widgets an
 * editor placed on them add both here, on top of the usual Site Discovery test case.
 */
class SiteDiscoveryLayoutBuilderTestCase extends SiteDiscoveryTestCase
{
    /**
     * @return class-string[]
     */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            ...ManifestProviders::for('html-cache', 'layout-builder'),
            FoundationThemeServiceProvider::class,
        ];
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);

        foreach (['html-cache', 'block-library', 'layout-builder', 'theme-foundation'] as $slug) {
            CapellCore::forcePackageInstalled('capell-app/' . $slug);
        }
    }
}
