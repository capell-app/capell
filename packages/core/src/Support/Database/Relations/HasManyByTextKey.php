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

    /** Laravel would write a numeric key into the SQL as a number, which PostgreSQL will not match with text. */
    #[Override]
    protected function whereInMethod(Model $model, $key): string
    {
        return 'whereIn';
    }

    /**
     * @param  array<int, TDeclaringModel>  $models
     * @param  string|null  $key
     * @return array<int, string>
     */
    #[Override]
    protected function getKeys(array $models, $key = null): array
    {
        return array_map(strval(...), parent::getKeys($models, $key));
    }
}
