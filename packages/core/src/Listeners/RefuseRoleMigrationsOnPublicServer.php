<?php

declare(strict_types=1);

namespace Capell\Core\Listeners;

use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\RuntimeRole;
use Capell\Core\Exceptions\RuntimeRoleMisconfiguredException;
use Capell\Core\Support\Runtime\RuntimeRoleResolver;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Some released migrations return at once where Filament Shield is not started, as on a public server, and
 * Laravel then records them as run, so no other server does their work. Released migrations are not edited,
 * so this stops `migrate` before one of them while the site has role permissions it may have to change.
 *
 * 2026_12_10_000001 skips in the same way and is left out: the permission it gives no longer does anything.
 */
final class RefuseRoleMigrationsOnPublicServer
{
    private const array MIGRATIONS = [
        '2026_11_13_000002_clear_unused_default_roles',
        '2026_11_14_000001_grant_publish_page_where_update_page_is_granted',
        '2026_11_14_000002_keep_a_new_author_role_without_publish',
    ];

    public function __construct(private readonly RuntimeRoleResolver $resolver) {}

    public function handle(MigrationStarted $event): void
    {
        if ($event->method !== 'up'
            || ! in_array($event->name, self::MIGRATIONS, true)
            || $this->resolver->role() !== RuntimeRole::Public
            || InstallMode::isEmbedded()) {
            return;
        }

        $grants = config('permission.table_names.role_has_permissions');
        $grants = is_string($grants) && $grants !== '' ? $grants : 'role_has_permissions';

        // On a new site no role holds anything yet, so doing nothing is right.
        if (Schema::hasTable($grants) && DB::table($grants)->exists()) {
            throw RuntimeRoleMisconfiguredException::roleMigrationNeedsAdmin((string) $event->name);
        }
    }
}
