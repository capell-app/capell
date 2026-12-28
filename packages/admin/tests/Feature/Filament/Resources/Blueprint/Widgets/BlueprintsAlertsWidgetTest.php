<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Blueprints\Pages\ManageBlueprints;
use Capell\Admin\Filament\Resources\Blueprints\Widgets\BlueprintsAlertsWidget;
use Capell\Core\Enums\BlueprintSubjectEnum;
use Capell\Core\Models\Blueprint;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

use function Pest\Laravel\get;

uses(CreatesAdminUser::class)
    ->group('alerts');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('see livewire component on blueprints page', function (): void {
    get(ManageBlueprints::getUrl())
        ->assertSeeLivewire(BlueprintsAlertsWidget::class);
});

it('alerts when default blueprints are missing', function (): void {
    Livewire::test(BlueprintsAlertsWidget::class)
        ->assertSee(__('capell-admin::message.type_missing_heading'))
        ->assertSee(__('capell-admin::message.type_missing_warning'))
        ->assertSeeHtml('fi-color-warning');
});

it('no alerts when default blueprints exist', function (): void {
    foreach (BlueprintSubjectEnum::cases() as $enum) {
        Blueprint::factory()->type($enum)->create();
    }

    Livewire::test(BlueprintsAlertsWidget::class)
        ->assertSuccessful()
        ->assertDontSeeHtml('fi-callout');
});
