<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Notifications;

use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Exceptions\UnsupportedDatabaseDriver;
use Capell\Core\Facades\CapellDatabase;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

/**
 * Laravel's notifications table keeps its data as text. The admin's notification bell looks inside that data, which
 * PostgreSQL allows for JSON only, so there the column becomes JSON. The other databases read JSON from text.
 *
 * The application makes this table and its migration can run at any time, so this follows every migration run. It leaves
 * alone a table without Laravel's columns, a column holding anything that is not JSON, and the table of an application
 * Capell is embedded in.
 */
final class StoreNotificationDataAsJsonAction
{
    use AsFake;
    use AsObject;

    private const string TABLE = 'notifications';

    /** What Laravel's own notifications migration creates. */
    private const array COLUMNS = ['id', 'type', 'notifiable_type', 'notifiable_id', 'data', 'read_at', 'created_at', 'updated_at'];

    /** Every reader of the table waits behind this change, so it does not wait long for its turn. */
    private const string LOCK_TIMEOUT = '5s';

    /** One deploy can migrate several times. It waits, and says it gave up, only once. */
    private bool $gaveUp = false;

    public function handle(): bool
    {
        if ($this->gaveUp || InstallMode::isEmbedded()) {
            return false;
        }

        $connection = DB::connection();

        try {
            if (CapellDatabase::for($connection)->family() !== DatabaseFamily::PostgreSql) {
                return false;
            }

            $columns = array_column($connection->getSchemaBuilder()->getColumns(self::TABLE), null, 'name');

            if (array_diff(self::COLUMNS, array_keys($columns)) !== [] || $columns['data']['type_name'] !== 'text') {
                return false;
            }

            $this->storeAsJson($connection, $columns['data']['default']);
        } catch (UnsupportedDatabaseDriver) {
            return false;
        } catch (Throwable $throwable) {
            $this->gaveUp = true;
            report(new RuntimeException('The data column of the notifications table is still text, so the admin shows no notification bell. The next migration tries again.', previous: $throwable));

            return false;
        }

        return true;
    }

    private function storeAsJson(Connection $connection, ?string $default): void
    {
        $changes = ['ALTER COLUMN data DROP DEFAULT', 'ALTER COLUMN data TYPE json USING data::json'];

        if ($default !== null) {
            $changes[] = sprintf('ALTER COLUMN data SET DEFAULT (%s)::json', $default);
        }

        // Its own savepoint, so a refusal leaves the table and any open transaction as they were.
        $connection->transaction(static function (Connection $connection) use ($changes, $default): void {
            $timeout = $connection->scalar("SELECT current_setting('lock_timeout')");
            $connection->select("SELECT set_config('lock_timeout', ?, true)", [self::LOCK_TIMEOUT]);

            // A default that is not JSON would only fail later, on the first insert that relies on it.
            if ($default !== null) {
                $connection->select(sprintf('SELECT (%s)::json', $default));
            }

            $connection->statement(sprintf('ALTER TABLE %s %s', $connection->getQueryGrammar()->wrapTable(self::TABLE), implode(', ', $changes)));
            $connection->select("SELECT set_config('lock_timeout', ?, true)", [$timeout]);
        });
    }
}
