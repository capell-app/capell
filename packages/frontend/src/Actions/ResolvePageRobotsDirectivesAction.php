<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\TranslationResolutionData;
use Capell\Core\Models\Language;
use Capell\Core\Support\PublicRead\RobotsDirectives;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static array<int, string> run(Pageable $page, ?Language $language = null)
 */
final class ResolvePageRobotsDirectivesAction
{
    use AsFake;
    use AsObject;

    /**
     * @return array<int, string>
     */
    public function handle(Pageable $page, ?Language $language = null): array
    {
        $translation = $page->relationLoaded('translation') ? $page->translation : null;
        $fallback = [];

        if ($language instanceof Language) {
            $resolution = TranslationResolutionData::forLoaded($page, $language);
            $translation = $resolution?->translation ?? ($page->relationLoaded('translations')
                ? $page->translations->firstWhere('language_id', $language->id)
                : null);

            // Content served from a fallback language duplicates the source page under
            // another language's URL; it is not a translation search engines should index.
            if ($resolution?->isFallback() === true) {
                $fallback = ['noindex'];
            }
        }

        return array_values(array_unique([
            ...RobotsDirectives::read(data_get($page->meta, 'robots', [])),
            ...RobotsDirectives::read($translation?->getMeta('robots') ?? []),
            ...$fallback,
        ]));
    }
}
