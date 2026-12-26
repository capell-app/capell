<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Translations;

use Capell\Core\Models\Language;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Translations\ReferenceTranslation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The default-language fields that changed since a translation was last saved, addressed as `title`, `content.<key>`
 * and `meta.<key>`. Returns null when the translation has no recorded fingerprints yet (saved before tracking began)
 * or has those of another language than it is measured against now, so callers can fall back to comparing save times.
 *
 * @method static list<string>|null run(Translation $translation, Translation $defaultTranslation)
 */
final class ResolveChangedSourceFieldsAction
{
    use AsFake;
    use AsObject;

    /** @return list<string>|null */
    public function handle(Translation $translation, Translation $defaultTranslation): ?array
    {
        $recorded = $translation->getAttribute('source_fingerprints');

        if (! is_array($recorded)) {
            return null;
        }

        $languageId = $recorded[ReferenceTranslation::LANGUAGE_KEY] ?? null;
        unset($recorded[ReferenceTranslation::LANGUAGE_KEY]);

        if (! $this->wasTakenFrom($languageId, $defaultTranslation)) {
            return null;
        }

        $current = FingerprintTranslationFieldsAction::run($defaultTranslation);
        $changed = [];

        foreach ($current as $field => $fingerprint) {
            if (($recorded[$field] ?? null) !== $fingerprint) {
                $changed[] = $field;
            }
        }

        foreach (array_keys($recorded) as $field) {
            if (! array_key_exists((string) $field, $current)) {
                $changed[] = (string) $field;
            }
        }

        sort($changed);

        return $changed;
    }

    private function wasTakenFrom(mixed $languageId, Translation $defaultTranslation): bool
    {
        if (is_numeric($languageId)) {
            return (int) $languageId === (int) $defaultTranslation->language_id;
        }

        // Before the language was stored with them, they were always those of the installation's default language.
        $defaultTranslation->loadMissing('language');
        $language = $defaultTranslation->getRelation('language');

        return $language instanceof Language && $language->isDefault();
    }
}
