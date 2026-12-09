<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Roles\Pages\CreateRole;
use Capell\Admin\Filament\Resources\Roles\Pages\ListRoles;
use Capell\Admin\Support\Roles\RolePermissionAreas;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('shows each resource under its sidebar group with the label the sidebar uses', function (): void {
    $groups = RolePermissionAreas::grouped();
    $labels = array_merge(...array_map(static fn (array $group): array => array_column($group['entities'], 'label'), $groups));

    expect($labels)->toContain('Media', 'Pages', 'Redirects')
        ->and(array_filter($labels, static fn (string $label): bool => $label !== ucfirst($label)))->toBe([]);

    $page = Livewire::test(CreateRole::class);

    foreach ($groups as $group) {
        $page->assertSee($group['label']);
    }

    $page->assertSee('Website')->assertSee('Design')->assertSee('Redirects');
});

it('does not repeat a Customise heading for every resource', function (): void {
    Livewire::test(CreateRole::class)->assertDontSee('Customise');
});

it('offers one toggle to choose individual permissions instead', function (): void {
    Livewire::test(CreateRole::class)->assertSee('Choose individual permissions');
});

it('hides the guard name field but still saves the web guard', function (): void {
    Livewire::test(CreateRole::class)
        ->assertFormFieldExists('guard_name', fn (Field $field): bool => $field instanceof Hidden)
        ->fillForm(['name' => 'plain_role'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Role::query()->where('name', 'plain_role')->value('guard_name'))->toBe('web');
});

it('hides the guard name column on the roles list', function (): void {
    Role::findOrCreate('content_manager', 'web');

    Livewire::test(ListRoles::class)
        ->assertTableColumnDoesNotExist('guard_name')
        ->assertTableColumnExists('name');
});

it('keeps the select-all hint to one short line and drops the tab counts', function (): void {
    $html = Livewire::test(CreateRole::class)
        ->assertSee(__('capell-admin::generic.role_select_all_permissions_help'))
        ->html();

    expect(mb_strlen(__('capell-admin::generic.role_select_all_permissions_help')))->toBeLessThan(80)
        ->and($html)->not->toContain('Clearing this toggle removes')
        ->and($html)->not->toMatch('/fi-badge[^>]*>\s*\d{2,}\s*</');
});
