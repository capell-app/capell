<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Dashboard;

use Capell\Admin\Actions\Dashboard\ConstrainDashboardPageLanguageAction;
use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Data\Dashboard\DashboardApprovalItemData;
use Capell\Admin\Data\Dashboard\DashboardApprovalsData;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Support\Publishing\PagesWaitingForReview;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\EventSourcing\Aggregates\CapellAggregateRoot;
use Capell\Core\EventSourcing\Events\PageSubmittedForReview;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\PublishAbility;
use Capell\Core\Support\Publishing\ReviewableRecords;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Override;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * The pages, and other records from {@see ReviewableRecords}, sent for review with the page editor's own Send for review, for the people who may publish them.
 * A package with a review workflow of its own replaces this.
 */
final readonly class PageReviewApprovalsDataProvider implements DashboardApprovalsDataProvider
{
    public function __construct(private DashboardSiteEvaluator $sites, private UserAccess $access) {}

    /** @param list<int> $retainedPageIds Authorised rows to retain beyond the new-item preview limit. */
    #[Override]
    public function build(Authenticatable $actor, ?int $siteId, int $limit, ?string $language = null, array $retainedPageIds = []): DashboardApprovalsData
    {
        $canReview = false;
        $items = [];

        foreach ($this->sites->siteIds($actor, $siteId) as $candidate) {
            if (! $this->sites->run($actor, $candidate, fn (): bool => $this->mayPublish($actor))) {
                continue;
            }

            $canReview = true;

            if ($limit <= 0) {
                break;
            }

            $items = [...$items, ...$this->sites->run($actor, $candidate, fn (): array => $this->waitingOn($actor, $candidate, $language))];
        }

        usort($items, static fn (DashboardApprovalItemData $left, DashboardApprovalItemData $right): int => [$left->submittedAt ?? '', $left->pageId] <=> [$right->submittedAt ?? '', $right->pageId]);

        return new DashboardApprovalsData(
            available: true,
            canReview: $canReview,
            hasReviewed: false,
            assignedReviewCount: count($items),
            teamReviewCount: 0,
            teamReviewUrl: null,
            items: [
                ...array_slice($items, 0, max(0, $limit)),
                ...array_filter(array_slice($items, max(0, $limit)), static fn (DashboardApprovalItemData $item): bool => in_array($item->pageId, $retainedPageIds, true)),
            ],
        );
    }

    /** Asked without a page, so an empty queue still knows who it is for. */
    private function mayPublish(Authenticatable $actor): bool
    {
        if (! array_any(ReviewableRecords::models(), static fn (string $model): bool => Gate::forUser($actor)->allows('viewAny', $model))) {
            return false;
        }

        if ($this->access->isGlobalAdministrator($actor)) {
            return true;
        }

        try {
            return $this->access->hasPermission($actor, CapellPermission::PublishPage->name());
        } catch (PermissionDoesNotExist) {
            return true;
        }
    }

    /** @return list<DashboardApprovalItemData> */
    private function waitingOn(Authenticatable $actor, int $siteId, ?string $language): array
    {
        $access = SiteAccess::forActor($actor);
        $items = [];

        foreach (ReviewableRecords::models() as $model) {
            $items = [...$items, ...$this->waitingOfKind($model, $actor, $access, $siteId, $language)];
        }

        return $items;
    }

    /**
     * @param  class-string<Model&Pageable<covariant Model>&Publishable>  $model
     * @return list<DashboardApprovalItemData>
     */
    private function waitingOfKind(string $model, Authenticatable $actor, SiteAccess $access, int $siteId, ?string $language): array
    {
        $pages = PagesWaitingForReview::query($access, $model)
            ->where('site_id', $siteId)
            ->when($language !== null, fn (Builder $query): Builder => resolve(ConstrainDashboardPageLanguageAction::class)->handle($query, $access, (string) $language))
            ->with(['site', 'blueprint'])
            ->get()
            ->filter(static fn (Model $page): bool => $page->getAttribute('blueprint') !== null && PublishAbility::allows($actor, $page));
        $submissions = $this->submissions(array_values($pages->pluck('uuid')->map(strval(...))->all()));
        $items = [];

        foreach ($pages as $page) {
            [$submitter, $submittedAt] = $submissions[(string) $page->getAttribute('uuid')] ?? [null, null];
            $items[] = new DashboardApprovalItemData(
                pageId: (int) $page->getKey(),
                siteId: $siteId,
                siteName: $page->site->name,
                title: $page->name,
                submitter: $submitter ?? (string) __('capell-admin::message.page_review_unknown_sender'),
                submittedAt: $submittedAt,
                deadline: null,
                reviewUrl: GetEditPageResourceUrlAction::run($page),
                recordType: $model,
            );
        }

        return $items;
    }

    /**
     * Who last sent each page, and when.
     *
     * @param  list<string>  $pageUuids
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    private function submissions(array $pageUuids): array
    {
        $events = StoredEvent::query()
            ->whereEvent(PageSubmittedForReview::class)
            ->whereIn('aggregate_uuid', $pageUuids)
            ->orderBy('aggregate_version')
            ->toBase()
            ->get(['aggregate_uuid', 'meta_data', 'created_at'])
            ->keyBy('aggregate_uuid');
        $names = [];
        $submissions = [];

        foreach ($events as $uuid => $event) {
            $meta = is_string($event->meta_data) ? json_decode($event->meta_data, true) : null;
            $senderId = is_array($meta) ? ($meta[CapellAggregateRoot::META_ACTOR_ID] ?? null) : null;

            if ($senderId !== null && ! array_key_exists((string) $senderId, $names)) {
                $sender = Auth::getProvider()->retrieveById($senderId);
                $name = $sender instanceof Model ? $sender->getAttribute('name') : null;
                $names[(string) $senderId] = is_string($name) && $name !== '' ? $name : null;
            }

            $submissions[(string) $uuid] = [
                $senderId === null ? null : $names[(string) $senderId],
                CarbonImmutable::parse((string) $event->created_at)->toIso8601String(),
            ];
        }

        return $submissions;
    }
}
