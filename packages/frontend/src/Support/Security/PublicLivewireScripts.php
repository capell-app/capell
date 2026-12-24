<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Security;

use Capell\Frontend\Support\Assets\LivewireCsrfHydrationScript;
use Capell\Frontend\Support\Cache\PrivateFrontendResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Livewire\Mechanisms\FrontendAssets\FrontendAssets;

/**
 * Renders the Livewire runtime script tag without the visitor's session CSRF token.
 *
 * Livewire bakes `csrf_token()` into the `data-csrf` attribute of its script tag. On a public page
 * that attribute is a baked session token: the shared HTML cache refuses to store the page, and a
 * copy that did escape would hand every visitor someone else's token. A page that can be shared is
 * therefore emitted with an empty `data-csrf`, preceded by an inline script that fetches the
 * visitor's own token from the never-cached `capell-frontend.csrf-token` endpoint when Livewire
 * first needs it (see resources/js/livewire-csrf-hydration.js). That script creates the
 * `<meta name="csrf-token">` Livewire reads before its script attribute, unless the page already
 * has one. Nothing but this method prints that script or an empty token, so a layout that still
 * uses the stock `@livewireScripts` keeps Livewire's own working token and is never half-converted.
 *
 * A signed-in visitor's page, or one marked private, is never stored, so it keeps Livewire's own
 * tag with the real token and needs no second request.
 */
final class PublicLivewireScripts
{
    /**
     * Whether this response may reach a cache that serves it to other visitors, so it must carry no
     * session token. The head and the script tag both ask, so they always agree.
     */
    public static function sharesPageAcrossVisitors(?Request $request = null): bool
    {
        $request ??= request();

        return ! PrivateFrontendResponse::isMarked($request) && $request->user() === null;
    }

    /**
     * Whether this HTML holds a Livewire component and nothing that starts it: neither Livewire's script
     * tag nor the settings a host prints when it bundles Livewire itself.
     */
    public static function missingFrom(string $html): bool
    {
        return str_contains($html, 'wire:snapshot')
            && preg_match('#<[a-z](?:[^<>"\']|"[^"]*+"|\'[^\']*+\')*?\swire:snapshot\s*=#i', $html) !== 0
            && preg_match('#<script\\b[^>]*\\bdata-update-uri\\s*=#i', $html) !== 1
            && preg_match('#<script\\b[^>]*>\\s*window\\.livewireScriptConfig\\s*=#i', $html) !== 1;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public static function render(array $options = []): string
    {
        $tag = FrontendAssets::scripts($options);

        if ($tag === '' || ! self::sharesPageAcrossVisitors()) {
            return $tag;
        }

        // Livewire's own tag takes the same nonce, so a nonce-based policy that allows one allows both.
        $nonce = $options['nonce'] ?? Vite::cspNonce();
        $nonceAttribute = is_string($nonce) && $nonce !== '' ? ' nonce="' . e($nonce) . '"' : '';
        $endpoint = route('capell-frontend.csrf-token', absolute: false);

        return '<script' . $nonceAttribute . ' data-livewire-csrf-endpoint="' . e($endpoint) . '">'
            . resolve(LivewireCsrfHydrationScript::class)->content()
            . '</script>' . "\n" . self::withoutSessionToken($tag);
    }

    public static function withoutSessionToken(string $html): string
    {
        $sanitised = preg_replace_callback(
            '#<script\\b(?=[^>]*\\bdata-module-url\\s*=)(?=[^>]*\\bdata-update-uri\\s*=)[^>]*>#i',
            static function (array $matches): string {
                $scriptTag = preg_replace(
                    '#\\bdata-csrf\\s*=\\s*(?:"[^"]*"|\'[^\']*\'|[^\\s>]+)#i',
                    'data-csrf=""',
                    $matches[0],
                    1,
                );

                return is_string($scriptTag) ? $scriptTag : $matches[0];
            },
            $html,
        );

        return is_string($sanitised) ? $sanitised : $html;
    }
}
