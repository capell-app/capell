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
