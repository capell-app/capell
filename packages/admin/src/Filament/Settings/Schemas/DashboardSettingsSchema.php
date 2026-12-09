<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Settings\Schemas;

use Capell\Admin\Actions\RestoreMainDashboardLayoutAction;
use Capell\Admin\Actions\SyncDashboardFilamentWidgetSettingsAction;
use Capell\Admin\Contracts\DashboardSettingsContributor;
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Enums\DashboardWidgetSectionEnum;
use Capell\Admin\Enums\FilamentWidgetEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Components\Forms\DashboardFilamentWidgetSettings;
use Capell\Admin\Filament\Contracts\HasSchema;
use Capell\Admin\Support\Dashboard\DashboardFilamentWidgetRegistry;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Override;
use ReflectionMethod;

final class DashboardSettingsSchema implements HasSchema
{
    /**
     * Build the Filament form components for the Dashboard Settings page section.
     *
     * @return list<Component>
     */
    #[Override]
    public static function make(Schema $schema): array
    {
        SyncDashboardFilamentWidgetSettingsAction::run(persist: false);

        $contributed = self::allContributedKeys(DashboardEnum::Main);

        return [
            Section::make(__('capell-admin::form.dashboard_widget_grid'))
                ->columnSpanFull()
                ->description(__('capell-admin::form.dashboard_widget_grid_helper'))
                ->headerActions([
                    Action::make('restoreMainDashboardLayout')
                        ->label(__('capell-admin::form.restore_main_dashboard_layout'))
                        ->requiresConfirmation()
                        ->modalDescription(__('capell-admin::form.restore_main_dashboard_layout_help'))
                        ->action(fn (Set $set) => $set('widget_layout', RestoreMainDashboardLayoutAction::run())),
                ])
                ->schema([
                    DashboardFilamentWidgetSettings::sections($contributed),
                ]),
            Section::make(__('capell-admin::form.dashboard_widget_settings'))
                ->columnSpanFull()
                ->description(__('capell-admin::form.dashboard_widget_settings_helper'))
                ->schema([
                    TextInput::make('my_work_queue_limit')
                        ->label(__('capell-admin::form.my_work_queue_limit'))
                        ->helperText(__('capell-admin::form.my_work_queue_limit_helper'))
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(100),
                    TextInput::make('recently_published_limit')
                        ->label(__('capell-admin::form.recently_published_limit'))
                        ->helperText(__('capell-admin::form.recently_published_limit_helper'))
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(100),
                    TextInput::make('cache_health_refresh_interval_seconds')
                        ->label(__('capell-admin::form.cache_health_refresh_interval_seconds'))
                        ->helperText(__('capell-admin::form.cache_health_refresh_interval_seconds_helper'))
                        ->numeric()
                        ->minValue(5)
                        ->maxValue(3600)
                        ->suffix(__('capell-admin::form.seconds')),
                    TextInput::make('ai_orchestrator_spend_window_days')
                        ->label(__('capell-admin::form.ai_orchestrator_spend_window_days'))
                        ->helperText(__('capell-admin::form.ai_orchestrator_spend_window_days_helper'))
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(365)
                        ->suffix(__('capell-admin::form.days')),
                    Toggle::make('analytics_collection_enabled')
                        ->label(__('capell-admin::form.analytics_collection_enabled'))
                        ->helperText(__('capell-admin::form.analytics_collection_enabled_helper')),
                    Toggle::make('analytics_search_collection_enabled')
                        ->label(__('capell-admin::form.analytics_search_collection_enabled'))
                        ->helperText(__('capell-admin::form.analytics_search_collection_enabled_helper')),
                    TextInput::make('analytics_activity_retention_days')
                        ->label(__('capell-admin::form.analytics_activity_retention_days'))
                        ->helperText(__('capell-admin::form.analytics_activity_retention_days_helper'))
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(7)
                        ->suffix(__('capell-admin::form.days')),
                    TextInput::make('analytics_refresh_interval_seconds')
                        ->label(__('capell-admin::form.analytics_refresh_interval_seconds'))
                        ->helperText(__('capell-admin::form.analytics_refresh_interval_seconds_helper'))
                        ->numeric()
                        ->minValue(5)
                        ->maxValue(3600)
                        ->suffix(__('capell-admin::form.seconds')),
                    TextInput::make('analytics_default_period_days')
                        ->label(__('capell-admin::form.analytics_default_period_days'))
                        ->helperText(__('capell-admin::form.analytics_default_period_days_helper'))
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(365)
                        ->suffix(__('capell-admin::form.days')),
                    TextInput::make('analytics_top_n_limit')
                        ->label(__('capell-admin::form.analytics_top_n_limit'))
                        ->helperText(__('capell-admin::form.analytics_top_n_limit_helper'))
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(100),
                ])
                ->columns(2),
        ];
    }

