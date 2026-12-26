<?php

declare(strict_types=1);

namespace Capell\Core\Support\Translations;

use Capell\Core\Actions\Translations\FingerprintTranslationFieldsAction;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The translation the others of a record are measured against: the one in the default language of the record's
 * site. A record without a site, or without a row in that language, is measured against the installation's
 * default language.
 */
final class ReferenceTranslation
{
    /** Stands beside the fingerprints of the fields: the language they were taken from. */
    public const string LANGUAGE_KEY = 'language_id';

    /**
     * What a translation remembers of its source: the fingerprint of every field, and the language they are in.
     *
     * @return array<string, int|string>
     */
    public static function fingerprints(Translation $source): array
    {
        return [...FingerprintTranslationFieldsAction::run($source), self::LANGUAGE_KEY => (int) $source->language_id];
    }

    /** The default language of the site a record belongs to, or null for a record without a site. */
    public static function siteLanguageId(Model $record): ?int
    {
        if ($record instanceof Site) {
            return self::id($record->getAttribute('language_id'));
        }

        if (! method_exists($record, 'site') || ! $record->site() instanceof BelongsTo) {
            return null;
        }

        $site = $record->relationLoaded('site') ? $record->getRelation('site') : $record->site()->withoutGlobalScopes()->first();

        return $site instanceof Model ? self::id($site->getAttribute('language_id')) : null;
    }

    /** @param  Builder<covariant Model>  $translations  All translations of one record. */
    public static function find(Builder $translations, ?int $siteLanguageId): ?Translation
    {
        $candidates = $translations
            ->where(static fn (Builder $query): Builder => $query
                ->whereRelation('language', 'default', true)
                ->when($siteLanguageId !== null, static fn (Builder $query): Builder => $query->orWhere($query->qualifyColumn('language_id'), $siteLanguageId)))
            ->get()
            ->whereInstanceOf(Translation::class);

        return $candidates->first(static fn (Translation $translation): bool => (int) $translation->language_id === $siteLanguageId)
            ?? $candidates->first();
    }

    private static function id(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
