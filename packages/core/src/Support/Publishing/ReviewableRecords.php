<?php

declare(strict_types=1);

namespace Capell\Core\Support\Publishing;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Page;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * The kinds of record somebody can send for review: pages, and every registered page-like record whose
 * policy has a publish rule of its own (see {@see PublishAbility}). A policy without one lets anybody who
 * may edit the record publish it, so there is nothing to send. The review history is kept by uuid, so the
 * record needs one.
 */
final class ReviewableRecords
{
    /** @return list<class-string<Model&Pageable<covariant Model>&Publishable>> */
    public static function models(): array
    {
        $models = [Page::class];

        foreach (CapellCore::getPageVariationModels() as $model) {
            if (! in_array($model, $models, true) && self::qualifies($model)) {
                $models[] = $model;
            }
        }

        return $models;
    }

    /** @phpstan-assert-if-true Model&Pageable<covariant Model>&Publishable $record */
    public static function includes(?Model $record): bool
    {
        return $record instanceof Model
            && array_any(self::models(), static fn (string $model): bool => $record instanceof $model);
    }

    /** @phpstan-assert-if-true class-string<Model&Pageable<covariant Model>&Publishable> $model */
    private static function qualifies(string $model): bool
    {
        if (! is_subclass_of($model, Model::class) || ! is_subclass_of($model, Pageable::class) || ! is_subclass_of($model, Publishable::class)) {
            return false;
        }

        $policy = Gate::getPolicyFor($model);

        return is_object($policy)
            && method_exists($policy, PublishAbility::ABILITY)
            && resolve(RuntimeSchemaState::class)->hasColumn((new $model)->getTable(), 'uuid');
    }
}
