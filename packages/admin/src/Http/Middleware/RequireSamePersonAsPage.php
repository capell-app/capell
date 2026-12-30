<?php

declare(strict_types=1);

namespace Capell\Admin\Http\Middleware;

use Capell\Admin\Http\Controllers\SignedInAgainController;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * A form is saved in the name of the person who opened it. When somebody else has signed in meanwhile, in another tab
 * of the same browser, the page is told that its sign-in has ended, and its message says who is signed in now.
 */
final class RequireSamePersonAsPage
{
    /** Sent by keep-words-when-signed-out.js. */
    public const string HEADER = 'X-Capell-Person';

    public function handle(Request $request, Closure $next): mixed
    {
        $mark = $request->headers->get(self::HEADER);
        $person = Filament::auth()->user();

        abort_if($mark !== null && $person instanceof Authenticatable && ! SignedInAgainController::isMarkOf($person, $mark), 419);

        return $next($request);
    }
}
