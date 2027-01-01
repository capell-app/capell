<?php

declare(strict_types=1);

namespace Capell\Core\Support\Publishing;

use Capell\Core\Contracts\Media\ShownThroughRecords;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\Site;
use Capell\Core\Models\Taxonomy;
use Capell\Core\Models\Term;
use Capell\Core\Models\TermPropertyValue;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Media\MediaLinkedInText;
use Capell\Core\Support\Media\MediaUse;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Whether a change to a picture, or another library file, must be made by somebody who can publish where it is shown.
 *
 * It follows the same review as the page: a file on a page visitors see, on a page-like record such as an article,
 * or on the site itself (its settings, a menu, a layout, a theme, a live shared section) is changed by a person who
 * may publish there. A file only drafts use, or nothing uses, is not held back.
 */
final class MediaReviewGuard
{
    /** @var list<string> the records {@see self::forNewRecord()} is adding pictures to at this moment */
    private static array $newRecords = [];

    /**
     * Adds pictures, and their words, to a record that was made in this request, such as the layout of a copied page.
     * No visitor sees the record yet, so a person who may not publish can add them too. Only this record is let
     * through: any other stays held back meanwhile, and so does a record that was stored before. Do not pass a record
     * that is already in use.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $addPictures
     * @return TResult
     */
    public static function forNewRecord(Model $record, Closure $addPictures): mixed
    {
        if (! $record->wasRecentlyCreated) {
            return $addPictures();
        }

        $before = self::$newRecords;
        self::$newRecords[] = self::identify($record);

        try {
            return $addPictures();
        } finally {
            self::$newRecords = $before;
        }
    }

    public static function requiresReview(?Authenticatable $actor, Media $media): bool
    {
        return self::recordNeedingReview($actor, $media) instanceof Model;
    }

    /**
     * The first record visitors see with this file on it that the person may not publish, if there is one.
     *
     * @param  bool  $includingPastedLinks  also read stored text for the file's own address. That reads all text of
     *                                      the install, so it is asked before a write and never for a list.
     */
    public static function recordNeedingReview(?Authenticatable $actor, Media $media, bool $includingPastedLinks = false): ?Model
    {
        // A file added to a copy held for review may name the live page as its owner. Visitors do not get it yet.
        if (PageReviewGuard::isStagedCopy($media)) {
            return null;
        }

        return self::firstNeedingReview($actor, self::holders($media, $includingPastedLinks));
    }

    /**
     * The same question for a package that keeps its files in a library of its own and knows what uses each.
     *
     * @param  iterable<Model>  $holders
     */
    public static function firstNeedingReview(?Authenticatable $actor, iterable $holders): ?Model
    {
        if ($actor instanceof Authenticatable && SiteAccess::forActor($actor)->isGlobal()) {
            return null;
        }

        $asked = [];

        foreach ($holders as $holder) {
            foreach (self::shownRecords($holder) as $record) {
                $key = self::identify($record);

                if (isset($asked[$key])) {
                    continue;
                }

                $asked[$key] = true;

                if ($record instanceof Page) {
                    // The page's own rules ask its type and its site.
                    $record->loadMissing(['blueprint', 'site']);
                }

                if (self::visitorsSee($record, $actor) && (! $actor instanceof Authenticatable || ! self::mayPublish($actor, $record))) {
                    return $record;
                }
            }
        }

        return null;
    }

    /**
     * Refuses a change to a file that needs review for the signed-in person. Writes with nobody signed in (the
     * console, queued jobs) are not a person's changes and carry on, as they do for a page.
     *
     * @throws AuthorizationException
     */
    public static function refuseUnreviewedChange(Media $media, bool $includingPastedLinks = false): void
    {
        $actor = auth()->user();

        if ($actor instanceof Authenticatable && self::recordNeedingReview($actor, $media, $includingPastedLinks) instanceof Model) {
            throw new AuthorizationException((string) __('capell::message.media_change_needs_review'));
        }
    }

    /** A page that is not saved, on the site the record belongs to. A record all sites share is judged on the site in use. */
    public static function pageOnItsSite(Model $record): ?Page
    {
        $siteId = match (true) {
            $record instanceof Site => $record->getKey(),
            $record instanceof Term => Taxonomy::query()->withoutGlobalScopes()->whereKey($record->getAttribute('taxonomy_id'))->value('site_id'),
            default => $record->getAttributes()['site_id'] ?? null,
        };

        $siteId ??= PermissionTeamContext::activeTeamId() ?? Site::query()->withoutGlobalScopes()->orderByDesc('default')->orderBy('id')->value('id');

        if (! is_numeric($siteId)) {
            return null;
        }

        $page = (new Page)->forceFill(['site_id' => (int) $siteId]);

        // No page type, so no page type's own restrictions.
        return $page->setRelation('blueprint', new Blueprint);
    }

