<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Permissions;

use BezhanSalleh\FilamentShield\FilamentShield;
use ReflectionClass;

/**
 * Builds a permission name in the format of the site's Filament Shield settings.
 *
 * A server that runs only the public role does not start Shield, but it can run the migrations that give
 * permissions to roles. The names must be the same there, so nothing here needs Shield's service provider:
 * neither the service it binds nor the default settings it merges.
 */
final class ShieldPermissionName
{
    public static function for(string $affix, string $subject): string
    {
        $shield = app()->bound('filament-shield') ? resolve('filament-shield') : null;

        return ($shield instanceof FilamentShield ? $shield : new FilamentShield)->defaultPermissionKeyBuilder(
            affix: $affix,
            separator: self::setting('separator'),
            subject: $subject,
            case: self::setting('case'),
        );
    }

    private static function setting(string $key): string
    {
        $value = config('filament-shield.permissions.' . $key);

        return is_string($value) ? $value : self::shieldDefault($key);
    }

    private static function shieldDefault(string $key): string
    {
        $defaults = require dirname((string) new ReflectionClass(FilamentShield::class)->getFileName(), 2) . '/config/filament-shield.php';
        $value = data_get($defaults, 'permissions.' . $key);

        return is_string($value) ? $value : '';
    }
}
