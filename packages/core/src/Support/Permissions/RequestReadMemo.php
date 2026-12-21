<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the answer to a read-only question for the rest of one HTTP request, so a
 * table that asks it once per row runs the query once.
 *
 * Nothing is kept outside a routed GET or HEAD request (or a Livewire update, which
 * posts but is a render of the same page), or once the request has written to any
 * database connection: the answer is then asked again, so it is never stale.
 */
final class RequestReadMemo
{
    private const string ATTRIBUTE = 'capell.request_read_memo';

    /**
     * @template TValue of bool|int|string|null
     *
     * @param  Closure(): TValue  $resolve
     * @return TValue
     */
    public static function remember(string $key, Closure $resolve): mixed
    {
        $request = app()->bound('request') ? resolve('request') : null;

        if (! $request instanceof Request
            || $request->route() === null
            || ! self::isReadRequest($request)
            || GlobalAdminRequestState::hasDatabaseWrite($request)
            || array_any(DB::getConnections(), static fn (Connection $connection): bool => $connection->hasModifiedRecords())) {
            return $resolve();
        }

        /** @var array<string, bool|int|string|null> $memo */
        $memo = $request->attributes->get(self::ATTRIBUTE, []);

        if (! array_key_exists($key, $memo)) {
            $memo[$key] = $resolve();
            $request->attributes->set(self::ATTRIBUTE, $memo);
        }

        /** @var TValue $answer */
        $answer = $memo[$key];

        return $answer;
    }

    private static function isReadRequest(Request $request): bool
    {
        return in_array($request->getRealMethod(), ['GET', 'HEAD'], true)
            || $request->hasHeader('X-Livewire');
    }
}
