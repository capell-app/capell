<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Translations;

use Capell\Admin\Data\Translations\LanguageStatusData;
use Capell\Admin\Enums\TranslationBoardStatus;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Where a listed record stands in each language, measured against the default language of its own site. It works
 * on what the list loaded and asks the database nothing: a language the site has and the record lacks is named
 * only when the list loaded the site's languages.
 *
 * @method static list<LanguageStatusData> run(iterable<object> $translations, ?Site $site)
 */
final class BuildLanguageStatusesAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  iterable<object>  $translations  The record's translations, with their languages. A table of an extension may give
     *                                          objects of its own: they are named, without a status.
     * @param  Site|null  $site  The record's site, or null for a record without one.
     * @return list<LanguageStatusData>
     */
    public function handle(iterable $translations, ?Site $site): array
    {
        $translations = collect($translations);
        $reference = $site instanceof Site ? $translations->firstWhere('language_id', $site->language_id) : null;
        $statuses = [];

        foreach ($translations as $translation) {
            $language = data_get($translation, 'language');

            // The words of a deleted language stay stored, and there is nothing left to name them by.
            if (! is_object($language)) {
                continue;
            }

            $statuses[] = $this->status(
                $language,
                $translation instanceof Translation && $reference instanceof Translation ? ResolveTranslationBoardStatusAction::run($translation, $reference) : null,
            );
        }

        if (! $site instanceof Site || ! $site->relationLoaded('languages')) {
            return $statuses;
        }

        /** @var Collection<int, Language> $missing */
        $missing = $site->getRelation('languages')
            ->unique('id')
            // A language that is switched off is not offered on the edit page either.
            ->where('status', true)
            ->whereNotIn('id', $translations->pluck('language_id')->all())
            ->sortBy([['order', 'asc'], ['name', 'asc']]);

        foreach ($missing as $language) {
            $statuses[] = $this->status($language, TranslationBoardStatus::Missing);
        }

        return $statuses;
    }

    private function status(object $language, ?TranslationBoardStatus $status): LanguageStatusData
    {
        $name = data_get($language, 'name');
        $flag = data_get($language, 'flag');

        return new LanguageStatusData(is_string($name) ? $name : '', is_string($flag) && $flag !== '' ? $flag : null, $status);
    }
}
