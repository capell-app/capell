<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Assets;

use Capell\Core\Contracts\Security\ProvidesCspHashSources;
use Capell\Core\Support\Security\CspHashSource;
use Override;
use RuntimeException;

/**
 * The inline script that offers a reload when a Livewire update from a page rendered by an earlier
 * release is refused with a 404 (see resources/js/livewire-stale-snapshot-reload.js). It is inlined,
 * so its hash is offered to hosts that build a hash-based CSP.
 */
final class LivewireStaleSnapshotReloadScript implements ProvidesCspHashSources
{
    public function source(): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/livewire-stale-snapshot-reload.js');

        throw_unless(is_string($source) && str_contains($source, 'interceptRequest'), RuntimeException::class, 'The Livewire stale snapshot reload script is missing from the Frontend package.');

        // The plan renderer emits inline scripts with any closing script tag escaped, so the hash
        // only matches the emitted bytes while the source has none.
        throw_if(stripos($source, '</script') !== false, RuntimeException::class, 'The Livewire stale snapshot reload script must not contain a closing script tag.');

        return $source;
    }

    #[Override]
    public function scriptHashSources(): array
    {
        return [CspHashSource::forContent($this->source())];
    }

    #[Override]
    public function styleHashSources(): array
    {
        return [];
    }
}
