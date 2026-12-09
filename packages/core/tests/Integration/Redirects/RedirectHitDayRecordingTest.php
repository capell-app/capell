<?php

declare(strict_types=1);

use Capell\Core\Models\PageUrl;
use Capell\Core\Models\RedirectHitDay;
use Capell\Core\Support\Redirects\PageUrlRedirectHitRecorder;
use Capell\Core\Support\Redirects\PageUrlRedirectResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    // The daily count is written after the response; run it inline so each test sees it.
    $this->withoutDefer();
});

it('counts each followed redirect once per UTC day on its own daily row', function (): void {
    $redirect = PageUrl::factory()->redirect()->createOne(['hit_count' => 0]);
    $other = PageUrl::factory()->redirect()->createOne(['hit_count' => 0]);
    $recorder = resolve(PageUrlRedirectHitRecorder::class);

    $this->travelTo(CarbonImmutable::parse('2026-12-07 23:50:00', 'UTC'));
    $recorder->recordHit($redirect);
    $recorder->recordHit($redirect);
    $recorder->recordHit($other);

    $this->travelTo(CarbonImmutable::parse('2026-12-08 00:10:00', 'UTC'));
    $recorder->recordHit($redirect);

    $days = RedirectHitDay::query()
        ->where('page_url_id', $redirect->getKey())
        ->orderBy('day')
        ->get()
        ->mapWithKeys(fn (RedirectHitDay $day): array => [$day->day->toDateString() => $day->hits])
        ->all();

    expect($days)->toBe(['2026-12-07' => 2, '2026-12-08' => 1])
        ->and(RedirectHitDay::query()->where('page_url_id', $other->getKey())->sum('hits'))->toEqual(1)
        ->and($redirect->refresh()->hit_count)->toBe(3);
});

it('prunes daily hit rows older than the retention window and keeps recent ones', function (): void {
    $redirect = PageUrl::factory()->redirect()->createOne();
    $this->travelTo(CarbonImmutable::parse('2026-12-08 12:00:00', 'UTC'));

    RedirectHitDay::query()->create(['page_url_id' => $redirect->getKey(), 'day' => '2026-09-08', 'hits' => 4]);
    RedirectHitDay::query()->create(['page_url_id' => $redirect->getKey(), 'day' => '2026-09-09', 'hits' => 5]);
    RedirectHitDay::query()->create(['page_url_id' => $redirect->getKey(), 'day' => '2026-12-08', 'hits' => 6]);

    expect(Artisan::call('model:prune', ['--model' => [RedirectHitDay::class]]))->toBe(0);

    expect(RedirectHitDay::query()->orderBy('day')->pluck('hits')->all())->toBe([5, 6]);
});

it("removes a redirect's daily rows with the redirect", function (): void {
    $redirect = PageUrl::factory()->redirect()->createOne();
    resolve(PageUrlRedirectHitRecorder::class)->recordHit($redirect);

    $redirect->forceDelete();

    expect(RedirectHitDay::query()->count())->toBe(0);
});

it('still redirects when the daily count fails, and reports the failure', function (): void {
    Exceptions::fake();
    $redirect = PageUrl::factory()->manualRedirect()->createOne(['url' => '/old', 'target_url' => '/new', 'hit_count' => 0]);
    resolve(PageUrlRedirectHitRecorder::class)->recordHit($redirect);

    // Replace the daily table with one the upsert cannot write to.
    $table = (new RedirectHitDay)->getTable();
    Schema::drop($table);
    Schema::create($table, fn (Blueprint $blueprint) => $blueprint->unsignedBigInteger('page_url_id'));

    $decision = resolve(PageUrlRedirectResolver::class)->resolve($redirect->site, $redirect->language, '/old', pageUrl: $redirect);

    expect($decision?->targetUrl)->toBe('/new')
        ->and($redirect->refresh()->hit_count)->toBe(2);
    Exceptions::assertReported(QueryException::class);
});

it('does not count a request from the admin redirect check', function (): void {
    $redirect = PageUrl::factory()->manualRedirect()->createOne(['url' => '/old', 'target_url' => '/new', 'hit_count' => 0]);
    request()->headers->set(PageUrlRedirectHitRecorder::CHECK_HEADER, '1');

    $decision = resolve(PageUrlRedirectResolver::class)->resolve($redirect->site, $redirect->language, '/old', pageUrl: $redirect);

    expect($decision?->targetUrl)->toBe('/new')
        ->and($redirect->refresh()->hit_count)->toBe(0)
        ->and(RedirectHitDay::query()->count())->toBe(0);
});
