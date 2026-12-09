<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Admin\Enums\DashboardWidgetSectionEnum;
use Capell\Admin\Settings\AdminSettings;
use Closure;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Str;

class DashboardFilamentWidgetSettings extends Repeater
{
    /** @var array<array{key: string, label: string, group: string, description?: string|null, section?: DashboardWidgetSectionEnum, pinned?: bool}>|Closure */
    private array|Closure $widgets = [];

    private ?DashboardWidgetSectionEnum $section = null;

    private bool $pinnedOnly = false;

    protected function setUp(): void
    {
        parent::setUp();

        $repeaterHydrator = $this->afterStateHydrated;

        $this
            ->label(__('capell-admin::form.dashboard_widget_grid'))
            ->hint(__('capell-admin::form.dashboard_widget_grid_helper'))
            ->columnSpanFull()
            ->defaultItems(0)
            ->addable(false)
            ->deletable(false)
            ->reorderable()
            ->reorderableWithDragAndDrop()
            ->reorderableWithButtons(false)
            ->itemLabel(fn (array $state): string => $this->widgetLabel($state))
            ->schema([
                Hidden::make('key')
                    ->dehydrated(),
                Hidden::make('label')
                    ->dehydrated(false),
                Hidden::make('group')
                    ->dehydrated(false),
                Hidden::make('description')
                    ->dehydrated(false),
                TextEntry::make('description')
                    ->hiddenLabel()
                    ->visible(fn (Get $get): bool => filled($get('description')))
                    ->columnSpanFull(),
                Toggle::make('enabled')
                    ->label(__('capell-admin::form.dashboard_widget_enabled')),
            ])
            ->mutateDehydratedStateUsing(fn (mixed $state): mixed => self::orderByPosition($state))
            ->afterStateHydrated(function (DashboardFilamentWidgetSettings $component) use ($repeaterHydrator): void {
                $component->state($component->layoutState());

                if ($repeaterHydrator instanceof Closure) {
                    $component->evaluate($repeaterHydrator, [
                        'rawState' => $component->getRawState(),
                    ]);
                }
            });
    }

    /**
     * The dashboard follows the order the widgets were dragged into, so each
     * item's saved order is its position in the list.
     */
    public static function orderByPosition(mixed $state): mixed
    {
        if (! is_array($state)) {
            return $state;
        }

        $position = 0;

        return array_map(function (mixed $item) use (&$position): mixed {
            if (! is_array($item)) {
                return $item;
            }

            $item['order'] = ++$position;

            return $item;
        }, array_values($state));
    }

    public static function getDefaultName(): ?string
    {
        return 'widget_layout';
    }

    /**
     * One drag list per section (Content, Health, Marketing), in tabs, saved
     * under widget_layout keyed by section. A section with no widgets is hidden.
     *
     * @param  array<array{key: string, label: string, group: string, description?: string|null, section?: DashboardWidgetSectionEnum, pinned?: bool}>|Closure  $widgets
     */
    public static function sections(array|Closure $widgets): Group
    {
        return Group::make([
            self::make('pinned')
                ->label(__('capell-admin::form.dashboard_widgets_pinned'))
                ->hint(__('capell-admin::form.dashboard_widgets_pinned_helper'))
                ->widgets($widgets)
                ->pinned()
                ->hidden(fn (): bool => self::countIn($widgets, null) === 0),
            Tabs::make('dashboard_widget_sections')
                ->contained(false)
                ->tabs(array_map(
                    fn (DashboardWidgetSectionEnum $section): Tab => Tab::make($section->getLabel())
                        ->key('dashboard-widgets-' . $section->value)
                        ->badge(fn (): int => self::countIn($widgets, $section))
                        ->hidden(fn (): bool => self::countIn($widgets, $section) === 0)
                        ->schema([
                            self::make($section->value)
                                ->hiddenLabel()
                                ->widgets($widgets)
                                ->section($section),
                        ]),
                    DashboardWidgetSectionEnum::cases(),
                )),
        ])
            ->statePath('widget_layout')
            ->columnSpanFull();
    }

