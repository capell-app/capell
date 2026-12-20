<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Security;

use Livewire\Mechanisms\FrontendAssets\FrontendAssets;

/**
 * Renders the Livewire runtime script tag without the visitor's session CSRF token.
 *
 * Livewire bakes `csrf_token()` into the `data-csrf` attribute of its script tag. On a public page
 * that attribute is a baked session token: the shared HTML cache refuses to store the page, and a
 * copy that did escape would hand every visitor someone else's token. The tag is therefore emitted
 * with an empty `data-csrf`, and the page's `<meta name="csrf-token">` is filled in by the browser
 * from the never-cached `capell-frontend.csrf-token` endpoint (see
 * resources/js/livewire-csrf-hydration.js). Livewire reads that meta tag before it falls back to
 * the script attribute, so its updates carry the visitor's own token.
 */
final class PublicLivewireScripts
{
    /**
     * @param  array<string, mixed>  $options
     */
    public static function render(array $options = []): string
    {
        return self::withoutSessionToken(FrontendAssets::scripts($options));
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
