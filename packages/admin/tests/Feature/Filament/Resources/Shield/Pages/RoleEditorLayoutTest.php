<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Capell\Admin\Filament\Resources\Roles\Pages\CreateRole;
use Capell\Admin\Filament\Resources\Roles\Pages\ListRoles;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Filament\Resources\Roles\Schemas\RolePermissionPresetsSchema;
use Capell\Admin\Support\Roles\RolePermissionAreas;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Resources\Resource;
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

it("lists the site's own groups by their names, after Capell's", function (string $name): void {
    $resource = new class extends Resource
    {
        public static string|UnitEnum|null $navigationGroup = null;

        protected static ?string $model = Site::class;

        protected static ?string $navigationLabel = 'Boats';
    };
    $resource::$navigationGroup = $name;
    $entities = FilamentShield::getResources() ?? [];
    $entities[$resource::class] = ['resourceFqcn' => $resource::class, 'model' => 'Site', 'modelFqcn' => Site::class, 'permissions' => ['ViewAny:Boat' => ['key' => 'ViewAny:Boat', 'label' => 'View any']]];
    FilamentShield::partialMock()->shouldReceive('getResources')->andReturn($entities);

    $groups = collect(RolePermissionAreas::grouped());
    $own = $groups->firstWhere('label', $name);

    expect($own)->not->toBeNull()
        ->and(array_column($own['entities'] ?? [], 'label'))->toBe(['Boats'])
        ->and($own['area'] ?? null)->toBeNull()
        ->and($groups->skipUntil(fn (array $group): bool => $group['label'] === 'Settings')->pluck('label'))->toContain($name);

    Livewire::test(CreateRole::class)->assertSee($name)->assertSee('Boats');
})->with(['a name' => 'Boat hire', 'a name of digits only' => '2027']);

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

it('shows the select-all hint and no raw permission counts on the tabs', function (): void {
    $html = Livewire::test(CreateRole::class)
        ->assertSee(__('capell-admin::generic.role_select_all_permissions_help'))
        ->html();

    expect($html)->not->toContain('Clearing this toggle removes')
        ->and($html)->not->toMatch('/fi-badge[^>]*>\s*\d{2,}\s*</');
});

it('labels the roles resource Roles in the sidebar', function (): void {
    expect(RoleResource::getNavigationLabel())->toBe('Roles');
});

it('saves exactly the ticked permissions when the individual permissions toggle is on', function (): void {
    $entity = RolePermissionAreas::grouped()[0]['entities'][0];
    $key = array_key_first($entity['permissions']);
    $name = $entity['permissions'][$key]['key'];

    Livewire::test(CreateRole::class)
        ->fillForm(['name' => 'detail_role'])
        ->set('data.' . RolePermissionPresetsSchema::DETAILS_FIELD, true)
        ->set('data.' . $entity['resourceFqcn'], [$name])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Role::query()->where('name', 'detail_role')->firstOrFail()->permissions->pluck('name')->all())->toBe([$name]);
});
