<?php

declare(strict_types=1);

use Capell\Admin\Actions\Notifications\SaveAdminNotificationSubscriptionsAction;
use Capell\Admin\Actions\SlowPages\SendSlowPagesEmailAction;
use Capell\Admin\Enums\AdminNotificationGroupEnum;
use Capell\Admin\Notifications\SlowPagesNotification;
use Capell\Core\Actions\SlowPages\MendSlowPageAction;
use Capell\Core\Data\Diagnostics\SlowPageData;
use Capell\Core\Models\SlowPageDay;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Notification::fake();
    Permission::findOrCreate('View:SiteHealthPage', 'web');
    $this->admin = $this->createUserWithRole('super_admin');
});

function slowThisWeek(string $page, int $milliseconds, int $times = 5): void
{
    SlowPageDay::query()->create([
        'day' => now('UTC')->toDateString(),
        'subject_key' => sha1($page),
        'kind' => 'visitor',
        'name' => $page,
        'label' => $page,
        'hits' => $times,
        'total_ms' => $milliseconds * $times,
        'worst_ms' => $milliseconds,
    ]);
}

/** @return array<string> */
function pagesInLastEmail(object $person): array
{
    $sent = Notification::sent($person, SlowPagesNotification::class);

    return $sent->isEmpty() ? [] : array_map(static fn (SlowPageData $page): string => $page->name, $sent->last()->pages);
}

it('writes to administrators who may open Site health, and to nobody else', function (): void {
    $worker = $this->createUser()->givePermissionTo('View:SiteHealthPage');
    slowThisWeek('Prices', 3000);

    SendSlowPagesEmailAction::run();

    Notification::assertSentToTimes($this->admin, SlowPagesNotification::class, 1);
    Notification::assertNotSentTo($worker, SlowPagesNotification::class);

    $mail = Notification::sent($this->admin, SlowPagesNotification::class)->first()->toMail($this->admin);
    expect((string) $mail->render())->toContain('Prices')->toContain('3.0 s')->toContain('site-health');
});

it('does not write to somebody who switched it off', function (): void {
    SaveAdminNotificationSubscriptionsAction::run($this->admin, [AdminNotificationGroupEnum::PackageOperations->value]);
    slowThisWeek('Prices', 3000);

    SendSlowPagesEmailAction::run();

    Notification::assertNothingSent();
});

it('writes nothing without a slow page, with counting off, or for a page that was slow once', function (): void {
    SendSlowPagesEmailAction::run();
    slowThisWeek('Once', 9000, times: 1);
    SendSlowPagesEmailAction::run();
    slowThisWeek('Prices', 3000);
    config(['capell.health.slow_pages.enabled' => false]);
    SendSlowPagesEmailAction::run();

    Notification::assertNothingSent();
});

it('writes at most once a week, whatever became slow since', function (Closure $between): void {
    slowThisWeek('Prices', 3000);
    SendSlowPagesEmailAction::run();

    $between();
    slowThisWeek('News', 5000);
    SendSlowPagesEmailAction::run();

    Notification::assertSentToTimes($this->admin, SlowPagesNotification::class, 1);
})->with([
    'the cache was cleared' => [fn (): Closure => Cache::flush(...)],
    'the page was mended' => [fn (): Closure => fn () => resolve(MendSlowPageAction::class)->handle(sha1('Prices'), null)],
]);

it('stays quiet about a page that is as slow as before, however many weeks it takes', function (): void {
    for ($week = 1; $week <= 7; $week++) {
        slowThisWeek('Prices', 3000);
        SendSlowPagesEmailAction::run();
        $this->travel(7)->days();
        $this->artisan('model:prune', ['--model' => [SlowPageDay::class]]);
    }

    Notification::assertSentToTimes($this->admin, SlowPagesNotification::class, 1);
});

it('writes again when a page got clearly slower or another one is new, and names only those', function (): void {
    slowThisWeek('Prices', 3000);
    slowThisWeek('News', 3000);
    SendSlowPagesEmailAction::run();

    $this->travel(7)->days();
    slowThisWeek('Prices', 6000);
    slowThisWeek('News', 3100);
    slowThisWeek('Shop', 2000);
    SendSlowPagesEmailAction::run();

    Notification::assertSentToTimes($this->admin, SlowPagesNotification::class, 2);
    expect(pagesInLastEmail($this->admin))->toBe(['Prices', 'Shop']);
});

it('runs once a week by itself', function (): void {
    $event = collect(resolve(Schedule::class)->events())->first(static fn ($event): bool => $event->description === 'capell:slow-pages-email');

    expect($event?->expression)->toBe('0 8 * * 1');
});
