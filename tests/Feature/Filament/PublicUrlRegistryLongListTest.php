<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\DiscoveryFoundation\Contracts\PublicUrlContributor;
use Capell\DiscoveryFoundation\Data\PublicUrlData;
use Capell\SiteDiscovery\Filament\Pages\PublicUrlRegistryPage;
use Capell\SiteDiscovery\Tests\SiteDiscoveryTestCase;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Collection;
use Livewire\Livewire;

uses(SiteDiscoveryTestCase::class, CreatesAdminUser::class);

it('shows a long list in parts and names the site of each address', function (): void {
    test()->actingAsAdmin();

    $language = Language::factory()->create();
    $site = Site::factory()->create(['name' => 'North studio']);

    app()->instance('registry-long-list-source', new readonly class($site, $language) implements PublicUrlContributor
    {
        public function __construct(private Site $site, private Language $language) {}

        /** @return Collection<int, PublicUrlData> */
        public function publicUrls(): Collection
        {
            return collect(range(1001, 1060))->map(fn (int $number): PublicUrlData => new PublicUrlData(
                canonicalUrl: 'https://example.com/address-' . $number,
                sourcePackage: 'capell-app/test',
                site: $this->site,
                language: $this->language,
            ));
        }
    });
    app()->tag(['registry-long-list-source'], PublicUrlContributor::TAG);

    Livewire::test(PublicUrlRegistryPage::class)
        ->set('queueView', PublicUrlRegistryPage::VIEW_ALL)
        ->assertSee('https://example.com/address-1001')
        ->assertDontSee('https://example.com/address-1060')
        ->assertSee('North studio')
        ->call('showMore')
        ->assertSee('https://example.com/address-1001')
        ->assertSee('https://example.com/address-1060')
        ->assertDontSee(__('capell-site-discovery::generic.show_more'));
});
