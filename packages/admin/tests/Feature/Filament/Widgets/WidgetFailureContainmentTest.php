<?php

declare(strict_types=1);

use Capell\Admin\Support\Livewire\ContainedHandleComponents;
use Capell\Admin\Support\Livewire\ContainWidgetRenderFailure;
use Capell\Admin\Tests\Feature\Filament\Widgets\Fixtures\ThrowingActionFixtureFilamentWidget;
use Capell\Admin\Tests\Feature\Filament\Widgets\Fixtures\ThrowingFixtureFilamentWidget;
use Capell\Admin\Tests\Feature\Filament\Widgets\Fixtures\ThrowingMountFixtureFilamentWidget;
use Capell\Admin\Tests\Feature\Filament\Widgets\Fixtures\ThrowingViewDataFixtureFilamentWidget;
use Capell\Admin\Tests\Feature\Filament\Widgets\Fixtures\UngatedFixtureFilamentWidget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\HandleComponents;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Auth::login(test()->createUserWithRole('super_admin'));
    Exceptions::fake();
});

it('shows a failed state for a widget that throws, reports it once and still renders the others', function (string $widget, string $message): void {
    Livewire::test($widget)
        ->assertOk()
        ->assertSee(__('capell-admin::dashboard.widget_failed'))
        ->assertDontSee($message);

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === $message);

    Livewire::test(UngatedFixtureFilamentWidget::class)
        ->assertOk()
        ->assertDontSee(__('capell-admin::dashboard.widget_failed'));
})->with([
    'while loading its figures' => [ThrowingFixtureFilamentWidget::class, 'The outside service is down.'],
    'from getViewData()' => [ThrowingViewDataFixtureFilamentWidget::class, 'The view data failed.'],
    'from mount()' => [ThrowingMountFixtureFilamentWidget::class, 'The mount failed.'],
]);

it('keeps the panel and says the action did not work when a widget action throws', function (): void {
    Livewire::test(ThrowingActionFixtureFilamentWidget::class)
        ->call('refreshFigures')
        ->assertOk()
        ->assertNotified(__('capell-admin::dashboard.widget_action_failed'))
        ->assertDontSee(__('capell-admin::dashboard.widget_failed'));

    Exceptions::assertReportedCount(1);
});

it('lets a missing record through as before', function (): void {
    Livewire::test(ThrowingActionFixtureFilamentWidget::class)
        ->call('openMissingRecord')
        ->assertNotFound();

    Exceptions::assertReported(ModelNotFoundException::class);
});

it('still contains render failures with this Livewire version', function (): void {
    expect(new ReflectionClass(HandleComponents::class)->hasMethod('getView'))->toBeTrue()
        ->and(resolve(HandleComponents::class))->toBeInstanceOf(ContainedHandleComponents::class);
});

it('forgets failed widgets when Livewire flushes its state between requests', function (): void {
    $widget = new ThrowingViewDataFixtureFilamentWidget;
    ContainWidgetRenderFailure::fail($widget, new RuntimeException('The view data failed.'));

    expect(ContainWidgetRenderFailure::hasFailed($widget))->toBeTrue();

    Livewire::flushState();

    expect(ContainWidgetRenderFailure::hasFailed($widget))->toBeFalse();
});
