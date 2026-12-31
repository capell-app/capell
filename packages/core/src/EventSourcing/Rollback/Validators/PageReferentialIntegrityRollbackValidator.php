<?php

declare(strict_types=1);

namespace Capell\Core\EventSourcing\Rollback\Validators;

use Capell\Core\EventSourcing\Rollback\Contracts\RollbackValidator;
use Capell\Core\EventSourcing\Rollback\RollbackIssueData;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Term;
use Illuminate\Database\Eloquent\Model;

/**
 * Blocks a rollback whose restored state references a blueprint, layout or
 * parent page that no longer exists — restoring it would otherwise fail on a
 * foreign-key constraint or leave a dangling reference.
 */
final class PageReferentialIntegrityRollbackValidator implements RollbackValidator
{
    public function validate(Model $model, array $targetState): array
    {
        $attributes = $targetState['attributes'] ?? [];
        $issues = [];

        $blueprintId = $attributes['blueprint_id'] ?? null;
        if ($blueprintId !== null && ! Blueprint::query()->whereKey($blueprintId)->exists()) {
            $issues[] = RollbackIssueData::blocking(
                code: 'missing_blueprint',
                message: __('capell::message.rollback_blueprint_missing'),
                path: 'attributes.blueprint_id',
            );
        }

        $layoutId = $attributes['layout_id'] ?? null;
        if ($layoutId !== null && ! Layout::query()->whereKey($layoutId)->exists()) {
            $issues[] = RollbackIssueData::blocking(
                code: 'missing_layout',
                message: __('capell::message.rollback_layout_missing'),
                path: 'attributes.layout_id',
            );
        }

        $parentId = $attributes['parent_id'] ?? null;
        if ($parentId !== null && ! Page::query()->whereKey($parentId)->exists()) {
            $issues[] = RollbackIssueData::blocking(
                code: 'missing_parent',
                message: __('capell::message.rollback_parent_missing'),
                path: 'attributes.parent_id',
            );
        }

        $termIds = array_values(array_filter(array_map(
            static fn (mixed $term): mixed => is_array($term) ? ($term['term_id'] ?? null) : null,
            is_array($targetState['terms'] ?? null) ? $targetState['terms'] : [],
        ), static fn (mixed $termId): bool => $termId !== null));

        if ($termIds !== [] && Term::query()->whereKey($termIds)->count() < count(array_unique($termIds))) {
            $issues[] = RollbackIssueData::warning(
                code: 'missing_terms',
                message: __('capell::message.rollback_terms_missing'),
                path: 'terms',
            );
        }

        return $issues;
    }
}
