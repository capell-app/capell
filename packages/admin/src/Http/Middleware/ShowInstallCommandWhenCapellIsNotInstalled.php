<?php

declare(strict_types=1);

namespace Capell\Admin\Http\Middleware;

use Capell\Admin\Support\Install\AdminInstallState;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Until `capell:install` has run, signed-in admin requests show the command to run instead of a broken panel. */
final class ShowInstallCommandWhenCapellIsNotInstalled
{
    public const string INSTALL_COMMAND = 'php artisan capell:install';

    public function __construct(private readonly AdminInstallState $installState) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() === null || $this->installState->installed()) {
            return $next($request);
        }

        return response()->view('capell-admin::pages.not-installed', [
            'command' => self::INSTALL_COMMAND,
        ], Response::HTTP_SERVICE_UNAVAILABLE);
    }
}
