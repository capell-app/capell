<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Notifications;

use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Facades\CapellDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Laravel's notifications table keeps its data as text. The admin's notification bell looks inside that data, which
 * PostgreSQL allows for JSON only, so there the column becomes JSON. The other databases read JSON from text.
 *
 * The application makes this table and its migration can run at any time, so this follows every migration run. A column
 * holding anything that is not JSON is left as it is, and so is the table of an application Capell is embedded in.
 */
final class StoreNotificationDataAsJsonAction
{
    use AsFake;
    use AsObject;

    private const string TABLE = 'notifications';

    public function handle(): bool
    {
        $connection = DB::connection();

        if (InstallMode::isEmbedded() || CapellDatabase::for($connection)->family() !== DatabaseFamily::PostgreSql) {
            return false;
        }

        try {
            if (! Schema::hasColumn(self::TABLE, 'data') || Schema::getColumnType(self::TABLE, 'data') !== 'text') {
                return false;
            }

            // Its own savepoint, so data that is not JSON leaves the table and any open transaction as they were.
            $connection->transaction(static function (): void {
                Schema::table(self::TABLE, static function (Blueprint $table): void {
                    $table->json('data')->using('data::json')->change();
                });
            });
        } catch (Throwable $throwable) {
            report($throwable);

            return false;
        }

        return true;
    }
}
