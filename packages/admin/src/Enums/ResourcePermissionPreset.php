<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

/**
 * How much of one resource a role may do, as a single choice on the role form.
 * View, Edit and Full each pick a set of the resource's permissions; Custom is
 * shown when the ticked permissions match none of them.
 */
enum ResourcePermissionPreset: string
{
    case None = 'none';
    case View = 'view';
    case Edit = 'edit';
    case Full = 'full';
    case Custom = 'custom';

    /** Permissions that remove or bring back records; Edit leaves these out. */
    private const array REMOVAL_AFFIXES = ['delete', 'deleteAny', 'forceDelete', 'forceDeleteAny', 'restore', 'restoreAny'];

    private const array VIEW_AFFIXES = ['viewAny', 'view'];

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    /**
     * The preset whose permissions are exactly the ticked ones.
     *
     * @param  array<string, array{key: string, label: string}>  $permissions  a Shield resource entity's permissions, by affix
     * @param  array<mixed>|null  $selected  ticked permission names
     */
    public static function matching(array $permissions, ?array $selected): self
    {
        $selected = array_values(array_unique(array_filter((array) $selected, is_string(...))));
        sort($selected);

        if ($selected === []) {
            return self::None;
        }

        foreach ([self::Full, self::Edit, self::View] as $preset) {
            $names = $preset->permissionNames($permissions);
            sort($names);

            if ($names === $selected) {
                return $preset;
            }
        }

        return self::Custom;
    }

    public function label(): string
    {
        return match ($this) {
            self::None => (string) __('capell-admin::role_editor.presets.none'),
            self::View => (string) __('capell-admin::role_editor.presets.view'),
            self::Edit => (string) __('capell-admin::role_editor.presets.edit'),
            self::Full => (string) __('capell-admin::role_editor.presets.full'),
            self::Custom => (string) __('capell-admin::role_editor.presets.custom'),
        };
    }

    /**
     * The permission names this preset ticks for one resource. Custom ticks nothing on its own.
     *
     * @param  array<string, array{key: string, label: string}>  $permissions  a Shield resource entity's permissions, by affix
     * @return list<string>
     */
    public function permissionNames(array $permissions): array
    {
        $names = [];

        foreach ($permissions as $affix => $permission) {
            $included = match ($this) {
                self::None, self::Custom => false,
                self::View => in_array($affix, self::VIEW_AFFIXES, true),
                self::Edit => ! in_array($affix, self::REMOVAL_AFFIXES, true),
                self::Full => true,
            };

            if ($included) {
                $names[] = $permission['key'];
            }
        }

        return $names;
    }

    /** Higher means more access, for summarising an area. Custom sits between Edit and Full. */
    public function rank(): int
    {
        return match ($this) {
            self::None => 0,
            self::View => 1,
            self::Edit => 2,
            self::Custom => 3,
            self::Full => 4,
        };
    }
}