    /**
     * Aggregate widget metadata declared by every contributor tagged on the container.
     *
     * @return list<array{key: string, label: string, group: string, description: string|null, section: DashboardWidgetSectionEnum, pinned: bool}>
     */
    public static function allContributedKeys(?DashboardEnum $dashboard = null): array
    {
        /** @var iterable<DashboardSettingsContributor> $contributors */
        $contributors = app()->tagged(DashboardSettingsContributor::TAG);

        $byKey = [];
        foreach ($contributors as $contributor) {
            foreach ($contributor->settingsKeys() as $entry) {
                $existingDescription = $byKey[$entry['key']]['description'] ?? null;
                $byKey[$entry['key']] = $entry;  // last write wins — contributors loaded later win, which matches Laravel's container tag priority

                if (! isset($entry['description']) && is_string($existingDescription)) {
                    $byKey[$entry['key']]['description'] = $existingDescription;
                }
            }
        }

        foreach (CapellAdmin::getOverviewStatSettings() as $entry) {
            $byKey[$entry['key']] = $entry;
        }

        $widgetClassesByKey = self::widgetClassesBySettingsKey($dashboard);
        $dashboardGroup = $dashboard instanceof DashboardEnum
            ? str($dashboard->value)->replace('_', ' ')->headline()->toString()
            : 'Dashboard';

        foreach ($widgetClassesByKey as $settingsKey => $widgetClass) {
            $byKey[$settingsKey] ??= [
                'key' => $settingsKey,
                'label' => self::labelFor($widgetClass),
                'group' => $dashboardGroup,
            ];
        }

        $entries = collect($byKey);

        if ($dashboard instanceof DashboardEnum) {
            $entries = $entries->filter(fn (array $entry): bool => isset($widgetClassesByKey[$entry['key']]));
        }

        return array_values($entries
            ->map(fn (array $entry): array => [
                'key' => $entry['key'],
                'label' => $entry['label'],
                'group' => $entry['group'],
                'description' => self::descriptionFor([
                    'key' => $entry['key'],
                    'label' => $entry['label'],
                    'group' => $entry['group'],
                    'description' => $entry['description'] ?? null,
                ], $widgetClassesByKey[$entry['key']] ?? null),
                'section' => DashboardWidgetSectionEnum::resolve($entry['section'] ?? null, $widgetClassesByKey[$entry['key']] ?? null),
                'pinned' => isset($widgetClassesByKey[$entry['key']]) && DashboardFilamentWidgetRegistry::isPinned($widgetClassesByKey[$entry['key']]),
            ])
            ->values()
            ->all());
    }

    /**
     * @return array<string, class-string>
     */
    private static function widgetClassesBySettingsKey(?DashboardEnum $dashboard = null): array
    {
        $dashboards = $dashboard instanceof DashboardEnum
            ? [$dashboard]
            : DashboardEnum::cases();

        $enumWidgets = ! $dashboard instanceof DashboardEnum || $dashboard === DashboardEnum::Main
            ? collect(FilamentWidgetEnum::cases())->map(fn (FilamentWidgetEnum $widgetEnum): string => $widgetEnum->value)
            : collect();

        return collect()
            ->merge($enumWidgets)
            ->merge(collect($dashboards)->flatMap(fn (DashboardEnum $dashboard): array => CapellAdmin::getDashboardFilamentWidgets($dashboard)))
            ->filter(fn (string $widgetClass): bool => class_exists($widgetClass) && method_exists($widgetClass, 'settingsKey'))
            ->mapWithKeys(function (string $widgetClass): array {
                try {
                    $settingsKey = $widgetClass::settingsKey();
                } catch (Exception) {
                    return [];
                }

                return is_string($settingsKey) && $settingsKey !== ''
                    ? [$settingsKey => $widgetClass]
                    : [];
            })
            ->all();
    }

    /**
     * @param  class-string  $widgetClass
     */
    private static function labelFor(string $widgetClass): string
    {
        if (method_exists($widgetClass, 'getHeading')) {
            try {
                $heading = (new $widgetClass)->getHeading();

                if (is_string($heading) && $heading !== '') {
                    return $heading;
                }
            } catch (Exception) {
                // Widget headings may require an initialized Filament request; use the class-name fallback below.
            }
        }

        return str(class_basename($widgetClass))->replace('Widget', '')->headline()->toString();
    }

    /**
     * @param  array{key: string, label: string, group: string, description?: string|null}  $entry
     * @param  class-string|null  $widgetClass
     */
    private static function descriptionFor(array $entry, ?string $widgetClass): ?string
    {
        if (is_string($entry['description'] ?? null) && $entry['description'] !== '') {
            return $entry['description'];
        }

        if ($widgetClass === null || ! method_exists($widgetClass, 'getDescription')) {
            return null;
        }

        $method = new ReflectionMethod($widgetClass, 'getDescription');
        if (! $method->isStatic()) {
            return null;
        }

        try {
            $description = $widgetClass::getDescription();
        } catch (Exception) {
            return null;
        }

        return is_string($description) && $description !== '' ? $description : null;
    }
}
