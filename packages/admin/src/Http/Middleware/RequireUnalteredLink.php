<?php

declare(strict_types=1);

namespace Capell\Admin\Http\Middleware;

use Closure;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Support\Facades\URL;
use Override;

/**
 * Laravel's `signed` check without its expiry, for pages that tell the person their link has run
 * out instead of showing an error page. A link that was changed is still refused. The page itself
 * must check the expiry before it lets anyone in.
 */
final class RequireUnalteredLink extends ValidateSignature
{
    /** @param  mixed  ...$args */
    #[Override]
    public function handle($request, Closure $next, ...$args)
    {
        [$relative, $ignore] = $this->parseArguments($args);

        throw_unless(URL::hasCorrectSignature($request, ! $relative, $ignore), InvalidSignatureException::class);

        return $next($request);
    }
}
