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
 * offered to hosts that build a hash-based CSP, and the source carries no comments to keep every
 * page small.
 *
 * What it does, in order: it makes the page's csrf-token meta tag, unless the page already has one
 * (a host layout's own is left alone); it holds the first Livewire action until the visitor's own
 * token has come from the endpoint named on its script tag, so a visit that never writes makes no
 * request; if that request fails the action is sent anyway, so Livewire shows its page-expired
 * prompt instead of losing the click; an update refused with a 419 refetches the token and sends the
 * same action once more, and if that fails Livewire shows its prompt; wire:navigate drops the meta
 * tag with the old head, so it is made again after each navigation.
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
