<?php

declare(strict_types=1);

namespace Capell\Core\Enums\Install;

use InvalidArgumentException;

/**
 * How Capell sits in the application. Standalone installs own their admin
 * panel and the Spatie permission tables. Embedded installs add Capell to a
 * panel the host already runs and keep role assignments in Capell's own table,
 * so the host's roles, permission tables and User model are never changed.
 */
enum InstallMode: string
{
    case Standalone = 'standalone';
    case Embedded = 'embedded';

    /** Migrations that add site teams to Spatie's tables, change their keys and indexes or grant permissions in them. */
    public const array HOST_PERMISSION_MIGRATIONS = [
        '2026_05_10_190832_19_add_team_id_to_permission_tables',
        '2026_07_23_000002_enforce_global_permission_team_uniqueness',
        '2026_11_13_000002_clear_unused_default_roles',
        '2026_11_14_000001_grant_publish_page_where_update_page_is_granted',
        '2026_11_14_000002_keep_a_new_author_role_without_publish',
        '2026_12_10_000001_grant_recently_deleted_where_restore_page_is_granted',
        '2026_12_10_000030_move_standalone_roles_to_the_three_default_roles',
        '2026_12_21_000010_drop_stale_permission_pivot_primary_keys',
        '2026_12_30_000020_index_the_columns_the_permission_library_looks_up',
    ];

    /**
     * Migrations that tie a Capell table to the host's roles, add a foreign key to the host's users table,
     * rebuild it or rewrite its rows. EMBEDDED_TABLES_MIGRATION creates the same table and columns for an
     * embedded install without those changes.
     */
    public const array HOST_TABLE_MIGRATIONS = [
        '2026_05_10_190832_20_create_page_role_restrictions_table',
        '2026_05_10_190832_22_add_preferred_admin_language_to_users_table',
        '2026_10_29_000002_repair_ancillary_user_columns',
        '2026_12_02_000010_add_first_sign_in_columns_to_users_table',
    ];

    /** Creates, in an embedded install, the table and columns HOST_TABLE_MIGRATIONS would have. */
    public const string EMBEDDED_TABLES_MIGRATION = '2026_12_16_000010_add_embedded_install_tables_and_user_columns';

    /**
     * A mistyped mode must not quietly fall back to standalone: that would run
     * the migrations and syncs that change the host's permission tables.
     */
    public static function current(): self
    {
        $configured = config('capell.install.mode');

        if ($configured === null || $configured === '') {
            return self::Standalone;
        }

        $mode = is_string($configured) ? self::tryFrom(strtolower(trim($configured))) : null;

        throw_unless($mode instanceof self, InvalidArgumentException::class, sprintf(
            'capell.install.mode (CAPELL_PANEL_MODE) must be "standalone" or "embedded"; it is [%s].',
            is_scalar($configured) ? (string) $configured : get_debug_type($configured),
        ));

        return $mode;
    }

    public static function isEmbedded(): bool
    {
        return self::current() === self::Embedded;
    }

    /**
     * Leaves out the migrations that change Spatie's permission tables or rebuild
     * the users table when the install is embedded: those tables belong to the host there.
     *
     * @param  array<int, string>  $migrations
     * @return list<string>
     */
    public static function withoutHostPermissionMigrations(array $migrations): array
    {
        if (! self::isEmbedded()) {
            return array_values($migrations);
        }

        return array_values(array_diff($migrations, self::HOST_PERMISSION_MIGRATIONS, self::HOST_TABLE_MIGRATIONS));
    }

    /**
     * @param  array<string, string>  $files  Migration paths by name.
     * @return array<string, string>
     */
    public static function withoutHostPermissionMigrationFiles(array $files): array
    {
        return array_intersect_key($files, array_flip(self::withoutHostPermissionMigrations(array_keys($files))));
    }
}
