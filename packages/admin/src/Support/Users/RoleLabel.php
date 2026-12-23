<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use Capell\Admin\Enums\RolePreset;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * How a role is described to the person choosing it. The stored role name stays
 * the key everywhere else; this only supplies the words shown beside it.
 */
final class RoleLabel
{
    public static function label(string $roleName): string
    {
        return self::words($roleName)[0] ?? Str::of($roleName)->replace(['_', '-'], ' ')->squish()->ucfirst()->toString();
    }

    public static function description(string $roleName): ?string
    {
        return self::words($roleName)[1] ?? null;
    }

    /** "Label: description", or just the label for a role with no description. */
    public static function option(string $roleName): string
    {
        $description = self::description($roleName);

        return $description === null ? self::label($roleName) : self::label($roleName) . ': ' . $description;
    }

    /**
     * Several roles as a person reads them: "Editor and Author".
     *
     * @param  list<string>  $roleNames
     */
    public static function sentence(array $roleNames): string
    {
        return Arr::join(array_map(self::label(...), $roleNames), ', ', (string) __('capell-admin::site_permissions.and'));
    }

    /**
     * Listed role by role so every translation key is a plain call the key-drift check can see.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function words(string $roleName): ?array
    {
        $preset = RolePreset::forRoleName($roleName);

        if ($preset instanceof RolePreset) {
            return [$preset->label(), $preset->description()];
        }

        return match ($roleName) {
            'super_admin' => [__('capell-admin::roles.super_admin.label'), __('capell-admin::roles.super_admin.description')],
            'panel_user' => [__('capell-admin::roles.panel_user.label'), __('capell-admin::roles.panel_user.description')],
            'workspace_editor' => [__('capell-admin::roles.workspace_editor.label'), __('capell-admin::roles.workspace_editor.description')],
            'workspace_reviewer' => [__('capell-admin::roles.workspace_reviewer.label'), __('capell-admin::roles.workspace_reviewer.description')],
            'workspace_release_manager' => [__('capell-admin::roles.workspace_release_manager.label'), __('capell-admin::roles.workspace_release_manager.description')],
            'page_contributor' => [__('capell-admin::roles.page_contributor.label'), __('capell-admin::roles.page_contributor.description')],
            'page_reviewer' => [__('capell-admin::roles.page_reviewer.label'), __('capell-admin::roles.page_reviewer.description')],
            default => null,
        };
    }
}
