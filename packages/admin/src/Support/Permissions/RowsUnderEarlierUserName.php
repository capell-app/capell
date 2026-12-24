<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Permissions;

use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Permissions\HostUserType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rows of an application's own that it stored under "User" while an earlier release of Capell was in its panel.
 *
 * The application now stores its people under the name of its model again, so it no longer finds them. They are
 * its rows, roles among them, so Capell counts them and says so, and leaves changing them to its developer.
 */
final class RowsUnderEarlierUserName
{
    /** @return array<string, int> "table.column" => rows, for each table that has any */
    public static function counts(): array
    {
        $model = config('auth.providers.users.model');

        if (! InstallMode::isEmbedded()
            || ! is_string($model)
            || ! is_subclass_of($model, Model::class)
            || new $model()->getMorphClass() === HostUserType::EARLIER_NAME) {
            return [];
        }

        $counts = [];

        foreach (self::columns() as $table => $column) {
            $rows = Schema::hasColumn($table, $column) ? DB::table($table)->where($column, HostUserType::EARLIER_NAME)->count() : 0;

            if ($rows > 0) {
                $counts[$table . '.' . $column] = $rows;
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
            'model' => (string) config('auth.providers.users.model'),
        ]);
    }

    /** @return array<string, string> the tables Laravel, Spatie and Sanctum keep people in */
    private static function columns(): array
    {
        return [
            (string) config('permission.table_names.model_has_roles', 'model_has_roles') => 'model_type',
            (string) config('permission.table_names.model_has_permissions', 'model_has_permissions') => 'model_type',
            'notifications' => 'notifiable_type',
            'personal_access_tokens' => 'tokenable_type',
        ];
    }
}
