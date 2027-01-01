<?php

declare(strict_types=1);

use Capell\Admin\Actions\ClearBinAction;
use Capell\Admin\Support\Bin\Bin;
use Capell\Admin\Support\Bin\BinClock;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Support\Activity\ActivityLogCompat;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    Date::setTestNow('2026-05-01 03:15:00');
});

/** The bin has been cleared every night since long before. */
function clearsSinceLongAgo(): void
{
    Date::setTestNow('2026-01-01 03:15:00');
    BinClock::start();
    Date::setTestNow('2026-05-01 03:15:00');
}

function pageDeletedAt(string $date): Page
{
    $now = Date::now();
    Date::setTestNow($date);
    $page = Page::factory()->withTranslations()->createOne();
    $page->delete();
    Date::setTestNow($now);

    return $page;
}

function isInTheBin(Page $page): bool
{
    return Page::onlyTrashed()->whereKey($page->getKey())->exists();
}

it('clears only pages deleted more than thirty days ago, each counted from its own day', function (): void {
    clearsSinceLongAgo();
    $expired = pageDeletedAt('2026-04-01 03:14:00');
    $notYet = pageDeletedAt('2026-04-01 03:16:00');
    $live = Page::factory()->createOne();

    expect(ClearBinAction::run())->toBe(['cleared' => 1, 'kept' => 0, 'failed' => 0])
        ->and(Page::withTrashed()->whereKey($expired->getKey())->exists())->toBeFalse()
        ->and(isInTheBin($notYet))->toBeTrue()
        ->and(Page::query()->whereKey($live->getKey())->exists())->toBeTrue();

    $lines = ActivityLogCompat::activityModelClass()::query()->where('subject_id', $expired->getKey())->where('event', 'deleted')->latest('id')->pluck('description');
    expect($lines->first())->toBe('Cleared from the bin after 30 days: “' . $expired->name . '”');
});

it('takes nothing from an existing site until thirty days after the update', function (): void {
    $old = pageDeletedAt('2025-06-01 12:00:00');

    ClearBinAction::run();
    expect(isInTheBin($old))->toBeTrue();

    Date::setTestNow('2026-05-31 03:14:00');
    ClearBinAction::run();
    expect(isInTheBin($old))->toBeTrue()->and(Bin::daysLeft($old->refresh()))->toBe(1);

    Date::setTestNow('2026-05-31 03:16:00');
    ClearBinAction::run();
    expect(isInTheBin($old))->toBeFalse();
});

it('never clears with 0 days, and starts the full time again when it is switched on later', function (): void {
    clearsSinceLongAgo();
    $old = pageDeletedAt('2025-06-01 12:00:00');
    config()->set('capell-admin.bin.days', 0);

    ClearBinAction::run();
    expect(isInTheBin($old))->toBeTrue()->and(BinClock::since())->toBeNull();

    config()->set('capell-admin.bin.days', 30);
    ClearBinAction::run();
    ClearBinAction::run();
    expect(isInTheBin($old))->toBeTrue();
});

it('reads a broken number of days as thirty', function (mixed $days): void {
    config()->set('capell-admin.bin.days', $days);

    expect(Bin::days())->toBe(30);
})->with([-1, 'soon', null]);

it('keeps a page while something stands beneath it, and while its picture is shown elsewhere', function (): void {
    clearsSinceLongAgo();
    $parent = pageDeletedAt('2026-02-01 12:00:00');
    $child = Page::factory()->createOne();
    Page::query()->whereKey($child->getKey())->toBase()->update(['parent_id' => $parent->getKey(), 'deleted_at' => '2026-04-30 12:00:00']);
    $owner = pageDeletedAt('2026-02-01 12:00:00');
    $picture = Media::factory()->model($owner)->createOne();
    $other = Page::factory()->createOne();
    AssetAttachment::query()->forceCreate(['related_type' => $other->getMorphClass(), 'related_id' => $other->getKey(), 'asset_type' => $picture->getMorphClass(), 'asset_id' => (string) $picture->getKey()]);
    $own = pageDeletedAt('2026-02-01 12:00:00');
    Media::factory()->model($own)->createOne();

    expect(ClearBinAction::run())->toBe(['cleared' => 1, 'kept' => 2, 'failed' => 0])
        ->and(isInTheBin($parent))->toBeTrue()
        ->and(isInTheBin($owner))->toBeTrue()
        ->and(Media::query()->whereKey($picture->getKey())->exists())->toBeTrue()
        ->and(isInTheBin($own))->toBeFalse();
});

it('goes on after one page that cannot be cleared', function (): void {
    clearsSinceLongAgo();
    $first = pageDeletedAt('2026-02-01 12:00:00');
    $broken = pageDeletedAt('2026-02-01 12:00:00');
    $last = pageDeletedAt('2026-02-01 12:00:00');
    Page::forceDeleting(static function (Page $page) use ($broken): void {
        throw_if($page->is($broken), RuntimeException::class, 'This page is broken.');
    });

    expect(ClearBinAction::run())->toBe(['cleared' => 2, 'kept' => 0, 'failed' => 1])
        ->and(isInTheBin($broken))->toBeTrue()
        ->and(isInTheBin($first))->toBeFalse()
        ->and(isInTheBin($last))->toBeFalse();
});

it('runs once a night, on one server', function (): void {
    $event = collect(resolve(Schedule::class)->events())->sole(static fn (Event $event): bool => str_contains((string) $event->command, 'capell:clear-bin'));

    expect($event->getExpression())->toBe('15 3 * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();

    expect(Artisan::call('capell:clear-bin'))->toBe(0);
});
