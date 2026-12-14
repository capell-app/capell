<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Enums\PageAttentionEnum;
use Capell\Core\Models\Page;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Narrows a page query to pages with any of the given problems: a translation with no
 * meta description, a template that is switched off or a layout that is gone, or a parent
 * page that has been deleted.
 */
final class ScopePagesNeedingAttentionAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<PageAttentionEnum>
     */
    public static function reasons(array $values): array
    {
        $reasons = [];

        foreach ($values as $value) {
            $reason = is_string($value) ? PageAttentionEnum::tryFrom($value) : null;

            if ($reason instanceof PageAttentionEnum) {
                $reasons[] = $reason;
            }
        }

        return $reasons;
    }

    /**
     * @param  Builder<Page>  $query
     * @param  list<PageAttentionEnum>  $reasons
     * @return Builder<Page>
     */
    public function handle(Builder $query, array $reasons): Builder
    {
        // A page-like model without a page hierarchy (a blog Article) has no `parent` relation.
        if ($reasons !== [] && ! $query->getModel()::hasPageHierarchy()) {
            $reasons = array_values(array_filter($reasons, static fn (PageAttentionEnum $reason): bool => $reason !== PageAttentionEnum::Orphaned));

            if ($reasons === []) {
                return $query->whereKey([]);
            }
        }

        if ($reasons === []) {
            return $query;
        }

        return $query->where(function (Builder $query) use ($reasons): void {
            foreach ($reasons as $reason) {
                match ($reason) {
                    PageAttentionEnum::MissingMetaDescription => $query->orWhereHas(
                        'translations',
                        static fn (BuilderContract $translation): BuilderContract => $translation->where(
                            static fn (BuilderContract $meta): BuilderContract => $meta
                                ->whereNull('meta->description')
                                ->orWhere('meta->description', ''),
                        ),
                    ),
                    PageAttentionEnum::MissingTemplate => $query
                        ->orWhereHas('blueprint', static fn (BuilderContract $blueprint): BuilderContract => $blueprint->where('status', false))
                        ->orWhereDoesntHave('layout', static fn (BuilderContract $layout): BuilderContract => $layout->where('status', true)),
                    PageAttentionEnum::Orphaned => $query->orWhere(
                        static fn (Builder $orphan): Builder => $orphan
                            ->whereNotNull($orphan->qualifyColumn('parent_id'))
                            ->whereDoesntHave('parent'),
                    ),
                };
            }
        });
    }
}
