<?php

declare(strict_types=1);

use Capell\Core\Models\PageUrl;
use Capell\Core\Models\RedirectHitDay;
use Capell\Core\Support\Redirects\PageUrlRedirectHitRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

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
