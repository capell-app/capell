<?php

declare(strict_types=1);

namespace Capell\Core\Support\Database\Relations;

use Capell\Core\Support\Database\TextKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;

/**
 * A HasMany whose foreign key is a text column holding the keys of any model.
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends HasMany<TRelatedModel, TDeclaringModel>
 */
final class HasManyByTextKey extends HasMany
{
    /**
     * @param  Builder<TRelatedModel>  $query
     * @param  Builder<TDeclaringModel>  $parentQuery
     * @param  mixed  $columns
     * @return Builder<TRelatedModel>
     */
    #[Override]
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        return TextKey::whereMatches(
            $query->select($columns),
            $this->getExistenceCompareKey(),
            $this->getQualifiedParentKeyName(),
        );
    }

    /**
     * Laravel writes numeric keys into the SQL as numbers, which PostgreSQL will not match with text. The other
     * databases will, and written out like that the keys do not count towards their limit on bound values.
     */
    #[Override]
    protected function whereInMethod(Model $model, $key): string
    {
        return TextKey::mustBeText($this->related) ? 'whereIn' : parent::whereInMethod($model, $key);
    }

    /**
     * @param  array<int, TDeclaringModel>  $models
     * @param  string|null  $key
     * @return array<int, int|string|null>
     */
    #[Override]
    protected function getKeys(array $models, $key = null): array
    {
        $keys = parent::getKeys($models, $key);

        return TextKey::mustBeText($this->related) ? array_map(strval(...), $keys) : $keys;
    }
}
