<?php

declare(strict_types=1);

use Capell\Admin\Data\ImportEntryData;
use Capell\Admin\Filament\Actions\ImportHeaderAction;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\Sites\Pages\ListSites;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\ImportEntryRegistry;
use Filament\Actions\Action;

it('offers no import menu when no importer is registered for the list', function (): void {
    app()->instance(ImportEntryRegistry::class, new ImportEntryRegistry);
    bindAdminSettingsForImportHeaderActionTest();

    $actionGroup = ImportHeaderAction::make(ListPages::class);

    expect($actionGroup->isVisible())->toBeFalse()
        ->and($actionGroup->getFlatActions())->toBe([]);
});

it('lists the registered import entries', function (): void {
    $registry = new ImportEntryRegistry;
    $registry->register(new ImportEntryData(
        key: 'pages',
        labelKey: 'capell-admin::exchanger.import_pages',
        descriptionKey: null,
        icon: 'heroicon-o-document-arrow-up',
        sort: 10,
        pageClasses: [ListPages::class],
        actionFactory: fn (): Action => Action::make('importPages'),
    ));

    app()->instance(ImportEntryRegistry::class, $registry);
    bindAdminSettingsForImportHeaderActionTest();

    $actions = ImportHeaderAction::make(ListPages::class)->getFlatActions();

    expect(array_keys($actions))->toBe(['importPages'])
        ->and($actions['importPages']->getLabel())->toBe(__('capell-admin::exchanger.import_pages'))
        ->and($actions['importPages']->getIcon())->toBe('heroicon-o-document-arrow-up');
});

it('hides when import export is disabled or registered entries are unauthorized', function (): void {
    app()->instance(ImportEntryRegistry::class, new ImportEntryRegistry);
    bindAdminSettingsForImportHeaderActionTest(enableImportExport: false);

    expect(ImportHeaderAction::make(ListPages::class)->isVisible())->toBeFalse();

    $registry = new ImportEntryRegistry;
    $registry->register(new ImportEntryData(
        key: 'sites',
        labelKey: 'capell-admin::exchanger.import_sites',
        descriptionKey: null,
        icon: 'heroicon-o-building-office',
        sort: 10,
        pageClasses: [ListSites::class],
        actionFactory: fn (): Action => Action::make('importSites'),
        authorize: fn (): bool => false,
    ));

    app()->instance(ImportEntryRegistry::class, $registry);
    bindAdminSettingsForImportHeaderActionTest();

    expect(ImportHeaderAction::make(ListSites::class)->isVisible())->toBeFalse();
});

function bindAdminSettingsForImportHeaderActionTest(bool $enableImportExport = true): void
{
    $settings = new AdminSettings;
    $settings->enable_import_export = $enableImportExport;

    app()->instance(AdminSettings::class, $settings);
}
