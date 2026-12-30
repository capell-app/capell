<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Roles\Schemas;

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\ResourcePermissionPreset;
use Capell\Admin\Enums\RoleTemplate;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Support\Roles\HeldPermissionNames;
use Capell\Admin\Support\Roles\RolePermissionAreas;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Js;
use Livewire\Component as Livewire;
use LogicException;

/**
 * The role form's Resources tab as one preset per resource (None, View, Edit,
 * Full, or Custom when the ticks match none), grouped by sidebar area, with a
 * search box, plus the template picker and summary line above the tabs.
 *
 * Every field added here is kept out of the saved data: Shield saves each
 * remaining form value as a permission name, so only the checkbox lists may
 * reach it.
 */
final class RolePermissionPresetsSchema
{
    public const string TEMPLATE_FIELD = 'role_template';

    public const string SEARCH_FIELD = 'resource_search';

    public const string DETAILS_FIELD = 'show_permission_details';

    public static function templateAndSummary(): Section
    {
        return Section::make()
            ->schema([
                Select::make(self::TEMPLATE_FIELD)
                    ->label(__('capell-admin::role_editor.template_label'))
                    ->helperText(__('capell-admin::role_editor.template_help'))
                    ->options(RoleTemplate::options())
                    ->placeholder(__('capell-admin::role_editor.template_placeholder'))
                    ->native(false)
                    ->live()
                    ->dehydrated(false)
                    ->visibleOn('create')
                    ->afterStateUpdated(fn (?string $state, Set $set, Livewire $livewire) => self::applyTemplate(RoleTemplate::tryFrom((string) $state), $set, $livewire))
                    ->columnSpanFull(),
                Text::make(fn (Get $get): string => RolePermissionAreas::summary(self::presetsFromState($get)))
                    ->color('gray')
                    ->columnSpanFull(),
            ])
            ->columnSpanFull();
    }

    public static function resourcesTab(): Tab
    {
        return Tab::make('resources')
            ->label(__('filament-shield::filament-shield.resources'))
            ->visible(fn (): bool => Utils::isResourceTabEnabled())
            ->schema([
                TextInput::make(self::SEARCH_FIELD)
                    ->hiddenLabel()
                    ->placeholder(__('capell-admin::role_editor.search_placeholder'))
                    ->prefixIcon(Heroicon::MagnifyingGlass)
                    ->dehydrated(false)
                    ->columnSpanFull(),
                Toggle::make(self::DETAILS_FIELD)
                    ->label(__('capell-admin::role_editor.details_toggle'))
                    ->dehydrated(false)
                    ->columnSpanFull(),
                ...array_map(self::areaSection(...), RolePermissionAreas::grouped()),
            ]);
    }

    /** After the select-all toggle changes every list, show the preset each list now matches. */
    public static function syncPresetsFromTicks(Get $get, Set $set): void
    {
        foreach (RolePermissionAreas::grouped() as $group) {
            foreach ($group['entities'] as $entity) {
                $ticked = $get($entity['resourceFqcn']);
                $set(
                    RolePermissionAreas::presetField($entity['resourceFqcn']),
                    ResourcePermissionPreset::matching($entity['permissions'], is_array($ticked) ? $ticked : [])->value,
                );
            }
        }
    }

    public static function applyTemplate(?RoleTemplate $template, Set $set, Livewire $livewire): void
    {
        if (! $template instanceof RoleTemplate) {
            return;
        }

        foreach (RolePermissionAreas::grouped() as $group) {
            $preset = $template->presetFor($group['area']);

            foreach ($group['entities'] as $entity) {
                $set(RolePermissionAreas::presetField($entity['resourceFqcn']), $preset->value);
                $set($entity['resourceFqcn'], $preset->permissionNames($entity['permissions']));
            }
        }

        RoleResource::toggleSelectAllViaEntities($livewire, $set);
    }

    /**
     * @return array<string, ResourcePermissionPreset>
     */
    private static function presetsFromState(Get $get): array
    {
        $presets = [];

        foreach (RolePermissionAreas::grouped() as $group) {
            foreach ($group['entities'] as $entity) {
                $value = $get(RolePermissionAreas::presetField($entity['resourceFqcn']));
                $presets[$entity['resourceFqcn']] = ResourcePermissionPreset::tryFrom(is_string($value) ? $value : '') ?? ResourcePermissionPreset::None;
            }
        }

        return $presets;
    }

