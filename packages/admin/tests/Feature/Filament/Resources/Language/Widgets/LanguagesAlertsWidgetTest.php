<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Languages\Pages\ManageLanguages;
use Capell\Admin\Filament\Resources\Languages\Widgets\LanguagesAlertsWidget;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

use function Pest\Laravel\get;

uses(CreatesAdminUser::class)
    ->group('alerts');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('see livewire component on languages page', function (): void {
    get(ManageLanguages::getUrl())
        ->assertSeeLivewire(LanguagesAlertsWidget::class);
});

it('alerts when default language is missing', function (): void {
    Blueprint::factory()->site()->create();

    Livewire::test(LanguagesAlertsWidget::class)
        ->assertSee(__('capell-admin::message.language_missing_heading'))
        ->assertSee(__('capell-admin::message.language_missing_warning'))
        ->assertSeeHtml('fi-color-warning');
});

it('no alerts when default language exists', function (): void {
    Language::factory()->default()->create();

    Livewire::test(LanguagesAlertsWidget::class)
        ->assertSuccessful()
        ->assertDontSeeHtml('fi-callout');
});
