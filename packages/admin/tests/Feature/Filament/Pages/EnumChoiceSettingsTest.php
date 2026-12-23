<?php

declare(strict_types=1);

use Capell\Admin\Actions\PersistMissingSettingsDefaultsAction;
use Capell\Admin\Data\Extensions\ExtensionManagementSurfaceData;
use Capell\Admin\Enums\SidebarCollapseEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Widgets\Extensions\InstalledExtensionsFilamentWidget;
use Capell\Admin\Tests\Fixtures\Autoload\AbstractPackageSettingsPageTestPage;
use Capell\Admin\Tests\Fixtures\Autoload\EnumChoiceSettings;
use Capell\Admin\Tests\Fixtures\Autoload\EnumChoiceSettingsSchema;
use Capell\Core\Enums\RedirectStatusCodeEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    foreach (['View:ExtensionsPage', ExtensionsPage::MANAGE_PERMISSION] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:ExtensionsPage', ExtensionsPage::MANAGE_PERMISSION);

    CapellCore::registerPackage(name: 'vendor/enum-extension', version: '1.0.0');
    CapellCore::forcePackageInstalled('vendor/enum-extension');

    $registry = resolve(SettingsSchemaRegistry::class);
    $registry->removeGroup('abstract-page-test');
    $registry->registerSettingsClass('abstract-page-test', EnumChoiceSettings::class);
    $registry->register('abstract-page-test', EnumChoiceSettingsSchema::class);
    CapellAdmin::registerExtensionManagementSurface(ExtensionManagementSurfaceData::settings(
        packageName: 'vendor/enum-extension',
        label: 'Enum settings',
        settingsGroup: 'abstract-page-test',
    ));
    PersistMissingSettingsDefaultsAction::run(EnumChoiceSettings::class);
});

afterEach(fn () => resolve(SettingsSchemaRegistry::class)->removeGroup('abstract-page-test'));

it('stores the value of an enum choice, whichever settings form saves it', function (Closure $open, string $save): void {
    $form = $open()->fillForm([
        'text_choice' => 'collapsible',
        'number_choice' => 302,
        'list_choice' => ['none', 'collapsible'],
        'enum_choice' => 'collapsible',
    ]);
    assert($form instanceof Testable);
    $save === 'save' ? $form->call('save') : $form->callMountedAction();
    $form->assertHasNoErrors();

    $stored = SettingsProperty::query()->where('group', 'abstract-page-test')->pluck('payload', 'name')
        ->map(static fn (string $payload): mixed => json_decode($payload, true));

    expect($stored->all())->toMatchArray([
        'text_choice' => 'collapsible',
        'number_choice' => 302,
        'list_choice' => ['none', 'collapsible'],
        'enum_choice' => 'collapsible',
    ]);

    app()->forgetInstance(EnumChoiceSettings::class);

    expect(resolve(EnumChoiceSettings::class)->enum_choice)->toBe(SidebarCollapseEnum::Collapsible);
    $open()->assertSchemaStateSet([
        'text_choice' => SidebarCollapseEnum::Collapsible,
        'number_choice' => RedirectStatusCodeEnum::Temporary,
    ]);
})->with([
    'the extensions table' => [
        fn (): Testable => Livewire::test(InstalledExtensionsFilamentWidget::class)->mountTableAction('manageExtension', 'vendor/enum-extension'),
        'action',
    ],
    'a link to the extensions page' => [
        fn (): Testable => Livewire::withQueryParams(['manage' => 'vendor/enum-extension', 'surface' => 'abstract-page-test'])->test(ExtensionsPage::class),
        'action',
    ],
    'the settings page of an extension' => [
        fn (): Testable => Livewire::test(AbstractPackageSettingsPageTestPage::class),
        'save',
    ],
]);
