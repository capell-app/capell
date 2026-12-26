<?php

declare(strict_types=1);

namespace Capell\Core\Support\Locale;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Translation\Loader;
use Illuminate\Contracts\Translation\Translator as TranslatorContract;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

/**
 * Lets a regional locale use the words of its language before those of the fallback language.
 *
 * A language is usually stored as de_DE, while its words are kept under de. Laravel looks in de_DE and then goes
 * straight to the fallback, so a German site was in English wherever nobody had written the same words again for de_DE.
 * The locale itself stays regional, and with it dates and numbers.
 */
final class LanguageFallback
{
    /**
     * Registered before the application's own providers, so whatever it sets on its translator or loader comes later and
     * stays.
     */
    public static function register(Application $app): void
    {
        $app->extend('translation.loader', static fn (Loader $loader, Application $app): Loader => $loader::class === FileLoader::class
            ? LanguageFallbackLoader::from($loader, $app->make(Filesystem::class))
            : $loader);

        $app->extend('translator', static function (TranslatorContract $translator): TranslatorContract {
            if ($translator instanceof Translator) {
                $translator->determineLocalesUsing(self::locales(...));
            }

            return $translator;
        });
    }

    /**
     * @param  array<array-key, string>  $locales
     * @return list<string> [de_DE, en] becomes [de_DE, de, en]
     */
    public static function locales(array $locales): array
    {
        return array_values(array_unique(array_merge(...array_map(self::chain(...), array_values($locales)))));
    }

    /** @return non-empty-list<string> the locale and what is left of it without its region: de_DE, de */
    public static function chain(string $locale): array
    {
        $chain = [$locale];

        while (preg_match('/\A(.+)[_-][^_-]+\z/', $locale, $match) === 1) {
            $chain[] = $locale = $match[1];
        }

        return $chain;
    }
}
