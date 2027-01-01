<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Exceptions;

/**
 * Another build of this site's sitemap was still running when the wait for it ended.
 */
final class SitemapGenerationRunningException extends SitemapGeneratorException {}
