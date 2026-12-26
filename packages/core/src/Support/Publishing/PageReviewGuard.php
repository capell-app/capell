<?php

declare(strict_types=1);

namespace Capell\Core\Support\Publishing;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Whether someone's changes to a page must wait for a person who can publish it.
 *
 * They must when the record is the page itself rather than a staged copy, visitors see
 * it or will see it, and the person may not publish it. An installed package that can
 * stage page edits (it binds {@see self::HANDLER} with a `stageForReview` method, as
 * Publishing Studio does) keeps those changes in a copy for review; without one they are
 * kept in the page's draft, which only somebody who may publish puts live. A new record is never
 * held back while the handler stages new records (see {@see self::stagesNewRecords()}).
 *
 * A page that was taken off the site is held back only while its changes can be staged.
 * Without a handler visitors see nothing of it, so it can be edited and sent for review
 * like a page that has never been published; only putting it back needs the publish right.
 */
final class PageReviewGuard
{
    public const string HANDLER = 'capell.workspace.page-draft-handler';

    /** The record whose dates an authorised publication transition is writing now, if any. */
    private static ?Model $transitioning = null;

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
     * Whether a changed copy of this record can be held for review: a handler is installed and the record is
     * a page. The handler can say no for a page with `stagesChangesTo()`, as when its site does not work with
     * copies. Changes to a live record that cannot be staged are kept in its draft (see {@see PageDraft}).
     */
    public static function canStage(Model $record): bool
    {
        $handler = $record instanceof Page ? self::handler() : null;

        return $handler !== null
            && (! is_callable([$handler, 'stagesChangesTo']) || $handler->stagesChangesTo($record) === true);
    }

    /**
     * @param  bool  $includingStagedCopies  also for a staged copy, for a write
     *                                       that reaches shared live rows (a
     *                                       layout) wherever it is started from
     */
    public static function requiresReview(?Authenticatable $actor, Model $record, bool $includingStagedCopies = false): bool
    {
        if (! $record instanceof Publishable) {
            return false;
        }

        // A staged copy is the review itself; saving it never reaches visitors.
        if (! $includingStagedCopies && self::isStagedCopy($record)) {
            return false;
        }

        // A page created inside an open workspace is staged there and goes live only when the workspace is published.
        if (! $record->exists && self::stagesNewRecords()) {
            return false;
        }

        $state = self::visibleState($record);

        if ($state === PublishVisibilityStateEnum::draft) {
            return false;
        }

        if ($state === PublishVisibilityStateEnum::expired && ! self::canStage($record)) {
            return false;
        }

        return ! $actor instanceof Authenticatable || ! self::mayPublish($actor, $record);
    }

    /**
     * Whether the record, or any page beneath it that visitors see, needs review for this person.
     *
     * Deleting a page deletes everything beneath it, and moving or renaming it rewrites the web
     * addresses of everything beneath it, so a never-published parent does not make that safe while
     * a live child sits under it.
     *
     * Cheap on purpose, because the Pages list asks it for every row: someone who may publish the
     * page itself is taken to be able to publish what sits beneath it, and anyone else costs one
     * existence query for a page that is, or will be, visible.
     */
    public static function requiresReviewIncludingDescendants(?Authenticatable $actor, Model $record): bool
    {
        if (self::requiresReview($actor, $record)) {
            return true;
        }

        if (! $record instanceof Publishable || ! method_exists($record, 'descendants')) {
            return false;
        }

        if ($actor instanceof Authenticatable && self::mayPublish($actor, $record)) {
            return false;
        }

        $descendants = $record->descendants();

        if (! $descendants instanceof Builder && ! $descendants instanceof Relation) {
            return false;
        }

        $now = CarbonImmutable::now();
        // A draft is a far-future placeholder (see PublishSentinel); everything else is, or will be, visible.
        $draftBoundary = $now->addYears(PublishSentinel::DRAFT_BOUNDARY_YEARS);

        return $descendants
            ->where(fn (Builder $query): Builder => $query->whereNull('visible_from')->orWhere('visible_from', '<=', $draftBoundary))
            // The same rule as for the page itself: taken off the site counts only while changes can be staged.
            ->unless(self::canStage($record), fn (Builder $query): Builder => $query
                ->where(fn (Builder $query): Builder => $query->whereNull('visible_until')->orWhere('visible_until', '>', $now)))
            ->exists();
    }

