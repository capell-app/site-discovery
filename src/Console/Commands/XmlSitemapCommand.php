<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Console\Commands;

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\SiteDiscovery\Support\Sitemap\XmlSitemapGenerator;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;
use Throwable;

class XmlSitemapCommand extends Command
{
    protected $description = 'Generate the sitemap XML files';

    protected $signature = 'capell:xml-sitemap
                            {--site= : Only regenerate sitemaps for this site ID}
                            {--incremental : Skip domains whose pages have not changed since the last run}';

    public function handle(): int
    {
        $sites = $this->getSites();
        $incremental = $this->option('incremental') !== null && $this->option('incremental') !== false;
        $rows = [];
        $failed = false;

        $sites->each(function (Site $site) use ($incremental, &$rows, &$failed): void {
            $generator = resolve(XmlSitemapGenerator::class);

            try {
                if ($incremental) {
                    $this->runIncremental($generator, $site, $rows);
                } else {
                    $this->runFull($generator, $site, $rows);
                }
            } catch (Throwable $throwable) {
                // One site that cannot be built must not leave the sites after it with an old sitemap.
                report($throwable);
                $this->error(sprintf('The sitemap of %s was not built: %s', $site->name, $throwable->getMessage()));
                $failed = true;
            }
        });

        $headers = $incremental
            ? ['Domain', 'Language', 'URLs', 'File', 'Status']
            : ['Domain', 'Language', 'URLs', 'File'];

        $this->table($headers, $rows);

        $count = count($rows);
        $this->info(sprintf('%d %s generated successfully', $count, str('sitemap')->plural($count)));

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function runFull(XmlSitemapGenerator $generator, Site $site, array &$rows): void
    {
        $currentDomain = new class
        {
            public ?SiteDomain $domain = null;
        };

        $generator->process(
            site: $site,
            start: function (SiteDomain $domain) use ($currentDomain): void {
                $currentDomain->domain = $domain;
            },
            end: function (int $total, string $filePath) use ($currentDomain, &$rows): void {
                throw_unless($currentDomain->domain instanceof SiteDomain, RuntimeException::class, 'Missing domain context in sitemap processing.');
                $language = $currentDomain->domain->language;

                throw_unless($language instanceof Language, RuntimeException::class, 'Missing language context in sitemap processing.');

                $rows[] = [
                    $currentDomain->domain->domain,
                    $language->name,
                    $total,
                    $filePath,
                ];
            },
        );
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function runIncremental(XmlSitemapGenerator $generator, Site $site, array &$rows): void
    {
        $currentDomain = new class
        {
            public ?SiteDomain $domain = null;
        };

        $generator->processIncremental(
            site: $site,
            start: function (SiteDomain $domain) use ($currentDomain): void {
                $currentDomain->domain = $domain;
            },
            end: function (int $total, string $filePath, bool $regenerated) use ($currentDomain, &$rows): void {
                throw_unless($currentDomain->domain instanceof SiteDomain, RuntimeException::class, 'Missing domain context in sitemap processing.');
                $language = $currentDomain->domain->language;

                throw_unless($language instanceof Language, RuntimeException::class, 'Missing language context in sitemap processing.');

                $rows[] = [
                    $currentDomain->domain->domain,
                    $language->name,
                    $total,
                    $regenerated ? $filePath : '—',
                    $regenerated ? '<fg=green>regenerated</>' : '<fg=yellow>skipped</>',
                ];
            },
        );
    }

    /**
     * @return Collection<int, Site>
     */
    private function getSites(): Collection
    {
        /** @var class-string<Site> $model */
        $model = Site::class;

        $query = $model::query()
            ->with('siteDomains.language')
            ->enabled()
            // A site without a domain has no address to publish a sitemap at.
            ->whereHas('siteDomains');

        if ($this->option('site') !== null) {
            $query->where('id', $this->option('site'));
        }

        return $query->get();
    }
}
