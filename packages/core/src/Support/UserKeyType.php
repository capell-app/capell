<?php

declare(strict_types=1);

namespace Capell\Core\Support;

use Illuminate\Support\Facades\Schema;
use Throwable;

final class UserKeyType
{
    public static function columnType(): string
    {
        return in_array(self::storedType(), ['int', 'integer', 'int4'], true) ? 'integer' : 'bigInteger';
    }

    /**
     * Every column that names a person is a whole number with a foreign key to `users`, so UUID and ULID keys do not fit.
     * True as well where there is no users table yet, or no database to ask: nothing speaks against the install then.
     */
    public static function isWholeNumber(): bool
    {
        try {
            $type = self::storedType();
        } catch (Throwable) {
            return true;
        }

        return $type === null || str_contains($type, 'int');
    }

    private static function storedType(): ?string
    {
        if (! Schema::hasTable('users')) {
            return null;
        }

        foreach (Schema::getColumns('users') as $definition) {
            if ($definition['name'] === 'id') {
                return strtolower(explode(' ', $definition['type_name'])[0]);
            }
        }

        return null;
    }
}
