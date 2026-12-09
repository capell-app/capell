<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use Capell\Core\Models\Language;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class ListAdminLanguageOptionsAction
{
    use AsFake;
    use AsObject;

    /**
     * Enabled languages the admin has translations for; choosing any other would change nothing.
     *
     * @return Collection<int, string>
     */
    public function handle(): Collection
    {
        return Language::query()
            ->enabled()
            ->ordered()
            ->get(['id', 'name', 'locale', 'code'])
            ->filter(fn (Language $language): bool => ResolveAdminTranslationLocaleAction::run($language->locale, $language->code) !== null)
            ->toBase()
            ->mapWithKeys(fn (Language $language): array => [$language->getKey() => $language->name]);
    }
}
