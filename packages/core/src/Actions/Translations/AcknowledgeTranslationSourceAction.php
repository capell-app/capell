<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Translations;

use Capell\Core\Models\Translation;
use Capell\Core\Support\Translations\ReferenceTranslation;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Records that somebody looked at a translation against its source and left it as it is. It counts only for the
 * version of the source they were shown: when the source changed meanwhile, nothing is recorded, the answer is
 * false and the translation stays open. The translation's words and the time it was last changed are not touched.
 *
 * @method static bool run(Translation $translation, string $seenVersion)
 */
final class AcknowledgeTranslationSourceAction
{
    use AsFake;
    use AsObject;

    /** Names one version of a source by its fields, for handing back to this action. */
    public static function version(Translation $source): string
    {
        return hash('xxh128', json_encode(FingerprintTranslationFieldsAction::run($source), JSON_THROW_ON_ERROR));
    }

    public function handle(Translation $translation, string $seenVersion): bool
    {
        return DB::transaction(static function () use ($translation, $seenVersion): bool {
            $source = ResolveDefaultTranslationAction::run($translation);

            if (! $source instanceof Translation) {
                return false;
            }

            // Read again under a lock, so that a save of the source comes wholly before or wholly after.
            $source = Translation::query()->whereKey($source->getKey())->lockForUpdate()->first();

            if (! $source instanceof Translation || ! hash_equals(self::version($source), $seenVersion)) {
                return false;
            }

            $translation->setAttribute('source_fingerprints', ReferenceTranslation::fingerprints($source));

            Translation::query()->whereKey($translation->getKey())->toBase()
                ->update(['source_fingerprints' => $translation->getAttributes()['source_fingerprints']]);

            $translation->syncOriginalAttribute('source_fingerprints');

            return true;
        });
    }
}
