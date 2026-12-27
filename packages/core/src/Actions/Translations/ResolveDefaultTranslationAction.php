<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Translations;

use Capell\Core\Models\Translation;
use Capell\Core\Support\Translations\ReferenceTranslation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The sibling in the default language of the record's site, or null when the translation is itself that row or its
 * record has none. Without a site, or without a row in the site's language, the installation's default language
 * counts. Queries by the translation's own morph columns, so it loads no relations on the given model.
 *
 * @method static Translation|null run(Translation $translation)
 */
final class ResolveDefaultTranslationAction
{
    use AsFake;
    use AsObject;

    public function handle(Translation $translation): ?Translation
    {
        $translatableType = $translation->getAttribute('translatable_type');
        $translatableId = $translation->getAttribute('translatable_id');

        if ($translatableType === null || $translatableId === null) {
            return null;
        }

        $query = Translation::query()
            ->where('translatable_type', $translatableType)
            ->where('translatable_id', $translatableId);

        $siteLanguageId = $this->siteLanguageId((string) $translatableType, $translatableId);
        $languageId = (int) $translation->getAttribute('language_id');

        if ($languageId === $siteLanguageId) {
            return null;
        }

        if ($translation->exists) {
            $query->whereKeyNot($translation->getKey());
        }

        $default = ReferenceTranslation::find($query, $siteLanguageId);

        if (! $default instanceof Translation || (int) $default->getAttribute('language_id') === $languageId) {
            return null;
        }

        return $default;
    }

    private function siteLanguageId(string $translatableType, mixed $translatableId): ?int
    {
        $class = Relation::getMorphedModel($translatableType) ?? $translatableType;

        if (! is_a($class, Model::class, true)) {
            return null;
        }

        $record = $class::query()->withoutGlobalScopes()->whereKey($translatableId)->first();

        return $record instanceof Model ? ReferenceTranslation::siteLanguageId($record) : null;
    }
}
