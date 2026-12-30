<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Notifications;

use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** What a person calls a record: its name on the list, or its kind and number when it has none. */
final class RecordName
{
    private const array NAME_ATTRIBUTES = ['name', 'title', 'label', 'subject', 'url', 'email'];

    private const int LONGEST = 60;

    public static function of(Model $record, Action $action): string
    {
        $kind = trim((string) $action->getModelLabel());
        $title = trim(strip_tags((string) $action->getRecordTitle($record)));

        if ($title === '' || Str::lower($title) === Str::lower($kind)) {
            $title = self::ownName($record) ?? trim(sprintf('%s %s', Str::ucfirst($kind), $record->getKey()));
        }

        return Str::limit($title, self::LONGEST);
    }

    private static function ownName(Model $record): ?string
    {
        // Read past the accessors: a name may be cast to an object, and a list may not have loaded the column.
        $attributes = $record->getAttributes();

        foreach (self::NAME_ATTRIBUTES as $attribute) {
            $value = $attributes[$attribute] ?? null;

            if (is_string($value) && trim($value) !== '' && ! Str::startsWith($value, ['{', '['])) {
                return trim($value);
            }
        }

        return null;
    }
}
