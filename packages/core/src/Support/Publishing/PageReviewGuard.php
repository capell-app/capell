<?php

declare(strict_types=1);

namespace Capell\Core\Support\Publishing;

use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Contracts\Publishable;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Whether someone's changes to a page must go to review instead of onto the page.
 *
 * They must when an installed package can stage page edits for review (it binds
 * {@see self::HANDLER} with a `stageForReview` method, as Publishing Studio does),
 * the record is the page itself rather than a staged copy, visitors see it or will
 * see it (anything but a page that has never been published), and the person may
 * not publish it. Without such a package there is no review to protect, so nothing
 * changes.
 */
final class PageReviewGuard
{
    public const string HANDLER = 'capell.workspace.page-draft-handler';

    /** The installed handler that can stage page edits for review, if any. */
    public static function handler(): ?object
    {
        if (! app()->bound(self::HANDLER)) {
            return null;
        }

        $handler = resolve(self::HANDLER);

        return is_object($handler) && is_callable([$handler, 'stageForReview']) ? $handler : null;
    }

    /**
     * @param  bool  $includingStagedCopies  also for a staged copy, for a write
     *                                       that reaches shared live rows (a
     *                                       layout) wherever it is started from
     */
    public static function requiresReview(?Authenticatable $actor, Model $record, bool $includingStagedCopies = false): bool
    {
        if (! $record instanceof Publishable || self::handler() === null) {
            return false;
        }

        // A staged copy is the review itself; saving it never reaches visitors.
        if (! $includingStagedCopies && self::isStagedCopy($record)) {
            return false;
        }

        if (self::visibleState($record) === PublishVisibilityStateEnum::draft) {
            return false;
        }

        return ! $actor instanceof Authenticatable || ! PublishAbility::allows($actor, $record);
    }

    /**
     * Whether the record, or any page beneath it that visitors see, needs review for this person.
     *
     * Deleting a page deletes everything beneath it and moving it rewrites the web addresses of
     * everything beneath it, so a never-published parent does not make that safe while a live child
     * sits under it.
     */
    public static function requiresReviewIncludingDescendants(?Authenticatable $actor, Model $record): bool
    {
        if (self::requiresReview($actor, $record)) {
            return true;
        }

        if (! $record instanceof Publishable || self::handler() === null || ! method_exists($record, 'descendants')) {
            return false;
        }

        // A draft is a far-future placeholder (see PublishSentinel); everything else is, or will be, visible.
        $draftBoundary = CarbonImmutable::now()->addYears(PublishSentinel::DRAFT_BOUNDARY_YEARS);
        $descendants = $record->descendants();

        if (! $descendants instanceof Builder && ! $descendants instanceof Relation) {
            return false;
        }

        foreach ($descendants->with(['blueprint', 'site'])->where(fn (Builder $query): Builder => $query->whereNull('visible_from')->orWhere('visible_from', '<=', $draftBoundary))->lazy() as $descendant) {
            if ($descendant instanceof Model && self::requiresReview($actor, $descendant)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a change to when the record is visible (back to draft, a
     * cancelled schedule, a restored version) is refused: it needs review, or
     * the record is a staged copy the installed handler no longer lets the
     * signed-in person save (it is in review, approved or published), whose
     * dates would otherwise go live unreviewed when the copy is published.
     */
    public static function refusesPublicationChange(?Authenticatable $actor, Model $record): bool
    {
        if (self::requiresReview($actor, $record)) {
            return true;
        }

        return self::isLockedStagedCopy($record);
    }

    /**
     * Whether the record is a staged copy that the installed handler does not
     * let the signed-in person save.
     */
    public static function isLockedStagedCopy(Model $record): bool
    {
        if (! self::isStagedCopy($record)) {
            return false;
        }

        $handler = self::handler();

        return $handler !== null
            && is_callable([$handler, 'canSaveRecord'])
            && ! $handler->canSaveRecord($record);
    }

    /**
     * Whether the record is a copy staged in a workspace rather than the row
     * visitors are served.
     */
    public static function isStagedCopy(Model $record): bool
    {
        $workspaceId = $record->getAttributes()['workspace_id'] ?? 0;

        return is_numeric($workspaceId) && (int) $workspaceId > 0;
    }

    /**
     * Runs a lookup of the record a key names where that record lives: a copy
     * staged for review is only visible inside its workspace, which the
     * handler enters when the actor may use it.
     *
     * @template TReturn
     *
     * @param  class-string<Model>  $modelClass
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function runForRecordKey(string $modelClass, int|string $key, callable $callback): mixed
    {
        $handler = self::handler();

        if ($handler === null || ! is_callable([$handler, 'runForRecordKey'])) {
            return $callback();
        }

        return $handler->runForRecordKey($modelClass, $key, $callback);
    }

    /**
     * A trashed page is judged by its dates, so one that was never published
     * stays a draft: restoring it shows visitors nothing.
     */
    private static function visibleState(Model&Publishable $record): PublishVisibilityStateEnum
    {
        if (! method_exists($record, 'trashed') || ! $record->trashed()) {
            return $record->publishVisibilityState();
        }

        $from = $record->getAttribute('visible_from');
        $until = $record->getAttribute('visible_until');

        return PublishVisibilityStateEnum::fromDates(
            $from instanceof DateTimeInterface ? $from : null,
            $until instanceof DateTimeInterface ? $until : null,
            trashed: false,
        );
    }
}
