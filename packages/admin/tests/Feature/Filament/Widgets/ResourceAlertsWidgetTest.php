<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Widgets;

use Capell\Admin\Enums\AlertTypeEnum;
use Capell\Admin\Tests\Feature\Filament\Widgets\Fixtures\FixtureAlertsFilamentWidget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Collection;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('widget');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('renders alerts returned by buildAlerts', function (): void {
    Livewire::test(FixtureAlertsFilamentWidget::class)
        ->assertSet('alerts', function (Collection $alerts): bool {
            $alert = $alerts['test'] ?? null;

            return $alert !== null
                && $alert->message === 'Test alert message'
                && $alert->type->value === AlertTypeEnum::Warning->value
                && $alert->icon === 'heroicon-o-shield-exclamation';
        });
});

it('spans the whole page width', function (): void {
    expect(Livewire::test(FixtureAlertsFilamentWidget::class)->instance()->getColumnSpan())->toBe('full');
});

it('works the alerts out again when they are refreshed', function (): void {
    $widget = Livewire::test(FixtureAlertsFilamentWidget::class)
        ->dispatch('refresh-alerts')
        ->assertOk()
        ->instance();
    assert($widget instanceof FixtureAlertsFilamentWidget);

    expect($widget->alerts['test']->message)->toBe('Test alert message');

    $widget->alertMessage = 'Changed alert message';
    $widget->refreshAlerts();

    expect($widget->alerts['test']->message)->toBe('Changed alert message');
});