    /**
     * Everything that uses the file, whatever site or workspace it is in.
     *
     * @return iterable<Model>
     */
    private static function holders(Media $media, bool $includingPastedLinks): iterable
    {
        $ownerType = $media->getAttribute('model_type');
        $keptInLibrary = is_string($ownerType)
            && in_array($ownerType, MediaUse::morphTypes(new Site), true)
            && in_array($media->collection_name, MediaUse::LIBRARY_COLLECTIONS, true);

        if (! $keptInLibrary) {
            yield from self::find($ownerType, [$media->getAttribute('model_id')]);
        }

        if ($media->exists) {
            yield from self::records(AssetAttachment::query()->withoutGlobalScopes()
                ->where('asset_type', $media->getMorphClass())
                ->where('asset_id', (string) $media->getKey())
                ->toBase()->get(['related_type as type', 'related_id as id'])->all());

            yield from self::find(Page::class, PagePropertyValue::query()->withoutGlobalScopes()->where('media_id', $media->getKey())->pluck('page_id')->all());
            yield from self::find(Term::class, TermPropertyValue::query()->withoutGlobalScopes()->where('media_id', $media->getKey())->pluck('term_id')->all());

            // Packages record the files their own records use here, such as a picture placed in a widget.
            yield from self::records(ContentGraphEdge::query()->withoutGlobalScopes()
                ->whereIn('target_type', MediaUse::morphTypes($media))
                ->where('target_id', $media->getKey())
                ->toBase()->get(['source_type as type', 'source_id as id'])->all());

            if ($includingPastedLinks) {
                yield from MediaLinkedInText::recordsLinkingTo($media);
            }
        }
    }

    /**
     * The records a visitor meets the holder on: itself, or what it is part of.
     *
     * @param  array<string, true>  $seen
     * @return iterable<Model>
     */
    private static function shownRecords(Model $holder, array $seen = []): iterable
    {
        $key = self::identify($holder);

        if (isset($seen[$key]) || in_array($key, self::$newRecords, true)) {
            return;
        }

        $seen[$key] = true;

        if ($holder instanceof Translation) {
            foreach (self::find($holder->getAttribute('translatable_type'), [$holder->getAttribute('translatable_id')]) as $translated) {
                yield from self::shownRecords($translated, $seen);
            }

            return;
        }

        // A property is part of the page or term it belongs to.
        $propertyOf = match (true) {
            $holder instanceof PagePropertyValue => self::find(Page::class, [$holder->getAttribute('page_id')]),
            $holder instanceof TermPropertyValue => self::find(Term::class, [$holder->getAttribute('term_id')]),
            default => null,
        };

        if ($propertyOf !== null) {
            yield from $propertyOf;

            return;
        }

        if (! $holder instanceof ShownThroughRecords) {
            yield $holder;

            return;
        }

        // A section that is a draft itself shows nothing, wherever it is placed.
        if (PageReviewGuard::isStagedCopy($holder) || ($holder instanceof Publishable && ! self::isLive($holder))) {
            return;
        }

        foreach ($holder->recordsShowingIt() as $record) {
            yield from self::shownRecords($record, $seen);
        }
    }

    /**
     * A page and a page-like record follow the page's own rule. Anything else visitors can meet, such as a menu, a
     * layout or the site itself, is live unless its own dates say otherwise. A record of any other kind, such as
     * somebody's own account, is not part of the site's pages and keeps the rules it has.
     */
    private static function visitorsSee(Model $record, ?Authenticatable $actor): bool
    {
        if (PageReviewGuard::isStagedCopy($record)) {
            return false;
        }

        if ($record instanceof Pageable && $record instanceof Publishable) {
            return PageReviewGuard::requiresReview($actor, $record);
        }

        if ($record instanceof Publishable) {
            return self::isLive($record);
        }

        return $record instanceof Site
            || $record instanceof Layout
            || $record instanceof Theme
            || $record instanceof Blueprint
            || $record instanceof Term;
    }

    private static function identify(Model $record): string
    {
        return $record::class . ':' . $record->getKey();
    }

    private static function isLive(Publishable $record): bool
    {
        return in_array($record->publishVisibilityState(), [PublishVisibilityStateEnum::published, PublishVisibilityStateEnum::scheduled], true);
    }

    /**
     * A page or page-like record is asked about itself. The rest of the site has no publish right of its own, so
     * it is open to somebody who may change that record, and to somebody who may publish pages on its site.
     */
    private static function mayPublish(Authenticatable $actor, Model $record): bool
    {
        if (PageReviewGuard::mayPublish($actor, $record)) {
            return true;
        }

        if ($record instanceof Pageable) {
            return false;
        }

        $page = self::pageOnItsSite($record);

        return $page instanceof Page && PageReviewGuard::mayPublish($actor, $page);
    }

    /**
     * @param  array<array-key, object>  $rows  each with a type and an id
     * @return iterable<Model>
     */
    private static function records(array $rows): iterable
    {
        $ids = [];

        foreach ($rows as $row) {
            ['type' => $type, 'id' => $id] = get_object_vars($row);
            $ids[(string) $type][] = $id;
        }

        foreach ($ids as $type => $keys) {
            yield from self::find($type, $keys);
        }
    }

    /**
     * Records are read without global scopes, so neither the bin nor an open workspace hides one.
     *
     * @param  array<array-key, mixed>  $ids
     * @return iterable<Model>
     */
    private static function find(mixed $type, array $ids): iterable
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (mixed $id): bool => is_int($id) || (is_string($id) && $id !== ''))));

        if (! is_string($type) || $type === '' || $ids === [] || ! MediaUse::canReadOwners($type)) {
            return [];
        }

        /** @var class-string<Model> $class */
        $class = Relation::getMorphedModel($type) ?? $type;

        return (new $class)->newQueryWithoutScopes()->whereKey($ids)->get();
    }
}
