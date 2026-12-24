<?php

declare(strict_types=1);

namespace Capell\Frontend\Tests\Fixtures;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Middleware that keeps what a page cache would keep: the page before Livewire sees the response. */
final class KeepsPagesAsACacheWould
{
    /** @var list<string> */
    public static array $pages = [];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        self::$pages[] = (string) $response->getContent();

        return $response;
    }
}
