<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Tests;

use Capell\Core\Facades\CapellCore;
use Capell\HtmlCache\Providers\HtmlCacheServiceProvider;
use Override;

/**
 * Site Discovery does not depend on the HTML cache. Tests that prove its public pages are stored by the shared cache
 * add the cache package here, on top of the usual Site Discovery test case.
 */
class SiteDiscoveryHtmlCacheTestCase extends SiteDiscoveryTestCase
{
    /**
     * @return class-string[]
     */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            HtmlCacheServiceProvider::class,
        ];
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);

        CapellCore::forcePackageInstalled(HtmlCacheServiceProvider::$packageName);
    }
}