    /**
     * Whether restoring an earlier version of the page would change what visitors see now, put it live again, or give it a slug or
     * parent that would carry the live pages beneath it with it, for someone whose changes need review.
     * A version restore writes the snapshot with model events off, so it never meets the checks on
     * those events and has to ask here instead.
     *
     * @param  array<string, mixed>  $state  the serialised page state being restored
     */
    public static function restoreNeedsReview(?Authenticatable $actor, Model $page, array $state): bool
    {
        if (! $actor instanceof Authenticatable || ! $page instanceof Publishable) {
            return false;
        }

        if (self::requiresReview($actor, $page)) {
            return true;
        }

        $attributes = (array) ($state['attributes'] ?? []);

        // The version's own dates decide whether the page is visible once it is restored.
        $restored = clone $page;
        $restored->forceFill([
            'visible_from' => $attributes['visible_from'] ?? null,
            'visible_until' => $attributes['visible_until'] ?? null,
        ]);

        if (self::requiresReview($actor, $restored)) {
            return true;
        }

        return self::restoreChangesAddress($page, $state) && self::requiresReviewIncludingDescendants($actor, $page);
    }

    /**
     * Whether a page form's data gives the page a new parent or a new slug, either of which rewrites the
     * address of every page beneath it.
     *
     * @param  array<string, mixed>  $data
     */
    public static function formChangesAddress(Model $page, array $data): bool
    {
        if (self::parentChanges($page, $data['parent_id'] ?? null)) {
            return true;
        }

        if (! method_exists($page, 'translations')) {
            return false;
        }

        $stored = $page->translations()->get()->keyBy(fn (Model $translation): int => (int) $translation->getKey());

        return array_any((array) ($data['translations'] ?? []), function (mixed $translation) use ($stored): bool {
            $existing = $stored->get((int) data_get($translation, 'id'));

            return $existing instanceof Model && data_get($translation, 'meta.slug') !== $existing->getAttribute('slug');
        });
    }

    /**
     * Refuses a version restore that {@see self::restoreNeedsReview()} says needs review.
     *
     * @param  array<string, mixed>  $state
     *
     * @throws AuthorizationException
     */
    public static function refuseUnreviewedRestore(Model $page, array $state): void
    {
        if (self::restoreNeedsReview(auth()->user(), $page, $state)) {
            throw new AuthorizationException((string) __('capell::message.page_change_needs_review'));
        }
    }

    /**
     * Refuses a change that would rewrite the address of, or delete, a page visitors see when
     * the signed-in person's changes need review. It is the one check the page policy, the
     * editor and the models all share, so a route that reaches the write by another way is
     * still refused. Writes with nobody signed in (the console, queued jobs, imports) are not
     * a person's changes and carry on.
     *
     * @throws AuthorizationException
     */
    public static function refuseUnreviewedChange(Model $page, bool $includingDescendants = true): void
    {
        $actor = auth()->user();

        if (! $actor instanceof Authenticatable) {
            return;
        }

        $needsReview = $includingDescendants
            ? self::requiresReviewIncludingDescendants($actor, $page)
            : self::requiresReview($actor, $page);

        if ($needsReview) {
            throw new AuthorizationException((string) __('capell::message.page_change_needs_review'));
        }
    }

