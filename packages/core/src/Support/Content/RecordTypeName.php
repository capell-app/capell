<?php

declare(strict_types=1);

namespace Capell\Core\Support\Content;

use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * What a kind of record is called on screen, in the reader's language. A kind that has no
 * translation is named after its class.
 *
 * @internal
 */
final class RecordTypeName
{
    /** @param object|string $record a record or its class */
    public static function one(object|string $record): string
    {
        return self::translated('one', $record) ?? Str::headline(class_basename($record));
    }

    /** @param object|string $record a record or its class */
    public static function many(object|string $record): string
    {
        return self::translated('many', $record) ?? Str::plural(Str::headline(class_basename($record)));
    }

    /** A label as it stands inside a sentence. English writes it small; German keeps the capital of a noun. */
    public static function inSentence(string $label): string
    {
        return Str::startsWith(app()->getLocale(), 'de') ? $label : Str::lower($label);
    }

    private static function translated(string $form, object|string $record): ?string
    {
        $key = 'capell-core::record_types.' . $form . '.' . Str::snake(class_basename($record));

        return Lang::has($key) ? (string) __($key) : null;
    }
}
