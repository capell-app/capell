<?php

declare(strict_types=1);

namespace Capell\Core\Support;

use Illuminate\Database\Eloquent\Model;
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
     * Where there is no users table yet, or no database to ask, the model of the users says it.
     */
    public static function isWholeNumber(): bool
    {
        try {
            $type = self::storedType();
        } catch (Throwable) {
            $type = null;
        }

        return $type === null ? self::modelHasWholeNumbers() : str_contains($type, 'int');
    }

    private static function modelHasWholeNumbers(): bool
    {
        $model = config('auth.providers.users.model');

        return ! is_string($model) || ! is_a($model, Model::class, true) || in_array(new $model()->getKeyType(), ['int', 'integer'], true);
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