    /**
     * Refuses new publish or unpublish dates that put the page live, take it down or move either, when the
     * signed-in person may not publish it. The dates are judged before and after, so no form field or tool
     * that writes them directly gets round the publish right. Dates a publication transition writes after its own check are
     * left alone (see {@see self::duringTransition()}).
     *
     * @throws AuthorizationException
     */
    public static function refuseUnreviewedDates(Model $page): void
    {
        $actor = auth()->user();

        if (! $actor instanceof Authenticatable || $page === self::$transitioning || ! $page->isDirty(['visible_from', 'visible_until'])) {
            return;
        }

        $before = clone $page;
        $before->setRawAttributes($page->getRawOriginal(), true);

        if (self::requiresReview($actor, $before) || self::requiresReview($actor, $page)) {
            throw new AuthorizationException((string) __('capell::message.page_change_needs_review'));
        }
    }

    /**
     * Writes a record's dates for a publication transition that has already been authorised, by Core's
     * rule or by the application's own.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function duringTransition(Model $record, callable $callback): mixed
    {
        $previous = self::$transitioning;
        self::$transitioning = $record;

        try {
            return $callback();
        } finally {
            self::$transitioning = $previous;
        }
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
     * Whether a record created now is staged for review rather than saved where visitors see it:
     * the installed handler answers `stagesNewRecords()` with true, as Publishing Studio does while
     * a workspace is open.
     */
    public static function stagesNewRecords(): bool
    {
        $handler = self::handler();

        return $handler !== null
            && is_callable([$handler, 'stagesNewRecords'])
            && $handler->stagesNewRecords() === true;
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
     * Runs the callback where the record's own words and addresses are: those of a copy staged for
     * review are only visible inside its workspace, which the handler enters when the actor may use it.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function runInRecordContext(Model $record, callable $callback): mixed
    {
        $handler = self::isStagedCopy($record) ? self::handler() : null;

        if ($handler === null || ! is_callable([$handler, 'runInRecordContext'])) {
            return $callback();
        }

        return $handler->runInRecordContext($record, $callback);
    }

    /**
     * Roles belong to a site, so the record's own site decides, not the one this person happens to have selected:
     * a right held on another site grants nothing here, and one held on this site is not lost by looking elsewhere.
     */
    public static function mayPublish(Authenticatable $actor, Model $record): bool
    {
        $siteId = $record->getAttributes()['site_id'] ?? null;

        if (! is_numeric($siteId)
            || (! config('permission.teams') && ! InstallMode::isEmbedded())
            || (int) $siteId === (int) PermissionTeamContext::activeTeamId()
            || SiteAccess::forActor($actor)->isGlobal()) {
            return PublishAbility::allows($actor, $record);
        }

        return PermissionTeamContext::run(
            (int) $siteId,
            static fn (): bool => PublishAbility::allows($actor, $record),
            $actor instanceof Model ? $actor : null,
        );
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private static function restoreChangesAddress(Model $page, array $state): bool
    {
        $attributes = (array) ($state['attributes'] ?? []);

        if (self::parentChanges($page, $attributes['parent_id'] ?? null)) {
            return true;
        }

        if (! method_exists($page, 'translations')) {
            return false;
        }

        $current = $page->translations()->get()->mapWithKeys(
            fn (Model $translation): array => [(int) $translation->getAttribute('language_id') => $translation->getAttribute('slug')],
        );

        return array_any((array) ($state['translations'] ?? []), fn ($data): bool => data_get($data, 'meta.slug') !== $current->get((int) data_get($data, 'language_id')));
    }

    /**
     * Whether the given parent differs from the record's own. A record outside the page tree with no
     * parent column (an event, say) has no parent to move it under, so nothing changes; reading the
     * missing column would throw under strict models. A page in the tree is always compared.
     */
    private static function parentChanges(Model $page, mixed $parentId): bool
    {
        $inPageTree = $page instanceof Pageable && $page::hasPageHierarchy();

        if (! $inPageTree && ! array_key_exists('parent_id', $page->getAttributes())) {
            return false;
        }

        return (int) ($parentId ?? 0) !== (int) ($page->getAttribute('parent_id') ?? 0);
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
