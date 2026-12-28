<?php

declare(strict_types=1);

namespace Capell\SiteDiscovery\Livewire\Tools;

use Capell\Admin\Support\SiteScope;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\SiteDiscovery\Enums\SitemapCacheKey;
use Capell\SiteDiscovery\Jobs\RebuildAllSitemapsJob;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;

class SitemapTool extends Component
{
    public function generate(): void
    {
        $this->assertGlobalAdmin();

        Cache::put(SitemapCacheKey::Generating->value, 'queued', now()->addMinutes(60));
        dispatch(new RebuildAllSitemapsJob);

        Notification::make('sitemap_queue')
            ->status('warning')
            ->title(__('capell-admin::message.sitemap_queue'))
            ->body(__('capell-admin::message.sitemap_info'))
            ->send();

        $this->dispatch('close-dropdown', id: 'admin-tools-dropdown');
    }

    public function render(): View
    {
        return view('capell-site-discovery::livewire.filament.tools.sitemap-tool');
    }

    private function assertGlobalAdmin(): void
    {
        $user = Filament::auth()->user();

        throw_if($user === null, AuthenticationException::class);

        if (resolve(UserAccess::class)->isGlobalAdministrator($user)) {
            return;
        }

        if (SiteScope::isGlobalActor($user)) {
            return;
        }

        throw new AuthorizationException;
    }
}
