<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;

/** Records database writes before Laravel can restore connection stickiness. */
final class GlobalAdminRequestState
{
    public static function recordWrite(QueryExecuted $event): void
    {
        if (! $event->connection->hasModifiedRecords() || ! app()->bound('request')) {
            return;
        }

        $request = resolve('request');
        if ($request instanceof Request) {
            $request->attributes->set(self::class, true);
        }
    }

    public static function hasDatabaseWrite(Request $request): bool
    {
        return $request->attributes->getBoolean(self::class);
    }
}
