<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\SiteDiscovery\Actions\RequestSiteSitemapRegenerationAction;
use Capell\SiteDiscovery\Exceptions\SitemapGenerationRunningException;
use Capell\SiteDiscovery\Jobs\RegenerateSiteSitemapIncrementallyJob;
use Capell\SiteDiscovery\Tests\SiteDiscoveryTestCase;
use Illuminate\Bus\UniqueLock;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

uses(SiteDiscoveryTestCase::class);

beforeEach(function (): void {
    config([
        'capell.sitemap.disk' => 'array',
        'capell.sitemap.directory' => 'sitemaps_regeneration_job_test',
    ]);

    Storage::fake('array');
    Cache::flush();
});

it('queues another regeneration for a page saved after the first run has started', function (): void {
    Queue::fake();
    $this->travelTo(now()->startOfMinute());
    $site = Site::factory()->default()->withTranslations()->create();
    SiteDomain::factory()->state(['site_id' => $site->id])->create();
    // Creating the domain already requested a regeneration; start from a clean debounce state.
    Cache::flush();

    expect(RequestSiteSitemapRegenerationAction::run($site))->toBeTrue();

    // The first run starts at the end of the debounce delay, before the claim's grace window has ended.
    $this->travel(61)->seconds();
    $job = new RegenerateSiteSitemapIncrementallyJob($site->getKey());
    // A worker releases the until-processing unique lock before running the job.
    new UniqueLock(Cache::driver())->release($job);
    $job->handle();

    $this->travel(14)->seconds();

    expect(RequestSiteSitemapRegenerationAction::run($site))->toBeTrue();
    Queue::assertPushed(RegenerateSiteSitemapIncrementallyJob::class, 2);
});

it('still collapses saves made before the first run starts into one regeneration', function (): void {
    Queue::fake();
    $site = Site::factory()->default()->withTranslations()->create();
    SiteDomain::factory()->state(['site_id' => $site->id])->create();
    // Creating the domain already requested a regeneration; start from a clean debounce state.
    Cache::flush();

    expect(RequestSiteSitemapRegenerationAction::run($site))->toBeTrue()
        ->and(RequestSiteSitemapRegenerationAction::run($site))->toBeFalse();
    Queue::assertPushed(RegenerateSiteSitemapIncrementallyJob::class, 1);
    expect(Cache::has(RequestSiteSitemapRegenerationAction::pendingKey((int) $site->getKey())))->toBeTrue();
});

it('reports a sitemap that can never be built instead of asking for it without end', function (): void {
    Queue::fake();
    $siteId = siteWithASitemapBuildRunning();
    $reported = false;

    for ($turn = 0; $turn < 200 && ! $reported; $turn++) {
        try {
            new RegenerateSiteSitemapIncrementallyJob($siteId)->handle();
        } catch (SitemapGenerationRunningException) {
            $reported = true;
        }
    }

    expect($reported)->toBeTrue();
});

it('says in the log why a sitemap is built later', function (): void {
    Queue::fake();
    $siteId = siteWithASitemapBuildRunning();
    $warnings = [];
    Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$warnings): void {
        if ($entry->level === 'warning') {
            $warnings[] = $entry->context;
        }
    });

    new RegenerateSiteSitemapIncrementallyJob($siteId)->handle();

    Queue::assertPushed(RegenerateSiteSitemapIncrementallyJob::class);
    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]['site_id'] ?? null)->toBe($siteId)
        ->and($warnings[0]['reason'] ?? '')->not->toBe('');
});

it('reports a blocked build on a queue that cannot keep a job for later', function (string $driver): void {
    $siteId = siteWithASitemapBuildRunning();
    config(['queue.default' => 'no-later', 'queue.connections.no-later' => ['driver' => $driver]]);

    expect(fn () => new RegenerateSiteSitemapIncrementallyJob($siteId)->handle())
        ->toThrow(SitemapGenerationRunningException::class);
})->with(['sync', 'deferred', 'background']);

it('fails a build that a worker stops for taking too long, instead of trying it again', function (): void {
    Schema::dropIfExists('jobs');
    Schema::create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedSmallInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    Queue::connection('database')->push(new RegenerateSiteSitemapIncrementallyJob(1));

    $payload = DB::table('jobs')->value('payload');
    throw_unless(is_string($payload), RuntimeException::class, 'The job was not queued.');

    expect(capell_json_array($payload))->toMatchArray(['failOnTimeout' => true]);
});

function siteWithASitemapBuildRunning(): int
{
    config(['capell.sitemap.lock_wait_seconds' => 0]);
    $site = Site::factory()->default()->withTranslations()->create();
    SiteDomain::factory()->state(['site_id' => $site->id])->create();
    Cache::flush();
    Cache::lock('capell-site-discovery:sitemap:' . $site->getKey(), 86400)->get();

    return (int) $site->id;
}
