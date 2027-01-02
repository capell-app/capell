<?php

declare(strict_types=1);

return [
    'checks' => [
        'cache_lock' => 'Cache lock',
        'database_connectivity' => 'Database connectivity',
        'legacy_upgrade_command' => 'Older update step',
        'migration_lock_path' => 'Migration lock path',
        'queue_connection' => 'Queue connection',
        'upgrade_operation_tables' => 'Upgrade operation tables',
    ],
    'lock' => [
        'nameless_server' => 'a server without a name',
        'on_server' => 'on :host',
        'process_on_server' => 'process :process on :host',
        'nameless' => 'Another upgrade is running, or the database does not say. Nothing was changed. If an upgrade was stopped, run the command again in 25 minutes.',
        'running' => 'Another upgrade is running: :holder, since :since. Nothing was changed. Run the command again when it has ended. If it never ends, this shows what still works: lsof :file',
        'database_busy' => 'The last upgrade (:holder, since :since) was stopped, but the database still works on its last change. Nothing was changed. Run the command again in a few minutes.',
        'unknown' => 'Another upgrade holds the lock: :holder, since :since. This server cannot see whether it still runs, so nothing was changed. If you know that it was stopped, run: :command If you do not, wait: the lock ends at :until.',
        'stopped' => 'The last upgrade (:holder, since :since) was stopped before it ended. This one does what is still missing.',
        'freed' => 'The lock of the stopped upgrade (:holder, since :since) is gone. Now run: php artisan capell:upgrade --force',
        'free_nothing' => 'No upgrade holds this lock any more. Run: php artisan capell:upgrade --force',
        'free_other' => 'Another upgrade has taken the lock in the meantime, so it stays.',
        'run_stopped' => 'The upgrade was stopped before it ended. The next one does what is still missing.',
    ],
    'site' => [
        'still_closed' => 'Visitors still see that the site is closed. Build the styles and scripts first if you have not. Then open the site with: php artisan up',
        'stays_closed' => 'The site stays closed for visitors, because the upgrade did not finish. When the cause is gone, run: php artisan capell:upgrade --force',
    ],
    'readiness' => [
        'tables_failed' => 'Upgrade operation table check failed: :error',
        'tables_missing' => 'Upgrade operation tables are missing; run the manual upgrade command from the server shell.',
        'tables_ready' => 'Upgrade operation tables are available.',
        'queue_not_ready' => ':reason Or run the upgrade manually from the server shell.',
        'queue_ready' => 'Queue connection ":connection" can run background upgrade jobs.',
        'coordination_held' => 'Upgrade coordination lock is already held or unavailable.',
        'coordination_failed' => 'Cache lock check failed: :error',
        'coordination_ready' => 'Upgrade coordination lock is available.',
        'migration_unopened' => 'Migration lock file cannot be opened.',
        'migration_failed' => 'Migration lock path is not writable: :error',
        'migration_ready' => 'Migration lock path is writable.',
        'database_failed' => 'Database connection failed: :error',
        'database_ready' => 'Database connection is available.',
        'older_step' => 'The :package package still uses an older update step. It still runs, so nothing needs doing now.',
    ],
];
