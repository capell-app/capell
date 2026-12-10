<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages;

use BackedEnum;
use Capell\Admin\Actions\BuildSettingsSchemaComponentsAction;
use Capell\Admin\Actions\Extensions\InstallExtensionBundleAction;
use Capell\Admin\Actions\Extensions\ResolveExtensionBundlesAction;
use Capell\Admin\Actions\ListExtensionManagementEntriesAction;
use Capell\Admin\Actions\PersistMissingSettingsDefaultsAction;
use Capell\Admin\Actions\SyncDashboardFilamentWidgetSettingsAction;
use Capell\Admin\Contracts\Extenders\ExtensionsPageExtender;
use Capell\Admin\Contracts\Extensions\ExtensionTableDataSource;
use Capell\Admin\Data\AdminZoneContextData;
use Capell\Admin\Data\Extensions\ExtensionBundleData;
use Capell\Admin\Enums\AdminZone;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\Concerns\CustomisesExtensionsDashboard;
use Capell\Admin\Filament\Concerns\HasCapellPageShield;
use Capell\Admin\Filament\Concerns\InteractsWithExtensionTableData;
use Capell\Admin\Filament\Pages\Extensions\Actions\MarketplaceSetupGuideAction;
use Capell\Admin\Filament\Pages\Extensions\Concerns\PreservesExtensionTablePosition;
use Capell\Admin\Filament\Pages\Extensions\Tables\ExtensionsTable;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionStatsOverviewFilamentWidget;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\AdminZoneRegistry;
use Capell\Admin\Support\Extensions\ExtensionsPageActionRegistry;
use Capell\Core\Contracts\SettingsContract;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\Resources\Concerns\HasTabs;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;
use Override;
use UnitEnum;

class ExtensionsPage extends Dashboard implements ExtensionTableDataSource, HasActions, HasTable
{
    use CustomisesExtensionsDashboard;
    use HasCapellPageShield;
    use HasTabs;
    use InteractsWithActions;
    use InteractsWithExtensionTableData;
    use InteractsWithTable;
    use PreservesExtensionTablePosition;

    public const string MANAGE_PERMISSION = 'Manage:ExtensionsPage';

    /** @var array<string, mixed>|null */
    #[Url(as: 'installed-extensionsFilters')]
    public ?array $tableFilters = null;

    #[Url]
    public ?string $manage = null;

    #[Url(as: 'tab')]
    public ?string $activeTab = null;

    #[Url]
    public ?string $surface = null;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::PuzzlePiece;

    protected static ?string $slug = 'extensions';

    protected static bool $shouldRegisterNavigation = true;

    protected static ?int $navigationSort = PHP_INT_MIN;

