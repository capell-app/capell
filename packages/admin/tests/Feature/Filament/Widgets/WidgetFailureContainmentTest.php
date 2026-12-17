<?php

declare(strict_types=1);

use Capell\Admin\Tests\Feature\Filament\Widgets\Fixtures\ThrowingFixtureFilamentWidget;
use Capell\Admin\Tests\Feature\Filament\Widgets\Fixtures\UngatedFixtureFilamentWidget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('shows a failed state for a widget that throws, reports it and still renders the others', function (): void {
    Auth::login(test()->createUserWithRole('super_admin'));
    Exceptions::fake();

    Livewire::test(ThrowingFixtureFilamentWidget::class)
        ->assertOk()
        ->assertSee(__('capell-admin::dashboard.widget_failed'))
        ->assertDontSee('The outside service is down.');

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'The outside service is down.');

    Livewire::test(UngatedFixtureFilamentWidget::class)
        ->assertOk()
        ->assertDontSee(__('capell-admin::dashboard.widget_failed'));
});
