<?php

declare(strict_types=1);

namespace Capell\Core\Support\Database\Relations;

use Capell\Core\Support\Database\TextKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * A BelongsTo whose foreign key is a text column holding the keys of any model.
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends BelongsTo<TRelatedModel, TDeclaringModel>
 */
final class BelongsToByTextKey extends BelongsTo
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
            $this->getQualifiedForeignKeyName(),
            $query->qualifyColumn($this->ownerKey),
        );
    }
}
