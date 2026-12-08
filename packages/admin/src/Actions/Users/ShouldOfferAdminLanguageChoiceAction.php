<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use Capell\Core\Models\Language;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The admin language menu is only worth showing when it can change something: at least two
 * different admin translation locales between the application default and the enabled languages.
 */
final class ShouldOfferAdminLanguageChoiceAction
{
    use AsFake;
    use AsObject;

    public function handle(): bool
    {
        $applicationLocale = config('app.locale');
        $fallbackLocale = config('app.fallback_locale');

        $locales = Language::query()
            ->enabled()
            ->get(['id', 'locale', 'code'])
            ->toBase()
            ->map(fn (Language $language): ?string => ResolveAdminTranslationLocaleAction::run($language->locale, $language->code))
            ->push(ResolveAdminTranslationLocaleAction::run(
                is_string($applicationLocale) ? $applicationLocale : null,
                is_string($fallbackLocale) ? $fallbackLocale : null,
            ))
            ->filter()
            ->unique();

        return $locales->count() >= 2;
    }
}