    protected string $view = 'capell-admin::filament.pages.extensions';

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) (__('capell-admin::navigation.extensions'));
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroupEnum::Settings;
    }

    #[Override]
    public static function getRoutePath(Panel $panel): string
    {
        return '/' . static::getSlug($panel);
    }

    public static function canManageExtensions(): bool
    {
        return auth()->user()?->can(self::MANAGE_PERMISSION) ?? false;
    }

    public function mount(): void
    {
        $packageName = $this->manage ?? request()->query('manage');
        $surface = $this->surface ?? request()->query('surface');

        if (! is_string($packageName) || ! is_string($surface) || ! $this->hasManagementSurface($packageName, $surface)) {
            return;
        }

        $this->mountAction('manageExtension', [
            'packageName' => $packageName,
            'surface' => $surface,
        ]);
    }

    public function extensionTableSearchTerm(): ?string
    {
        $filterSearch = $this->tableFilters['extension_filters']['search'] ?? null;

        if (is_string($filterSearch) && trim($filterSearch) !== '') {
            return trim($filterSearch);
        }

        $tableSearch = $this->tableSearch;

        return is_string($tableSearch) && trim($tableSearch) !== '' ? trim($tableSearch) : null;
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return __('capell-admin::generic.extensions');
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return __('capell-admin::generic.extensions_info');
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                ...resolve(AdminZoneRegistry::class)->resolve(
                    AdminZone::ExtensionsDashboardContentBefore,
                    AdminZoneContextData::extensionsDashboard($this, AdminZone::ExtensionsDashboardContentBefore),
                ),
                View::make('capell-admin::filament.pages.extensions.bundles')
                    ->viewData(fn (): array => ['bundles' => ResolveExtensionBundlesAction::run(), 'canManage' => self::canManageExtensions()]),
                ...($this->showsExtensionTiles() ? [] : [$this->getTabsContentComponent()]),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
                EmbeddedTable::make(),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
                ...resolve(AdminZoneRegistry::class)->resolve(
                    AdminZone::ExtensionsDashboardContentAfter,
                    AdminZoneContextData::extensionsDashboard($this, AdminZone::ExtensionsDashboardContentAfter),
                ),
            ]);
    }

    public function table(Table $table): Table
    {
        return ExtensionsTable::configure($table)
            ->heading(null)
            ->description(null)
            ->extraAttributes(['data-tour-id' => 'welcome-tour-extensions'])
            ->queryStringIdentifier('installed-extensions');
    }

    #[Override]
    public function getColumns(): array
    {
        return ['default' => 1, '@3xl' => 12, '!@lg' => 12];
    }

    #[Override]
    public function getHeaderWidgetsColumns(): array
    {
        return $this->getColumns();
    }

    /**
     * @return array<class-string<Widget>|WidgetConfiguration>
     */
    #[Override]
    public function getWidgets(): array
    {
        return [];
    }

    /** @return array<int, Htmlable|string> */
    public function getBeforeTableContent(): array
    {
        return collect(app()->tagged(ExtensionsPageExtender::TAG))
            ->flatMap(fn (ExtensionsPageExtender $extender): array => $extender->getBeforeTableContent($this))
            ->all();
    }

    /**
     * All, Installed, Not installed and Update available, with counts. The tiles above the
     * list select them through the `tab` query value; the tab bar shows only when someone
     * has switched the tiles off. The table reads the active tab when it lists records.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $records = collect($this->getExtensionsData());
        $installedCount = $records->where('installed', true)->count();
        $updatesCount = $records->where('installed', true)->where('updateAvailable', true)->count();

        return [
            'all' => Tab::make(__('capell-admin::generic.extensions_tab_all'))
                ->badge((string) $records->count()),
            'installed' => Tab::make(__('capell-admin::generic.extensions_tab_installed'))
                ->badge((string) $installedCount),
            'uninstalled' => Tab::make(__('capell-admin::generic.extensions_tab_uninstalled'))
                ->badge((string) ($records->count() - $installedCount)),
            'updates' => Tab::make(__('capell-admin::generic.extensions_tab_updates'))
                ->badge((string) $updatesCount),
        ];
    }

    public function activeExtensionTab(): string
    {
        return in_array($this->activeTab, ExtensionStatsOverviewFilamentWidget::FILTER_TILES, true) ? $this->activeTab : 'all';
    }

    /** The tiles replace the tab bar unless someone has switched them off in the dashboard settings. */
    public function showsExtensionTiles(): bool
    {
        return ExtensionStatsOverviewFilamentWidget::canView();
    }

    /**
     * Installs every package of one bundle that this site already has, then reloads the screen.
     * Packages Composer has to add first are listed with the command to run instead.
     */
    public function installBundleAction(): Action
    {
        return Action::make('installBundle')
            ->label(__('capell-admin::generic.extension_bundles_install'))
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => __('capell-admin::generic.extension_bundles_install_heading', [
                'bundle' => ResolveExtensionBundlesAction::make()->find((string) ($arguments['bundle'] ?? ''))->label ?? '',
            ]))
            ->authorize(fn (): bool => self::canManageExtensions())
            ->action(function (array $arguments): void {
                abort_unless(self::canManageExtensions(), 403);

                $bundle = ResolveExtensionBundlesAction::make()->find((string) ($arguments['bundle'] ?? ''));
                if (! $bundle instanceof ExtensionBundleData) {
                    return;
                }

                $installed = InstallExtensionBundleAction::run($bundle);

                $notification = Notification::make('extension-bundle-installed')
                    ->title(trans_choice('capell-admin::generic.extension_bundles_installed', $installed, ['bundle' => $bundle->label, 'count' => $installed]))
                    ->success();

                // Packages Composer still has to add keep the notification open with the command to run.
                if ($bundle->downloadCommand() !== null) {
                    $notification
                        ->body(__('capell-admin::generic.extension_bundles_download_body', ['command' => $bundle->downloadCommand()]))
                        ->persistent();
                }

                $notification->send();

                $this->redirect(self::getUrl(), navigate: false);
            });
    }

    public function manageExtensionAction(): Action
    {
        return Action::make('manageExtension')
            ->label(__('capell-admin::button.manage_extension'))
            ->icon(Heroicon::OutlinedCog6Tooth)
            ->slideOver()
            ->modalWidth(Width::ScreenLarge)
            ->authorize(fn (): bool => self::canManageExtensions())
            ->modalSubmitActionLabel(__('capell-admin::button.settings.save'))
            ->modalCancelActionLabel(__('capell-admin::button.cancel'))
            ->modalHeading(fn (Action $action): string => $this->managementHeading($action))
            ->schema(fn (Schema $schema, Action $action): array => $this->managementSchema($schema, $action))
            ->fillForm(fn (Action $action): array => $this->managementFormData($action))
            ->action(function (array $data, Action $action): void {
                $this->saveManagementSurface($data, $action);
            });
    }

    /**
     * @return array<class-string<Widget>|WidgetConfiguration>
     */
    #[Override]
    protected function getHeaderWidgets(): array
    {
        SyncDashboardFilamentWidgetSettingsAction::run(persist: false);

        return array_map(
            $this->withExtensionTileState(...),
            $this->configuredDashboardFilamentWidgets(resolve(AdminZoneRegistry::class)->resolve(
                AdminZone::ExtensionsDashboardHeaderWidgets,
                AdminZoneContextData::extensionsDashboard($this, AdminZone::ExtensionsDashboardHeaderWidgets),
            )),
        );
    }

    /**
     * @return array<int, Action|ActionGroup>
     */
    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            MarketplaceSetupGuideAction::make(),
            ...resolve(AdminZoneRegistry::class)->resolve(
                AdminZone::ExtensionsDashboardHeaderActions,
                AdminZoneContextData::extensionsDashboard($this, AdminZone::ExtensionsDashboardHeaderActions),
            ),
            ActionGroup::make([
                ...resolve(ExtensionsPageActionRegistry::class)->headerActionGroupActions($this),
                $this->customiseExtensionsDashboardAction(),
            ])
                ->icon(Heroicon::OutlinedEllipsisVertical)
                ->tooltip(__('capell-admin::generic.actions'))
                ->color('gray'),
        ];
    }

    /**
     * The tiles get the selected filter and their counts from the page, which already holds
     * the entries it lists, so the widget does not build them a second time.
     *
     * @param  class-string<Widget>|WidgetConfiguration  $widget
     * @return class-string<Widget>|WidgetConfiguration
     */
    private function withExtensionTileState(string|WidgetConfiguration $widget): string|WidgetConfiguration
    {
        if ($this->normalizeDashboardWidgetClass($widget) !== ExtensionStatsOverviewFilamentWidget::class) {
            return $widget;
        }

        $activeTab = $this->activeExtensionTab();

        return ExtensionStatsOverviewFilamentWidget::make([
            ...($widget instanceof WidgetConfiguration ? $widget->getProperties() : []),
            'activeTab' => $activeTab === 'all' ? null : $activeTab,
            'tileCounts' => ExtensionStatsOverviewFilamentWidget::countTiles(ListExtensionManagementEntriesAction::run()),
        ]);
    }

    /**
     * @param  list<class-string<Widget>|WidgetConfiguration>  $widgets
     * @return list<class-string<Widget>|WidgetConfiguration>
     */
    private function configuredDashboardFilamentWidgets(array $widgets): array
    {
        $settings = resolve(AdminSettings::class);

        return array_values(collect($widgets)
            ->filter(function (string|WidgetConfiguration $widget) use ($settings): bool {
                $widgetClass = $this->normalizeDashboardWidgetClass($widget);

                if (! method_exists($widgetClass, 'settingsKey')) {
                    return true;
                }

                $settingsKey = $widgetClass::settingsKey();

                return ! is_string($settingsKey)
                    || $settingsKey === ''
                    || $settings->isWidgetEnabled($settingsKey);
            })
            ->sortBy(fn (string|WidgetConfiguration $widget, int $index): string => sprintf(
                '%020d-%020d',
                $this->widgetSortOrder($settings, $this->normalizeDashboardWidgetClass($widget)),
                $index,
            ))
            ->values()
            ->all());
    }

    /** @param class-string<Widget>|WidgetConfiguration $widget */
    private function normalizeDashboardWidgetClass(string|WidgetConfiguration $widget): string
    {
        return $widget instanceof WidgetConfiguration ? $widget->widget : $widget;
    }

    private function widgetSortOrder(AdminSettings $settings, string $widgetClass): int
    {
        if (! method_exists($widgetClass, 'settingsKey')) {
            return 999;
        }

        $settingsKey = $widgetClass::settingsKey();

        if (! is_string($settingsKey) || $settingsKey === '') {
            return 999;
        }

        return $settings->widget_order[$settingsKey]
            ?? AdminSettings::defaultWidgetOrder()[$settingsKey]
            ?? 999;
    }

    private function hasManagementSurface(string $packageName, string $settingsGroup): bool
    {
        return $this->managementSurfaceRecord($packageName, $settingsGroup) !== null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function managementSurfaceRecord(string $packageName, string $settingsGroup): ?array
    {
        $record = collect($this->getExtensionsData())
            ->firstWhere('packageName', $packageName);

        if (! is_array($record)) {
            return null;
        }

        $surface = collect(is_array($record['managementSurfaces'] ?? null) ? $record['managementSurfaces'] : [])
            ->first(fn (mixed $surface): bool => is_array($surface)
                && ($surface['type'] ?? null) === 'settings'
                && ($surface['settingsGroup'] ?? null) === $settingsGroup);

        return is_array($surface) ? $surface : null;
    }

    private function managementHeading(Action $action): string
    {
        $surface = $this->surfaceFromAction($action);

        return is_string($surface['label'] ?? null) && $surface['label'] !== ''
            ? $surface['label']
            : __('capell-admin::button.manage_extension');
    }

    /**
     * @return array<int, mixed>
     */
    private function managementSchema(Schema $schema, Action $action): array
    {
        $settingsGroup = $this->settingsGroupFromAction($action);

        if ($settingsGroup === null) {
            return [];
        }

        return collect(resolve(SettingsSchemaRegistry::class)->getSchemas($settingsGroup))
            ->flatMap(fn (string $schemaClass): array => BuildSettingsSchemaComponentsAction::run($schemaClass, $schema))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function managementFormData(Action $action): array
    {
        $settingsClass = $this->managementSettingsClass($action);

        if ($settingsClass === null) {
            return [];
        }

        return resolve($settingsClass)->toArray();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function saveManagementSurface(array $data, Action $action): void
    {
        abort_unless(self::canManageExtensions(), 403);

        $settingsClass = $this->managementSettingsClass($action);

        if ($settingsClass === null) {
            return;
        }

        PersistMissingSettingsDefaultsAction::run($settingsClass);

        $settings = resolve($settingsClass);
        $settings->fill($data);
        $settings->save();

        Notification::make('extension-management-saved')
            ->title(__('capell-admin::message.settings_saved'))
            ->success()
            ->send();
    }

    /**
     * @return class-string<SettingsContract>|null
     */
    private function managementSettingsClass(Action $action): ?string
    {
        $settingsGroup = $this->settingsGroupFromAction($action);

        if ($settingsGroup === null) {
            return null;
        }

        $settingsClass = resolve(SettingsSchemaRegistry::class)->getSettingsClass($settingsGroup);

        return is_string($settingsClass) && is_a($settingsClass, SettingsContract::class, true)
            ? $settingsClass
            : null;
    }

    private function settingsGroupFromAction(Action $action): ?string
    {
        $surface = $this->surfaceFromAction($action);
        $settingsGroup = $surface['settingsGroup'] ?? null;

        return is_string($settingsGroup) && $settingsGroup !== '' ? $settingsGroup : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function surfaceFromAction(Action $action): array
    {
        $arguments = $action->getArguments();
        $packageName = $arguments['packageName'] ?? null;
        $surface = $arguments['surface'] ?? null;

        if (! is_string($packageName) || ! is_string($surface)) {
            return [];
        }

        return $this->managementSurfaceRecord($packageName, $surface) ?? [];
    }
}
