<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Notifications;

use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Facades\CapellDatabase;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Whether the admin's notification bell can show somebody their notifications.
 *
 * An application may have a notifications table of its own, or people who do not use Laravel's Notifiable. The
 * bell would then fail on every page of the admin, so it is left out, and nothing is sent that nobody could read.
 */
final class NotificationBell
{
    /** What Filament's bell filters, sorts and marks as read by. */
    private const array COLUMNS = ['id', 'notifiable_type', 'notifiable_id', 'data', 'read_at', 'created_at'];

    private const string CACHE_KEY = 'capell:admin:notification-bell';

    private const int CACHE_SECONDS = 300;

    public static function worksFor(mixed $person): bool
    {
        if (! $person instanceof Model || ! method_exists($person, 'notifications')) {
            return false;
        }

        try {
            $notifications = $person->notifications();

            if (! $notifications instanceof Relation) {
                return false;
            }

            $related = $notifications->getRelated();

            return self::canRead($related->getConnection(), $related->getTable());
        } catch (Throwable) {
            return false;
        }
    }

    /** Migrations may have changed the table, so the next page looks at it again. */
    public static function forget(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable) {
            // A cache that cannot be reached holds no answer to forget.
        }
    }

    /**
     * A yes is kept for a few minutes, so a page of the admin does not read the table's columns each time. No
     * longer: somebody can remove the table without a migration, and every page of the admin fails until the
     * yes runs out.
     */
    private static function canRead(Connection $connection, string $table): bool
    {
        $name = implode(':', [$connection->getName(), $connection->getDatabaseName(), $connection->getTablePrefix() . $table]);

        return once(static function () use ($connection, $table, $name): bool {
            try {
                if (Cache::get(self::CACHE_KEY) === $name) {
                    return true;
                }
            } catch (Throwable) {
                // Without a cache the columns are read on each page.
            }

            if (! self::hasReadableColumns($connection, $table)) {
                return false;
            }

            try {
                Cache::put(self::CACHE_KEY, $name, self::CACHE_SECONDS);
            } catch (Throwable) {
                // The answer is still right for this page.
            }

            return true;
        });
    }

    private static function hasReadableColumns(Connection $connection, string $table): bool
    {
        $types = array_column($connection->getSchemaBuilder()->getColumns($table), 'type_name', 'name');

        if (array_diff(self::COLUMNS, array_keys($types)) !== []) {
            return false;
        }

        // The bell looks inside the data. PostgreSQL can do that to JSON only, the others to text as well.
        $readable = CapellDatabase::for($connection)->family() === DatabaseFamily::PostgreSql ? ['json'] : ['json', 'text', 'char'];

        return Str::contains((string) $types['data'], $readable, ignoreCase: true);
    }
}
