<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Support\Assets\LivewireStaleSnapshotReloadScript;
use Capell\Frontend\Support\Security\PublicLivewireScripts;
use Illuminate\Http\Response as IlluminateResponse;
use Illuminate\Support\Facades\Vite;
use Livewire\Mechanisms\FrontendAssets\FrontendAssets;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives a finished public page Livewire's script when it holds a Livewire component and carries none.
 *
 * The runtime manifest is decided before the page is drawn, so it only knows the components a
 * contributor declares. One that a Blade section, a render hook or a stored fragment puts on the page is
 * seen only in the finished HTML. Livewire adds its own script to such a page, but on `RequestHandled`,
 * after every middleware: a page cache has already taken its copy by then, and serves every later
 * visitor a component that never starts. The page is therefore completed here, where it is drawn, with
 * the same token-free tag as a page whose manifest asked for it, so its stored copy works too.
 *
 * Livewire also remembers in a static that it printed its script, and several pages can be drawn in one
 * process (a cache refresh). What counts is whether this page carries it, so that memory is cleared.
 *
 * @method static void run(Response $response)
 */
final class CompleteLivewireRuntimeAction
{
    use AsFake;
    use AsObject;

    /** The start of Livewire's stylesheet: it hides what `wire:loading` shows while an update runs. */
    private const string LIVEWIRE_STYLES_MARK = '[wire\:loading][wire\:loading]';

    public function handle(Response $response): void
    {
        $contentType = strtolower((string) $response->headers->get('Content-Type', ''));

        if ($contentType !== '' && ! str_contains($contentType, 'text/html')) {
            return;
        }

        $html = $response->getContent();

        if (! is_string($html) || ! PublicLivewireScripts::missingFrom($html)) {
            return;
        }

        $bodyEnd = strripos($html, '</body');

        // Not a whole page: whoever puts this markup on one owns the runtime.
        if ($bodyEnd === false) {
            return;
        }

        $html = substr_replace($html, $this->scripts($html), $bodyEnd, 0);
        $headEnd = stripos($html, '</head');

        if ($headEnd !== false) {
            $html = substr_replace($html, $this->styles($html), $headEnd, 0);
        }

        $original = $response instanceof IlluminateResponse ? $response->original : null;
        $response->setContent($html);

        if ($response instanceof IlluminateResponse) {
            $response->original = $original;
        }
    }

    private function scripts(string $html): string
    {
        resolve(FrontendAssets::class)->hasRenderedScripts = false;

        return $this->staleSnapshotReloadScript($html) . PublicLivewireScripts::render() . "\n";
    }

    private function styles(string $html): string
    {
        if (str_contains($html, self::LIVEWIRE_STYLES_MARK)) {
            return '';
        }

        resolve(FrontendAssets::class)->hasRenderedStyles = false;

        return FrontendAssets::styles() . "\n";
    }

    private function staleSnapshotReloadScript(string $html): string
    {
        if (str_contains($html, 'capellLivewireStaleSnapshotReload')) {
            return '';
        }

        $nonce = Vite::cspNonce();
        $nonceAttribute = is_string($nonce) && $nonce !== '' ? ' nonce="' . e($nonce) . '"' : '';
        $locale = app()->bound(FrontendContextReader::class)
            ? resolve(FrontendContextReader::class)->language()?->code
            : null;

        return '<script' . $nonceAttribute . '>' . resolve(LivewireStaleSnapshotReloadScript::class)->content($locale) . "</script>\n";
    }
}
