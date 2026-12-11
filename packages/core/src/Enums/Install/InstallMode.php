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

    /** Migrations that add site teams to Spatie's tables or grant permissions in them. */
    public const array HOST_PERMISSION_MIGRATIONS = [
        '2026_05_10_190832_19_add_team_id_to_permission_tables',
        '2026_07_23_000002_enforce_global_permission_team_uniqueness',
        '2026_11_14_000001_grant_publish_page_where_update_page_is_granted',
        '2026_12_10_000001_grant_recently_deleted_where_restore_page_is_granted',
        '2026_12_10_000030_move_standalone_roles_to_the_three_default_roles',
    ];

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
     * Leaves out the migrations that change Spatie's permission tables when the
     * install is embedded: those tables belong to the host there.
     *
     * @param  array<int, string>  $migrations
     * @return list<string>
     */
    public static function withoutHostPermissionMigrations(array $migrations): array
    {
        if (! self::isEmbedded()) {
            return array_values($migrations);
        }

        return array_values(array_diff($migrations, self::HOST_PERMISSION_MIGRATIONS));
    }
}
