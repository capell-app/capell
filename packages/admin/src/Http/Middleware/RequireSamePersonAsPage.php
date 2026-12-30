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
    /** Sent by keep-words-when-signed-out.js and by the page editor's lock. */
    public const string HEADER = 'X-Capell-Person';

    /** The same in the form that is sent while the page closes, which can carry no header. */
    public const string FIELD = '_capell_person';

    public function handle(Request $request, Closure $next): mixed
    {
        $mark = $request->headers->get(self::HEADER) ?? $request->request->get(self::FIELD);
        $person = Filament::auth()->user();

        abort_if(is_string($mark) && $person instanceof Authenticatable && ! SignedInAgainController::isMarkOf($person, $mark), 419);

        return $next($request);
    }
}
