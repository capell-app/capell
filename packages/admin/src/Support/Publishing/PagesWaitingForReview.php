<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Publishing;

use Capell\Core\EventSourcing\Enums\PageWorkflowStatus;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageWorkflowState;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Database\Eloquent\Builder;

/** Pages somebody sent for review that visitors cannot see, and that have no date to go live. */
final class PagesWaitingForReview
{
    /** @return Builder<Page> */
    public static function query(SiteAccess $access): Builder
    {
        return $access->query(Page::class)
            ->where(fn (Builder $query): Builder => $query
                ->where(fn (Builder $draft): Builder => $draft->draft())
                ->orWhere(fn (Builder $unpublished): Builder => $unpublished->expired()))
            ->whereIn('uuid', $access->query(PageWorkflowState::class)
                ->where('status', PageWorkflowStatus::InReview)
                ->select('page_uuid'));
    }

    public static function includes(Page $page): bool
    {
        return self::query(SiteAccess::current())->whereKey($page->getKey())->exists();
    }
}
