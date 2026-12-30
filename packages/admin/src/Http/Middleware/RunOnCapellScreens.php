<?php

declare(strict_types=1);

namespace Capell\Admin\Http\Middleware;

use Capell\Admin\Support\Embedded\CapellScreen;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Symfony\Component\HttpFoundation\Response;

/**
 * In a host's panel, Capell's site scope, role check, lockdown, admin locale and request profiling run
 * only on Capell's own screens. The host's resources and pages keep the host's stack.
 */
final class RunOnCapellScreens
{
    /** @var list<class-string> */
    public const array MIDDLEWARE = [
        RequireSamePersonAsPage::class,
        SetSitePermissionScope::class,
        RequireCapellRole::class,
        EnforceLockdownAdminAccess::class,
        SetAdminLocale::class,
        ProfileAdminRequest::class,
    ];

    public function __construct(private readonly Pipeline $pipeline) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! CapellScreen::isCapellRequest($request)) {
            return $next($request);
        }

        /** @var Response */
        return $this->pipeline
            ->send($request)
            ->through(self::MIDDLEWARE)
            ->then(static fn (Request $request): mixed => $next($request));
    }
}
