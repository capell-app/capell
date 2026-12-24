<?php

declare(strict_types=1);

namespace Capell\Admin\Http\Middleware;

use Capell\Admin\Support\Embedded\CapellScreen;
use Closure;
use Filament\Pages\Page;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A host's panel lets in people who have nothing to do with Capell. Each of Capell's screens has a rule of its own;
 * this is the one they share: without a Capell role or the developer tools, none of them opens.
 *
 * Pages about somebody's own account, such as a forced password change, are Filament's simple pages and stay open.
 */
final class RequireCapellRole
{
    public function handle(Request $request, Closure $next): Response
    {
        $screen = $request->route()?->getControllerClass();

        abort_if(is_string($screen) && is_a($screen, Page::class, true) && ! CapellScreen::isFor($request->user()), 403);

        return $next($request);
    }
}
