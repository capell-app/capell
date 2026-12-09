<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use Illuminate\Contracts\Translation\Translator as TranslatorContract;
use Illuminate\Translation\Translator;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The locales the admin has its own translation files for: the package's language
 * directories plus any the application adds under lang/vendor/capell-admin.
 *
 * Bound as a scoped instance, so the folders are scanned once per request (or queued job) and
 * not once for every language option, header render or locale resolution.
 */
final class ListAdminTranslationLocalesAction
{
    use AsFake;
    use AsObject;

    /** @var list<string>|null */
    private ?array $locales = null;

    /**
     * @return list<string>
     */
    public function handle(): array
    {
        return $this->locales ??= $this->scan();
    }

    /**
     * @return list<string>
     */
    private function scan(): array
    {
        $paths = [lang_path('vendor/capell-admin')];
        $translator = resolve(TranslatorContract::class);

        if ($translator instanceof Translator) {
            $hint = $translator->getLoader()->namespaces()['capell-admin'] ?? null;

            if (is_string($hint)) {
                $paths[] = $hint;
            }
        }

        $locales = [];

        foreach ($paths as $path) {
            foreach (glob($path . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
                $locales[] = basename($directory);
            }
        }

        return array_values(array_unique($locales));
    }
}
