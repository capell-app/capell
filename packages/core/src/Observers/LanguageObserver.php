<?php

declare(strict_types=1);

namespace Capell\Core\Observers;

use Capell\Core\Actions\Translations\HydratePageLanguagesAction;
use Capell\Core\Actions\Translations\ResolveLanguageFallbackChainAction;
use Capell\Core\Actions\Translations\ValidateLanguageFallbackAction;
use Capell\Core\Enums\CacheEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Support\CapellCoreHelper;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class LanguageObserver
{
    /**
     * Rejects a fallback that points at the language itself or loops back to it,
     * whichever path saved it (admin, API or SiteSpec import).
     *
     * @throws ValidationException
     */
    public function saving(Language $language): void
    {
        // The unique default_marker lets the database refuse a second live default language.
        if ($this->hasDefaultMarker($language)) {
            $marked = $language->isDefault() && ! $language->trashed();

            // A bulk soft delete writes deleted_at without model events, so a deleted former default can still
            // hold the marker; it never blocks a live language.
            if ($marked) {
                $language->newQueryWithoutScopes()->whereNotNull('deleted_at')->whereNotNull('default_marker')->update(['default_marker' => null]);
            }

            $language->setAttribute('default_marker', $marked ? 1 : null);
        }

        if (! $language->isDirty('fallback_language_id')) {
            return;
        }

        $reason = ValidateLanguageFallbackAction::run(
            $language->exists ? (int) $language->getKey() : null,
            $language->fallback_language_id,
        );

        if ($reason !== null) {
            throw ValidationException::withMessages(['fallback_language_id' => $reason]);
        }
    }

    public function saved(Language $language): void
    {
        // The hydrator remembers the languages it read during this request.
        app()->forgetInstance(HydratePageLanguagesAction::class);
        CapellCore::removeCacheKey(CacheEnum::LanguageLocales->value);
        CapellCore::removeCacheKey(ResolveLanguageFallbackChainAction::CACHE_KEY);
        // Inside a transaction another request can cache the pre-commit map between the
        // flush above and the commit, so the map is flushed again once the change commits.
        $language->getConnection()->afterCommit(static function (): void {
            CapellCore::removeCacheKey(ResolveLanguageFallbackChainAction::CACHE_KEY);
        });

        CapellCoreHelper::flushCache([
            CacheEnum::HasDefaultLanguage,
            CacheEnum::LanguageByIdOrSite,
            CacheEnum::SiteLanguages,
            // raw non-enum cache keys
            'language-codes-by-ids',
            'languages-by-codes',
            CacheEnum::RelationExists,
        ]);
    }

    public function deleted(Language $language): void
    {
        // A soft delete only writes deleted_at, so the marker is cleared here to let another language be the default.
        if (! $language->isForceDeleting() && $this->hasDefaultMarker($language) && $language->getAttribute('default_marker') !== null) {
            $language->newQueryWithoutScopes()->whereKey($language->getKey())->update(['default_marker' => null]);
            $language->setAttribute('default_marker', null);
            $language->syncOriginalAttribute('default_marker');
        }

        $this->saved($language);
    }

    /**
     * A default language restored while another is the default comes back as an ordinary language, since an
     * install has one default.
     */
    public function restoring(Language $language): void
    {
        if ($language->isDefault() && Language::query()->default()->whereKeyNot($language->getKey())->exists()) {
            $language->setAttribute('default', false);
        }
    }

    public function restored(Language $language): void
    {
        $this->saved($language);
    }

    /** Before the migration that adds it has run, as during an upgrade, there is no marker to keep. */
    private function hasDefaultMarker(Language $language): bool
    {
        return Schema::hasColumn($language->getTable(), 'default_marker');
    }
}
