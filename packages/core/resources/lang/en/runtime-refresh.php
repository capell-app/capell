<?php

declare(strict_types=1);

return [
    'owning_application_required' => 'Installed runtime activation requires the owning application; install outside the request sandbox and reload retained workers.',
    'failed_application' => 'Installed runtime failed; a fresh application is required before activation.',

    'application_unavailable' => 'This surface is unavailable after a runtime registration failure. Check the application log, fix the cause, then start a fresh application or reload retained workers.',
    'cache_refresh_required' => 'Package activation is incomplete: clear the Laravel route, configuration and component caches, then reload retained workers before using the new surfaces.',
    'routes_still_saved' => 'The extension is off, but its web addresses may still answer, because these saved routes could not be cleared: :paths. Delete the files, then check the permissions of bootstrap/cache.',
    'cache_removal_failed' => 'Failed to remove persisted cache [:path]. Check filesystem permissions and retry.',
    'cache_key_removal_failed' => 'Failed to remove cached value [:key]. Check the cache backend and retry.',
    'cache_namespace_rotation_failed' => 'The cache backend did not acknowledge namespace invalidation. Repair is incomplete; check the cache backend and retry.',
    'diagnostic_label' => 'Installed runtime failures',
    'diagnostic_ok' => 'No installed runtime failures in this application.',
    'diagnostic_failed' => 'Installed runtime registration failed for: :packages.',
    'diagnostic_remediation' => 'Review the original exception in the application log, repair the package, then retry in a fresh application. Reload Octane and restart retained workers and schedulers.',
    'retained_reload_required' => 'Installation is recorded and local caches are cleared. Still to do: refresh the cache on every other node and reload Octane and retained scheduler processes. The new surfaces are not confirmed reachable there yet.',
    'queue_workers' => 'Queue workers',
    'start' => 'Refreshing the Capell runtime',
    'passed' => 'passed',
    'failed' => 'failed',
    'skipped' => 'skipped',
    'success' => 'Capell runtime refresh completed successfully.',
    'failure' => 'Capell runtime refresh completed with failures. Review every failed stage above.',
];
