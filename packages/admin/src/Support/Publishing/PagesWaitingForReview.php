<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Publishing;

use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageWorkflowState;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\ReviewableRecords;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Pages, or other records from {@see ReviewableRecords}, that somebody sent for review, that visitors cannot see, and that have no date to go live. */
final class PagesWaitingForReview
{
    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @return Builder<TModel>
     */
    public static function query(SiteAccess $access, string $model = Page::class): Builder
    {
        return $access->query($model)
            ->where(fn (Builder $query): Builder => $query
                ->where(fn (Builder $draft): mixed => $draft->scopes('draft'))
                ->orWhere(fn (Builder $unpublished): mixed => $unpublished->scopes('expired')))
            ->whereIn('uuid', $access->query(PageWorkflowState::class)
                ->where('status', PageWorkflowStatus::InReview)
                ->select('page_uuid'));
    }

    public static function includes(?Model $page): bool
    {
        return ReviewableRecords::includes($page)
            && self::query(SiteAccess::current(), $page::class)->whereKey($page->getKey())->exists();
    }
}
