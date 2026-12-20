<?php

declare(strict_types=1);

namespace Capell\Frontend\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * Hands the visitor their own CSRF token to a public page that was served without one.
 *
 * Public Livewire pages carry an empty token so the shared HTML cache can store them; the browser
 * asks here for the real one. The response is per visitor, so it is never cached.
 */
final readonly class CsrfTokenController
{
    public function __invoke(): JsonResponse
    {
        return response()
            ->json(['token' => csrf_token()])
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }
}
