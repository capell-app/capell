<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

/**
 * Starting points for a new role. Each sets every resource in an area to one
 * preset; the person creating the role can change any of them before saving.
 */
enum RoleTemplate: string
{
    case Editor = 'editor';
    case Reviewer = 'reviewer';
    case Contributor = 'contributor';
    case Admin = 'admin';

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    public function label(): string
    {
        return match ($this) {
            self::Editor => (string) __('capell-admin::role_editor.templates.editor'),
            self::Reviewer => (string) __('capell-admin::role_editor.templates.reviewer'),
            self::Contributor => (string) __('capell-admin::role_editor.templates.contributor'),
            self::Admin => (string) __('capell-admin::role_editor.templates.admin'),
        };
    }

    /** The preset this template gives every resource in an area; null means resources outside the sidebar groups. */
    public function presetFor(?NavigationGroupEnum $area): ResourcePermissionPreset
    {
        return match ($this) {
            self::Admin => $area === NavigationGroupEnum::Developer ? ResourcePermissionPreset::None : ResourcePermissionPreset::Full,
            self::Editor => match ($area) {
                NavigationGroupEnum::Website => ResourcePermissionPreset::Full,
                NavigationGroupEnum::Design, NavigationGroupEnum::Marketing, NavigationGroupEnum::Reports => ResourcePermissionPreset::View,
                default => ResourcePermissionPreset::None,
            },
            self::Contributor => $area === NavigationGroupEnum::Website ? ResourcePermissionPreset::Edit : ResourcePermissionPreset::None,
            self::Reviewer => match ($area) {
                NavigationGroupEnum::Website, NavigationGroupEnum::Design, NavigationGroupEnum::Marketing, NavigationGroupEnum::Reports => ResourcePermissionPreset::View,
                default => ResourcePermissionPreset::None,
            },
        };
    }
}
