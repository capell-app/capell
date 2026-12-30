<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Capell\Core\Models\Page;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** What the database holds of the record a form has open, to see whether somebody saved it meanwhile. */
final class StoredRecord
{
    /** What the forms save beside the record itself. */
    private const array SAVED_WITH_IT = ['translations', 'siteDomains', 'media', 'blueprintPropertySets', 'roles', 'permissions'];

    /** Written by the server when it has made the smaller copies of a photo, and by nobody's save. */
    private const array WRITTEN_BY_SERVER = ['generated_conversions' => true, 'responsive_images' => true, 'updated_at' => true];

    /** @param  list<string>  $savedWithIt  relations of its own that a package's form saves with the record */
    public static function state(Model $record, array $savedWithIt = []): string
    {
        $rows = [self::row($record->newQueryWithoutScopes()->whereKey($record->getKey())->toBase()->first(), $record)];

        foreach ([...self::SAVED_WITH_IT, ...$savedWithIt] as $relation) {
            if (method_exists($record, $relation)) {
                $query = $record->{$relation}();
                $related = $query->getRelated();

                foreach ($query->reorder($related->getQualifiedKeyName())->toBase()->get() as $row) {
                    $rows[] = self::row($row, $related);
                }
            }
        }

        return hash('sha256', serialize($rows));
    }

    /** Whoever saves the record now waits until the save that is open here has ended. */
    public static function lock(Model $record): void
    {
        $record->newQueryWithoutScopes()->whereKey($record->getKey())->toBase()->lockForUpdate()->first([$record->getKeyName()]);
    }

    /** Whether the record in hand is what the database holds, so that a form can be filled from it. */
    public static function isNewest(Model $record): bool
    {
        $row = (array) $record->newQueryWithoutScopes()->whereKey($record->getKey())->toBase()->first();

        return array_all($row, static fn (mixed $value, string $column): bool => $record->getRawOriginal($column) === $value);
    }

    /** The record itself or what is saved with it, whichever was saved last and says who did it. */
    public static function latest(Model $record): Model
    {
        $latest = $record;

        foreach (['translations', 'siteDomains'] as $relation) {
            if (method_exists($record, $relation)) {
                foreach ($record->{$relation}()->get() as $related) {
                    $latest = $related->getAttribute('updated_at') > $latest->getAttribute('updated_at') ? $related : $latest;
                }
            }
        }

        return $latest;
    }

    /** @return array<string, mixed> */
    private static function row(?object $row, Model $model): array
    {
        $values = (array) $row;

        if ($model instanceof Media) {
            return array_diff_key($values, self::WRITTEN_BY_SERVER);
        }

        // Adding or moving one page gives others a new place number too. Its parent is what somebody chose.
        return $model instanceof Page
            ? array_diff_key($values, [$model->getLftName() => true, $model->getRgtName() => true, $model->getDepthName() => true])
            : $values;
    }
}
