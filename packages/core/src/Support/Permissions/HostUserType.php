<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Capell\Core\Enums\Install\InstallMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The name an application's own tables store its people under, such as "App\Models\User".
 *
 * When Capell is added to a host's panel, that name stays as the application has it, or the application would
 * no longer find its own rows, its roles among them. Earlier releases wrote "User" instead. Rows with that name
 * are still read, and nothing new is written under it.
 */
final class HostUserType
{
    public const string EARLIER_NAME = 'User';

    /**
     * Makes the earlier name readable, always after the name in use.
     */
    public static function keepReadable(): void
    {
        $model = self::model();

        if ($model === null || ! InstallMode::isEmbedded()) {
            return;
        }

        Relation::morphMap(self::withoutEarlierName(Relation::morphMap()) + [$model => $model, self::EARLIER_NAME => $model], merge: false);
    }

    /**
     * The map without the earlier name, unless it is the name the application itself chose.
     *
     * @param  array<string, class-string<Model>>  $map
     * @return array<string, class-string<Model>>
     */
    public static function withoutEarlierName(array $map): array
    {
        $model = self::model();

        if ($model !== null
            && InstallMode::isEmbedded()
            && ($map[self::EARLIER_NAME] ?? null) === $model
            && array_search($model, $map, true) !== self::EARLIER_NAME) {
            unset($map[self::EARLIER_NAME]);
        }

        return $map;
    }

    /**
     * The name people are stored under now, when rows may still have the earlier one. Null when there is nothing to
     * look for: outside an application's own panel, or when the application itself uses the earlier name.
     */
    public static function nameInUse(): ?string
    {
        $model = self::model();

        if ($model === null
            || ! InstallMode::isEmbedded()
            || ! in_array(Relation::getMorphedModel(self::EARLIER_NAME), [null, $model], true)) {
            return null;
        }

        $name = new $model()->getMorphClass();

        return $name === self::EARLIER_NAME ? null : $name;
    }

    /** Rows with exactly the earlier name. MySQL and MariaDB would count "user", a name of the application's, as well. */
    public static function whereEarlierName(QueryBuilder $query, string $column): QueryBuilder
    {
        return $query->where($column, self::EARLIER_NAME)->whereLike($column, self::EARLIER_NAME, caseSensitive: true);
    }

    /**
     * Every name a row about this person may be stored under, the one in use first.
     *
     * @return non-empty-list<string>
     */
    public static function namesFor(Model $person): array
    {
        return array_values(array_unique([
            $person->getMorphClass(),
            $person::class,
            ...array_map(strval(...), array_keys(Relation::morphMap(), $person::class, true)),
        ]));
    }

    /** @return class-string<Model>|null */
    private static function model(): ?string
    {
        $model = config('auth.providers.users.model');

        return is_string($model) && is_subclass_of($model, Model::class) ? $model : null;
    }
}
