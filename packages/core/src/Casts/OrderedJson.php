<?php

declare(strict_types=1);

namespace Capell\Core\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * An array kept in a JSON column with every key in the place it was given.
 *
 * MySQL sorts the keys of a JSON object when it stores it. An unsaved form holds its blocks and rows under random keys,
 * so their order would be lost. The whole value is therefore stored as one JSON text inside the JSON column, which no
 * database looks into. Use it only where no query reads inside the column. Values stored before are read as they are.
 *
 * @implements CastsAttributes<array<array-key, mixed>|null, array<array-key, mixed>|null>
 */
final class OrderedJson implements CastsAttributes
{
    private const string TEXT = 'ordered_json';

    /**
     * What the column holds, for code that writes the row without the model.
     *
     * @param  array<array-key, mixed>  $value
     */
    public static function encode(array $value): string
    {
        // Slashes and letters are escaped by the outer text only, so a link in it reads as it does in any JSON column.
        $text = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return json_encode([self::TEXT => $text], JSON_THROW_ON_ERROR);
    }

    #[Override]
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        if (! is_array($decoded)) {
            return null;
        }

        if (array_keys($decoded) === [self::TEXT] && is_string($decoded[self::TEXT])) {
            $decoded = json_decode($decoded[self::TEXT], true);
        }

        return is_array($decoded) ? $decoded : null;
    }

    #[Override]
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return is_array($value) ? self::encode($value) : null;
    }
}