    /**
     * @param  array{area: mixed, label: string, staffOnly: bool, entities: list<array{resourceFqcn: string, label: string, permissions: array<string, array{key: string, label: string}>}>}  $group
     */
    private static function areaSection(array $group): Section
    {
        $labels = array_map(static fn (array $entity): string => mb_strtolower($entity['label']), $group['entities']);

        return Section::make($group['label'])
            ->collapsible()
            ->collapsed($group['staffOnly'])
            ->extraAttributes(['x-show' => self::searchMatches($labels)])
            ->schema(array_map(self::resourceRow(...), $group['entities']))
            ->columnSpanFull();
    }

    /**
     * @param  array{resourceFqcn: string, label: string, permissions: array<string, array{key: string, label: string}>}  $entity
     */
    private static function resourceRow(array $entity): Group
    {
        $resource = $entity['resourceFqcn'];
        $permissions = $entity['permissions'];
        $presetField = RolePermissionAreas::presetField($resource);

        return Group::make([
            ToggleButtons::make($presetField)
                ->label($entity['label'])
                ->options(ResourcePermissionPreset::options())
                // Custom only shows that the ticks match no preset; choosing it would do nothing.
                ->disableOptionWhen(fn (string $value): bool => $value === ResourcePermissionPreset::Custom->value)
                // A role whose ticks match no preset still saves: the shown value may be Custom.
                ->in(array_keys(ResourcePermissionPreset::options()))
                ->default(ResourcePermissionPreset::None->value)
                ->grouped()
                ->live()
                ->dehydrated(false)
                ->afterStateHydrated(function (ToggleButtons $component, ?Model $record, string $operation) use ($permissions): void {
                    if ($record instanceof Model && in_array($operation, ['edit', 'view'], true)) {
                        $component->state(ResourcePermissionPreset::matching($permissions, self::permissionNamesOn($record, $permissions))->value);
                    }
                })
                ->afterStateUpdated(function (?string $state, Set $set, Livewire $livewire) use ($resource, $permissions): void {
                    $preset = ResourcePermissionPreset::tryFrom((string) $state);

                    if ($preset === null || $preset === ResourcePermissionPreset::Custom) {
                        return;
                    }

                    $set($resource, $preset->permissionNames($permissions));
                    RoleResource::toggleSelectAllViaEntities($livewire, $set);
                })
                ->columnSpanFull(),
            // Shown by the one toggle above the areas. Hidden in the browser only, so every list is still saved.
            Group::make([self::checkboxList($entity, $presetField)])
                ->extraAttributes(['x-show' => "\$wire.data?.['" . self::DETAILS_FIELD . "'] ?? false"])
                ->columnSpanFull(),
        ])
            ->extraAttributes(['x-show' => self::searchMatches([mb_strtolower($entity['label'])])])
            ->columnSpanFull();
    }

    /**
     * @param  array{resourceFqcn: string, label: string, permissions: array<string, array{key: string, label: string}>}  $entity
     */
    private static function checkboxList(array $entity, string $presetField): CheckboxList
    {
        $checkboxList = RoleResource::getCheckBoxListComponentForResource($entity);

        throw_unless($checkboxList instanceof CheckboxList, LogicException::class, 'Shield returned no permission list for a resource.');

        return $checkboxList
            // The preset buttons replace the list's own select and deselect all.
            ->bulkToggleable(false)
            ->afterStateUpdated(function (?array $state, Set $set) use ($entity, $presetField): void {
                $set($presetField, ResourcePermissionPreset::matching($entity['permissions'], $state)->value);
            });
    }

    /**
     * What the role holds of one resource's permissions.
     *
     * @param  array<string, array{key: string, label: string}>  $permissions
     * @return list<string>
     */
    private static function permissionNamesOn(Model $role, array $permissions): array
    {
        return array_values(array_intersect(array_column($permissions, 'key'), array_keys(HeldPermissionNames::of($role))));
    }

    /**
     * Alpine expression for the search box: shown while the box is empty or any label contains its text.
     * It runs in the browser only, so no field is hidden on the server and every list is still saved.
     *
     * @param  list<string>  $labels  lowercased
     */
    private static function searchMatches(array $labels): string
    {
        $query = "(\$wire.data?.['" . self::SEARCH_FIELD . "'] ?? '').trim().toLowerCase()";

        return '!' . $query . ' || ' . Js::from($labels)->toHtml() . '.some((label) => label.includes(' . $query . '))';
    }
}
