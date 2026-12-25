<?php

declare(strict_types=1);

namespace Capell\Core\Support\Database;

use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Facades\CapellDatabase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Compares a model's key with a text column that holds the keys of any model.
 *
 * SQLite, MySQL and MariaDB convert between text and a number by themselves. PostgreSQL refuses
 * the comparison, so there the key is cast to text.
 */
final class TextKey
{
    /** Whether this model's database refuses to compare a number with text. */
    public static function mustBeText(Model $model): bool
    {
        return CapellDatabase::for($model)->family() === DatabaseFamily::PostgreSql;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  the query to constrain
     * @return Builder<TModel>
     */
    public static function whereMatches(Builder $query, string $textColumn, string $keyColumn): Builder
    {
        if (! self::mustBeText($query->getModel())) {
            return $query->whereColumn($textColumn, '=', $keyColumn);
        }

        $grammar = $query->getQuery()->getGrammar();

        SqlFragment::raw(sprintf('%s = CAST(%s AS VARCHAR)', $grammar->wrap($textColumn), $grammar->wrap($keyColumn)))
            ->applyWhere($query->getQuery());

        return $query;
    }
}
