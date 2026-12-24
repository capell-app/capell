<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Permissions;

use Capell\Core\Support\Permissions\HostUserType;
use Capell\Core\Support\Permissions\StoredPeopleColumns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rows of an application's own that it stored under "User" while an earlier release of Capell was in its panel.
 *
 * The application now stores its people under its own name for them again, so it no longer finds them. They are
 * its rows, roles among them, so Capell counts them and says so, and leaves changing them to its developer.
 */
final class RowsUnderEarlierUserName
{
    /** @return array<string, int> "table.column" => rows, for each table that has any */
    public static function counts(): array
    {
        if (HostUserType::nameInUse() === null) {
            return [];
        }

        $counts = [];

        foreach (StoredPeopleColumns::ofTheApplication() as $table => $columns) {
            foreach ($columns as $column) {
                $rows = Schema::hasColumn($table, $column) ? HostUserType::whereEarlierName(DB::table($table), $column)->count() : 0;

                if ($rows > 0) {
                    $counts[$table . '.' . $column] = $rows;
                }
            }
        }

        return $counts;
    }

    /** One sentence for the doctor and for an upgrade, or null when there is nothing to say. */
    public static function notice(): ?string
    {
        $counts = self::counts();

        return $counts === [] ? null : (string) __('capell-admin::message.earlier_user_name_found', [
            'columns' => implode(', ', array_map(static fn (string $column, int $rows): string => sprintf('%s (%d)', $column, $rows), array_keys($counts), $counts)),
            'name' => HostUserType::EARLIER_NAME,
            'model' => (string) HostUserType::nameInUse(),
        ]);
    }
}
