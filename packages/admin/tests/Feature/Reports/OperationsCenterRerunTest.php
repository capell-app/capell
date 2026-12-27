<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\Reports\DemoInstallHealthReport;
use Capell\Core\Support\Dates\DisplayDate;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('offers to run the checks again and shows the time of the newest run', function (): void {
    $generatedAt = fn (string $time): string => __('capell-admin::reports.generated_at', [
        'time' => DisplayDate::dateTime(CarbonImmutable::parse($time)),
    ]);

    test()->actingAsAdmin();
    CarbonImmutable::setTestNow('2026-07-14 10:00:00');

    $page = Livewire::test(DemoInstallHealthReport::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::reports.demo_install_health_rerun'))
        ->assertSee($generatedAt('2026-07-14 10:00:00'));

    CarbonImmutable::setTestNow('2026-07-14 10:05:00');

    $page->call('rerun')
        ->assertSuccessful()
        ->assertSee($generatedAt('2026-07-14 10:05:00'));
});
