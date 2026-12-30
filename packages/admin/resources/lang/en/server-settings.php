<?php

declare(strict_types=1);

return [
    'section' => 'Recommended settings',
    'healthy' => 'No changes recommended. The measured PHP, opcache, queue and memory settings fit this server.',
    'healthy_label' => 'Server settings',
    'not_measured' => 'Not measured: :setting could not be read from here, so Capell makes no recommendation for it.',
    'measured_detail' => 'Measured: :measured.',
    'change_opcache_off' => 'If opcache is off, set opcache.enable=1 in php.ini and reload PHP-FPM. Without it PHP compiles every file again on every request.',
    'change_validate_timestamps' => 'Set opcache.validate_timestamps=:recommended in php.ini and reload PHP-FPM after every release so workers pick up new code. Checking file dates on every request slows production.',
    'change_opcache_memory' => 'Raise opcache.memory_consumption to :recommended (MB) in php.ini and reload PHP-FPM. A full cache evicts and recompiles scripts.',
    'change_opcache_interned_strings' => 'Raise opcache.interned_strings_buffer to :recommended (MB) in php.ini and reload PHP-FPM.',
    'change_opcache_max_files' => 'Raise opcache.max_accelerated_files to :recommended in php.ini and reload PHP-FPM. Scripts beyond the limit are not cached.',
    'change_fpm_max_children' => 'Lower pm.max_children from :measured to :recommended in the PHP-FPM pool file and reload PHP-FPM. More workers than memory and cores support push the server into swap.',
    'change_swap_pressure' => 'Add memory or lower pm.max_children in the PHP-FPM pool file. The server used :measured of its swap this week, slowing every request.',
    'change_idle_queue_workers' => 'Run :recommended queue worker instead of :measured: no job waited on the queue in the last 7 days. Lower numprocs in the supervisor or systemd unit that starts queue:work.',
    'uploads_label' => 'Upload size',
    'uploads_room' => 'Uploads of up to :limit get through, enough for most films.',
    'uploads_small' => 'Uploads of up to :limit get through. Most films need 50 MB or more.',
    'uploads_change' => 'To take films, raise these to 50 MB or more: :settings. Reload PHP afterwards.',
    'uploads_setting' => ':setting (now :limit)',
    'deferrable_label' => 'Deferrable scheduled tasks',
    'deferrable_off' => 'Off. Every scheduled task runs on schedule whatever the server load. List task names in capell.health.host.deferrable_tasks to let them wait while the server is critically busy.',
    'deferrable_listed' => 'May wait while the server is critically busy: :tasks.',
    'deferrable_none_deferred' => 'None is waiting now.',
    'deferrable_deferred' => 'Waiting for a catch-up run once the server is no longer busy, or at the daily catch-up time: :tasks.',
];
