<?php

declare(strict_types=1);

use Capell\Admin\Data\Reports\ReportMetricData;
use Capell\Admin\Filament\Pages\Reports\AccessibilityReadinessReport;
use Capell\Admin\Filament\Pages\Reports\PublicRenderSafetyReport;
use Capell\Admin\Filament\Pages\Reports\PublishingReadinessReport;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('says a report with nothing to fix is good news, what it checked and when', function (string $page, string $heading, string $checked): void {
    Livewire::test($page)
        ->assertSuccessful()
        ->assertSee($heading)
        ->assertSee($checked)
        ->assertSee('Generated');
})->with([
    'accessibility readiness' => fn (): array => [AccessibilityReadinessReport::class, __('capell-admin::reports.empty_state_accessibility_readiness'), __('capell-admin::reports.empty_checked_accessibility_readiness')],
    'publishing readiness' => fn (): array => [PublishingReadinessReport::class, __('capell-admin::reports.empty_state_publishing_readiness'), __('capell-admin::reports.empty_checked_publishing_readiness')],
    'public render safety' => fn (): array => [PublicRenderSafetyReport::class, __('capell-admin::reports.empty_state_public_render_safety'), __('capell-admin::reports.empty_checked_public_render_safety')],
]);

it('shows the good news under the metric tiles when a report has metrics but no findings', function (): void {
    $html = Blade::render('<x-capell-admin::list-kit.report :metrics="$metrics" :findings="[]" empty-state="Nothing to fix" empty-description="Checked every page." />', [
        'metrics' => [new ReportMetricData(label: 'Pages checked', value: 3)],
    ]);

    expect($html)->toContain('Pages checked')
        ->and($html)->toContain('Nothing to fix')
        ->and($html)->toContain('Checked every page.');
});
