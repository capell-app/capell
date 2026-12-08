<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use BadMethodCallException;
use Capell\Admin\Settings\AdminSettings;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Support\Permissions\SiteAccess;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Provides canView() gating logic for any Filament widget base class.
 *
 * Consuming classes must declare:
 *   protected static array $rolesConfigKeys = [];
 *   protected static string $settingsKey = '';
 *
 * Widgets that override canView() with extra logic should call
 * static::canViewCheck() instead of parent::canView().
 */
trait GatedByRoleAndSettings
{
    public static function canViewCheck(): bool
    {
        $user = auth()->user();
        if ($user === null) {
            return false;
        }

        if (static::settingsKey() !== '') {
            try {
                $settings = resolve(AdminSettings::class);
                if (! $settings->isWidgetEnabled(static::settingsKey())) {
                    return false;
                }
            } catch (MissingSettings) {
                return false;
            }
        }

        // super_admin bypasses role gating.
        try {
            $superAdminRole = config('capell.roles.super_admin', 'super_admin');
            if (is_string($superAdminRole) && $superAdminRole !== '' && SiteAccess::forActor($user)->isGlobal()) {
                return true;
            }
        } catch (BadMethodCallException) {
            // Role system not available — do not bypass.
        }

        $roleKeys = static::rolesConfigKeys();
        if ($roleKeys === []) {
            return true;
        }

        if (InstallMode::isEmbedded()) {
            return resolve(UserAccess::class)->holdsAnyRole($user, self::embeddedTemplatesFor($roleKeys));
        }

        $roleNames = [];
        foreach ($roleKeys as $roleKey) {
            $name = config('capell.roles.' . $roleKey);
            if (is_string($name) && $name !== '') {
                $roleNames[] = $name;
            }
        }

        if ($roleNames === []) {
            return false;
        }

        return resolve(UserAccess::class)->holdsAnyRole($user, $roleNames);
    }

    public static function canView(): bool
    {
        return static::canViewCheck();
    }

    public static function settingsKey(): string
    {
        return static::$settingsKey;
    }

    /** @return list<string> */
    public static function rolesConfigKeys(): array
    {
        return array_values(static::$rolesConfigKeys);
    }

    /**
     * An embedded install holds role templates, not the standalone role names, so each widget role
     * key is answered by the templates that do that job: editors by Editor and Publisher, admins by
     * Site admin. Nobody is a super admin in an embedded install.
     *
     * @param  list<string>  $roleKeys
     * @return list<string>
     */
    private static function embeddedTemplatesFor(array $roleKeys): array
    {
        $templates = [];
        foreach ($roleKeys as $roleKey) {
            $templates = [...$templates, ...match ($roleKey) {
                'editor' => [RoleTemplate::Editor, RoleTemplate::Publisher],
                'admin', 'super_admin' => [RoleTemplate::SiteAdmin],
                'developer' => [RoleTemplate::Developer],
                default => [],
            }];
        }

        return array_values(array_unique(array_map(static fn (RoleTemplate $template): string => $template->value, $templates)));
    }
}