    /**
     * Widgets pinned to the top of the dashboard: listed so they can be turned
     * off, but not draggable, because their place does not change.
     */
    public function pinned(): static
    {
        $this->pinnedOnly = true;

        return $this->reorderable(false);
    }

    public function section(DashboardWidgetSectionEnum $section): static
    {
        $this->section = $section;

        return $this;
    }

    /**
     * @param  array<array{key: string, label: string, group: string, description?: string|null, section?: DashboardWidgetSectionEnum, pinned?: bool}>|Closure  $widgets
     */
    public function widgets(array|Closure $widgets): static
    {
        $this->widgets = $widgets;

        return $this;
    }

    /**
     * @return list<array{key: string, label: string, group: string, description: string|null, section: DashboardWidgetSectionEnum, pinned: bool}>
     */
    public function getWidgets(): array
    {
        $widgets = $this->evaluate($this->widgets);

        if (! is_array($widgets)) {
            return [];
        }

        return array_values(collect($widgets)
            ->filter(fn (mixed $widget): bool => is_array($widget)
                && isset($widget['key'], $widget['label'], $widget['group'])
                && is_string($widget['key'])
                && is_string($widget['label'])
                && is_string($widget['group']))
            ->map(fn (mixed $widget): array => [
                'key' => $widget['key'],
                'label' => $widget['label'],
                'group' => $widget['group'],
                'description' => is_string($widget['description'] ?? null) ? $widget['description'] : null,
                'section' => DashboardWidgetSectionEnum::resolve($widget['section'] ?? null),
                'pinned' => ($widget['pinned'] ?? false) === true,
            ])
            ->filter(fn (array $widget): bool => match (true) {
                $this->pinnedOnly => $widget['pinned'],
                $this->section instanceof DashboardWidgetSectionEnum => ! $widget['pinned'] && $widget['section'] === $this->section,
                default => true,
            })
            ->values()
            ->all());
    }

    /**
     * @return list<array{key: string, label: string, group: string, description: string|null, enabled: bool, order: int}>
     */
    public function layoutState(): array
    {
        $settings = resolve(AdminSettings::class);

        return array_values(collect($this->getWidgets())
            ->sortBy(
                fn (array $widget, int $index): string => sprintf(
                    '%020d-%020d',
                    $this->sortOrderFor($settings, $widget['key']),
                    $index,
                ),
            )
            ->map(fn (array $widget): array => [
                'key' => $widget['key'],
                'label' => $widget['label'],
                'group' => $widget['group'],
                'description' => $widget['description'],
                'enabled' => $settings->isWidgetEnabled($widget['key']),
                'order' => $this->sortOrderFor($settings, $widget['key']),
            ])
            ->values()
            ->all());
    }

    /**
     * How many widgets a list shows: the pinned ones for a null section, else the unpinned ones in that section.
     *
     * @param  array<mixed>|Closure  $widgets
     */
    private static function countIn(array|Closure $widgets, ?DashboardWidgetSectionEnum $section): int
    {
        $widgets = $widgets instanceof Closure ? $widgets() : $widgets;

        return collect(is_array($widgets) ? $widgets : [])
            ->filter(fn (mixed $widget): bool => is_array($widget) && (($widget['pinned'] ?? false) === true
                ? ! $section instanceof DashboardWidgetSectionEnum
                : DashboardWidgetSectionEnum::resolve($widget['section'] ?? null) === $section))
            ->count();
    }

    private function sortOrderFor(AdminSettings $settings, string $settingsKey): int
    {
        if (array_key_exists($settingsKey, $settings->widget_order)) {
            return $settings->sortOrderFor($settingsKey);
        }

        return AdminSettings::defaultWidgetOrder()[$settingsKey] ?? 999;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function widgetLabel(array $state): string
    {
        $label = is_string($state['label'] ?? null) ? $state['label'] : '';
        $group = is_string($state['group'] ?? null) ? $state['group'] : '';

        if ($label !== '' && $group !== '') {
            return sprintf('%s · %s', $label, Str::headline($group));
        }

        return $label !== '' ? $label : Str::headline((string) ($state['key'] ?? ''));
    }
}
