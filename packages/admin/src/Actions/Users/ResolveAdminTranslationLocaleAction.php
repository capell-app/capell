<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Maps a language's locale or code to the admin translation locale that serves it.
 *
 * Language records usually carry a regional locale such as de_DE, while the admin ships
 * its strings under de. The screens that offer or store an admin language need the name
 * the strings are kept under, and not only the lines, which LanguageFallback finds anyway.
 */
final class ResolveAdminTranslationLocaleAction
{
    use AsFake;
    use AsObject;

    public function handle(?string ...$candidates): ?string
    {
        $available = ListAdminTranslationLocalesAction::run();

        foreach ($candidates as $candidate) {
            $locale = str_replace('-', '_', trim((string) $candidate));

            if ($locale === '') {
                continue;
            }

            $language = strtolower(explode('_', $locale)[0]);

            foreach ([$locale, $language] as $option) {
                if (in_array($option, $available, true)) {
                    return $option;
                }
            }
        }

        return null;
    }
}
