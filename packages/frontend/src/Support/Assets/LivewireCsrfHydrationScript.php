<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Assets;

use Capell\Core\Contracts\Security\ProvidesCspHashSources;
use Capell\Core\Support\Security\CspHashSource;
use Override;
use RuntimeException;

/**
 * The inline script that fetches a public Livewire page's CSRF token when Livewire first needs it (see
 * resources/js/livewire-csrf-hydration.js). It is inlined into cached public HTML, so its hash is
 * offered to hosts that build a hash-based CSP.
 */
final class LivewireCsrfHydrationScript implements ProvidesCspHashSources
{
    public function content(): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/livewire-csrf-hydration.js');

        throw_unless(is_string($source) && str_contains($source, 'data-livewire-csrf-endpoint'), RuntimeException::class, 'The Livewire CSRF hydration script is missing from the Frontend package.');

        // The plan renderer emits inline scripts with any closing script tag escaped, so the hash
        // only matches the emitted bytes while the source has none.
        throw_if(stripos($source, '</script') !== false, RuntimeException::class, 'The Livewire CSRF hydration script must not contain a closing script tag.');

        return $source;
    }

    #[Override]
    public function scriptHashSources(): array
    {
        return [CspHashSource::forContent($this->content())];
    }

    #[Override]
    public function styleHashSources(): array
    {
        return [];
    }
}
