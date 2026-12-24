<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Media;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Spatie\Activitylog\Models\Activity;

/**
 * An application with Capell in its own panel may keep its own files and activity in the same media and activity
 * tables. Those rows are the application's: Capell's screens show and change only the rows about Capell's records,
 * for its owner too.
 */
final class HostSharedRecords
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function only(Builder $query): Builder
    {
        $column = self::typeColumn($query->getModel());

        return $column === null ? $query : $query->whereIn($query->getModel()->qualifyColumn($column), self::types());
    }

    public static function isCapells(Model $record): bool
    {
        $column = self::typeColumn($record);

        return $column === null || in_array($record->getAttribute($column), self::types(), true);
    }

    /** The column that names the record a row is about, for the tables an application shares with Capell. */
    private static function typeColumn(Model $model): ?string
    {
        if (! InstallMode::isEmbedded()) {
            return null;
        }

        return match (true) {
            $model instanceof Media => 'model_type',
            $model instanceof Activity => 'subject_type',
            default => null,
        };
    }

    /** @return list<string> every name a row about one of Capell's records may be stored under */
    private static function types(): array
    {
        $own = CapellCore::getPageVariationModels();
        $people = config('auth.providers.users.model');

        return array_values(array_map(strval(...), array_keys(array_filter(
            Relation::morphMap(),
            static fn (string $class): bool => $class !== $people && (str_starts_with($class, 'Capell\\') || in_array($class, $own, true)),
        ))));
    }
}
