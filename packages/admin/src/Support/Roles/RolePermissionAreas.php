<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Roles;

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\ResourcePermissionPreset;
use Capell\Admin\Support\Embedded\CapellScreen;
use Capell\Admin\Support\Navigation\NavigationGroupResolver;
use Illuminate\Support\Arr;
use Throwable;
use UnitEnum;

/**
 * The role form's resources, grouped by the sidebar area each resource sits
 * in, and the one-line summary of what a role can do in each area.
 */
final class RolePermissionAreas
{
    /** Areas only the people running the site use; their sections start collapsed, as do those of the site's own groups. */
    public const array STAFF_ONLY = [NavigationGroupEnum::Settings, NavigationGroupEnum::Developer];

    /**
     * Shield resource entities by area, in sidebar order: Capell's groups, then the
     * site's own by name, with resources outside the sidebar groups last.
     *
     * @return list<array{area: ?NavigationGroupEnum, label: string, staffOnly: bool, entities: list<array{resourceFqcn: string, label: string, permissions: array<string, array{key: string, label: string}>}>}>
     */
    public static function grouped(): array
    {
        $byArea = [];
        $byOwnGroup = [];

        foreach (FilamentShield::getResources() ?? [] as $entity) {
            $resource = (string) $entity['resourceFqcn'];
            $area = self::areaFor($resource);
            $described = [
                'resourceFqcn' => $resource,
                'label' => self::resourceLabel($resource, (string) $entity['model']),
                'permissions' => $entity['permissions'],
            ];

            if (is_string($area)) {
                // The name is kept as a value too: as a key, PHP turns one of digits only, such as a year, into a number.
                $byOwnGroup[$area]['name'] = $area;
                $byOwnGroup[$area]['entities'][] = $described;
            } else {
                $byArea[$area->value ?? ''][] = $described;
            }
        }

        uksort($byOwnGroup, strcasecmp(...));

        $groups = [];

        foreach (NavigationGroupEnum::cases() as $area) {
            $groups[] = self::group($area, $area->getLabel(), in_array($area, self::STAFF_ONLY, true), $byArea[$area->value] ?? []);
        }

        foreach ($byOwnGroup as ['name' => $name, 'entities' => $entities]) {
            $groups[] = self::group(null, $name, true, $entities);
        }

        $groups[] = self::group(null, (string) __('capell-admin::role_editor.other_area'), true, $byArea[''] ?? []);

        return array_values(array_filter($groups, static fn (array $group): bool => $group['entities'] !== []));
    }

    /** @return array<string, array{key: string, label: string}> */
    public static function permissionsFor(string $resource): array
    {
        foreach (FilamentShield::getResources() ?? [] as $entity) {
            if ($entity['resourceFqcn'] === $resource) {
                return $entity['permissions'];
            }
        }

        return [];
    }

    public static function presetField(string $resource): string
    {
        return 'preset_' . str_replace('\\', '_', $resource);
    }

    /**
     * One line saying what the role can do in each area, from each resource's preset.
     *
     * @param  array<string, ResourcePermissionPreset>  $presets  preset by resource class
     */
    public static function summary(array $presets): string
    {
        $byPreset = [];

        foreach (self::grouped() as $group) {
            $strongest = ResourcePermissionPreset::None;

            foreach ($group['entities'] as $entity) {
                $preset = $presets[$entity['resourceFqcn']] ?? ResourcePermissionPreset::None;

                if ($preset->rank() > $strongest->rank()) {
                    $strongest = $preset;
                }
            }

            $byPreset[$strongest->value][] = $group['label'];
        }

        if (array_keys($byPreset) === [ResourcePermissionPreset::None->value]) {
            return (string) __('capell-admin::role_editor.summary.nothing');
        }

        $parts = [];

        foreach ([ResourcePermissionPreset::Full, ResourcePermissionPreset::Custom, ResourcePermissionPreset::Edit, ResourcePermissionPreset::View, ResourcePermissionPreset::None] as $preset) {
            if (isset($byPreset[$preset->value])) {
                $areas = Arr::join($byPreset[$preset->value], ', ', ' ' . __('capell-admin::role_editor.summary.and') . ' ');
                $parts[] = match ($preset) {
                    ResourcePermissionPreset::Full => (string) __('capell-admin::role_editor.summary.full', ['areas' => $areas]),
                    ResourcePermissionPreset::Custom => (string) __('capell-admin::role_editor.summary.custom', ['areas' => $areas]),
                    ResourcePermissionPreset::Edit => (string) __('capell-admin::role_editor.summary.edit', ['areas' => $areas]),
                    ResourcePermissionPreset::View => (string) __('capell-admin::role_editor.summary.view', ['areas' => $areas]),
                    ResourcePermissionPreset::None => (string) __('capell-admin::role_editor.summary.none', ['areas' => $areas]),
                };
            }
        }

        return ucfirst(implode('; ', $parts)) . '.';
    }

    /**
     * @param  list<array{resourceFqcn: string, label: string, permissions: array<string, array{key: string, label: string}>}>  $entities
     * @return array{area: ?NavigationGroupEnum, label: string, staffOnly: bool, entities: list<array{resourceFqcn: string, label: string, permissions: array<string, array{key: string, label: string}>}>}
     */
    private static function group(?NavigationGroupEnum $area, string $label, bool $staffOnly, array $entities): array
    {
        usort($entities, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return ['area' => $area, 'label' => $label, 'staffOnly' => $staffOnly, 'entities' => $entities];
    }

    /** A Capell area, the name of a group the site made itself, or null for neither. */
    private static function areaFor(string $resource): NavigationGroupEnum|string|null
    {
        try {
            $group = $resource::getNavigationGroup();
        } catch (Throwable) {
            return null;
        }

        if ($group instanceof NavigationGroupEnum) {
            return $group;
        }

        if (is_string($group)) {
            foreach (NavigationGroupEnum::cases() as $case) {
                if ($case->value === mb_strtolower($group) || $case->getLabel() === $group) {
                    return $case;
                }
            }
        }

        return (is_string($group) || $group instanceof UnitEnum) && ! CapellScreen::isCapellClass($resource)
            ? resolve(NavigationGroupResolver::class)->ownName($group)
            : null;
    }

    private static function resourceLabel(string $resource, string $fallback): string
    {
        try {
            // The sidebar label (headline case, or the resource's own), not the lowercase model label.
            return (string) $resource::getNavigationLabel();
        } catch (Throwable) {
            return $fallback;
        }
    }
}
