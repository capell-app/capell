<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install\Cli;

use Capell\Core\Data\NewUserData;

final class FreshInstallDefaults
{
    /** @var list<string> */
    private const array ExplicitDemoInputOptions = [
        'url',
        'user',
        'name',
        'email',
        'password',
        'theme',
    ];

    public static function adminUser(): NewUserData
    {
        return new NewUserData(name: 'Capell Admin', email: 'admin@example.test', password: 'password');
    }

    /**
     * @param  array<string, mixed>  $optionValues
     */
    public static function hasExplicitDemoInput(array $optionValues): bool
    {
        return array_any(self::ExplicitDemoInputOptions, fn (string $optionName): bool => ! in_array($optionValues[$optionName] ?? null, [null, false, ''], true));
    }
}
