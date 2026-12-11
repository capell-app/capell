<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Filament\Resources\Roles\Pages\ListRoles;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)->group('user');

it('never offers or lists the panel-user role, and keeps it on someone when their roles are saved', function (): void {
    test()->actingAsAdmin();
    $panelUser = Role::findOrCreate(Utils::getPanelUserRoleName(), 'web');
    $editor = Role::findOrCreate('editor', 'web');
    $person = test()->createUserWithRole([$panelUser->name, $editor->name]);

    Livewire::test(ListRoles::class)
        ->assertCanSeeTableRecords([$editor])
        ->assertCanNotSeeTableRecords([$panelUser]);

    Livewire::test(EditUser::class, ['record' => $person->getKey()])
        ->assertFormFieldExists('roles', fn ($field): bool => ! array_key_exists($panelUser->getKey(), $field->getOptions())
            && array_key_exists($editor->getKey(), $field->getOptions()))
        ->fillForm(['roles' => []])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($person->fresh()->getRoleNames()->all())->toBe([$panelUser->name]);
});
