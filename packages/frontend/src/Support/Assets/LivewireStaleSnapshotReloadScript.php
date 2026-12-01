<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Assets;

use Capell\Core\Contracts\Security\ProvidesCspHashSources;
use Capell\Core\Support\Security\CspHashSource;
use Illuminate\Support\Facades\File;
use Override;
use RuntimeException;

/**
 * The inline script that offers a reload when a Livewire update from a page rendered by an earlier
 * release is refused with a 404 (see resources/js/livewire-stale-snapshot-reload.js), with its prompt
 * translated for the page's language. It is inlined, so the hash of each locale's script is offered
 * to hosts that build a hash-based CSP.
 */
final class LivewireStaleSnapshotReloadScript implements ProvidesCspHashSources
{
    private const string MESSAGE_PLACEHOLDER = "'__CAPELL_STALE_SNAPSHOT_RELOAD_MESSAGE__'";

    public function content(?string $locale = null): string
    {
        $message = __('capell-frontend::messages.livewire_stale_snapshot_reload', [], $locale);

        // JSON_HEX_TAG keeps any < or > in a translation from closing the inline script element.
        return str_replace(self::MESSAGE_PLACEHOLDER, json_encode($message, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $this->template());
    }

    /**
     * Hashes the script for every locale the host can translate the prompt into: the application's
     * locales and each locale with a Frontend translation file, published overrides included.
     */
    #[Override]
    public function scriptHashSources(): array
    {
        $locales = collect([config('app.locale'), config('app.fallback_locale')])
            ->merge($this->localeDirectories(dirname(__DIR__, 3) . '/resources/lang'))
            ->merge($this->localeDirectories(lang_path('vendor/capell-frontend')))
            ->filter(fn (mixed $locale): bool => is_string($locale) && $locale !== '')
            ->unique();

        return array_values($locales
            ->map(fn (string $locale): string => CspHashSource::forContent($this->content($locale)))
            ->unique()
            ->all());
    }

    #[Override]
    public function styleHashSources(): array
    {
        return [];
    }

    private function template(): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/livewire-stale-snapshot-reload.js');

        throw_unless(is_string($source) && str_contains($source, 'interceptRequest') && str_contains($source, self::MESSAGE_PLACEHOLDER), RuntimeException::class, 'The Livewire stale snapshot reload script is missing from the Frontend package.');

        // The plan renderer emits inline scripts with any closing script tag escaped, so the hash
        // only matches the emitted bytes while the source has none.
        throw_if(stripos($source, '</script') !== false, RuntimeException::class, 'The Livewire stale snapshot reload script must not contain a closing script tag.');

        return $source;
    }

    /**
     * @return list<string>
     */
    private function localeDirectories(string $path): array
    {
        return File::isDirectory($path) ? array_values(array_map(basename(...), File::directories($path))) : [];
    }
}
