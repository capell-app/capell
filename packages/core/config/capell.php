<?php

declare(strict_types=1);

use Capell\Core\Models\Media;
use Capell\Core\Support\Media\UploadContentPolicy;

return [
    'version' => env('CAPELL_VERSION'),

    'extensions' => [
        // Explicit package names, honoured only in the local application environment.
        'local_development' => [],
        'marketplace_instance_id' => env('CAPELL_MARKETPLACE_INSTANCE_ID'),
        'verification' => [
            // Leniency applies to local install and enable paths only; Marketplace is always strict.
            'strict' => (bool) env('CAPELL_EXTENSION_VERIFICATION_STRICT', true),
            'allow_composer_plugins' => (bool) env('CAPELL_EXTENSION_ALLOW_COMPOSER_PLUGINS', false),
        ],
    ],

    'database' => [
        // Prefix Capell-owned tables unless an explicit table alias is set.
        'table_prefix' => '',
        // Map a Capell base table name to its complete database table name.
        'table_aliases' => [],
        'adopted_tables' => [],
        // Composer packages that may already hold tables a Capell package declares in its
        // manifest `install.legacyTables`. While one is installed, every declared table is
        // checked for a collision, whether or not its package is in the install plan.
        'legacy_table_owners' => [
            'spatie/laravel-tags',
        ],
        // Tables owned by external packages that do not expose table-name config.
        'external_tables' => [
            'media' => 'media',
            'tags' => 'tags',
            'stored_events' => 'stored_events',
            'snapshots' => 'snapshots',
        ],
    ],

    'schedule' => [
        // Run the per-minute and five-minute Capell commands inside the schedule:run process
        // instead of starting a PHP process for each, which boots the application every time.
        'run_frequent_commands_in_process' => (bool) env('CAPELL_SCHEDULE_IN_PROCESS', false),
    ],

    'cache_path' => env('CAPELL_CACHE_PATH', base_path('bootstrap/cache/capell')),
    'cache_ttl' => (int) env('CAPELL_CACHE_TTL', 60),
    'cache_lock_seconds' => (int) env('CAPELL_CACHE_LOCK_SECONDS', 30),
    'cache_lock_wait_seconds' => (int) env('CAPELL_CACHE_LOCK_WAIT_SECONDS', 10),
    'multi_node' => (bool) env('CAPELL_MULTI_NODE', false),
    // Null falls back to the host name at runtime, so a cached configuration built elsewhere stays correct.
    'node_id' => env('CAPELL_NODE_ID'),

    'security' => [
        'scan' => [
            'scheduled' => env('CAPELL_SECURITY_SCAN_SCHEDULED', true),
            'at' => env('CAPELL_SECURITY_SCAN_AT', '04:10'),
            'fix_approved' => env('CAPELL_SECURITY_FIX_APPROVED', true),
        ],
        'analyser' => ['enabled' => env('CAPELL_SECURITY_ANALYSER_ENABLED', true)],
        'node_ttl_minutes' => (int) env('CAPELL_SECURITY_NODE_TTL_MINUTES', 30),
        'node_refresh_grace_minutes' => (int) env('CAPELL_SECURITY_NODE_REFRESH_GRACE_MINUTES', 60),
    ],

    'auth' => [
        // Consumers must also require the local application environment.
        'skip_two_factor_when_local' => env('CAPELL_SKIP_TWO_FACTOR_WHEN_LOCAL', true),
    ],

    'health' => [
        'disk' => [
            'path' => env('CAPELL_HEALTH_DISK_PATH'),
            'minimum_free_bytes' => (int) env('CAPELL_HEALTH_MINIMUM_FREE_BYTES', 1073741824),
            'timeout_seconds' => (int) env('CAPELL_HEALTH_DISK_TIMEOUT_SECONDS', 10),
        ],
        // Queues the scheduler sends a heartbeat job to every five minutes, so the doctor and Site Health
        // can tell when no worker is taking jobs from them. Each entry is a queue on the default connection
        // (default) or a connection and queue (redis:marketplace). Empty monitors the default connection's queue.
        'queues' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('CAPELL_HEALTH_QUEUES', ''))))),
        // Samples this server once a minute and warns when load, memory, swap or the
        // scheduler's own CPU use stays high. Notifications are off until switched on.
        'host' => [
            'enabled' => (bool) env('CAPELL_HEALTH_HOST_ENABLED', true),
            // Consecutive samples (one a minute) that must agree before the status changes.
            'sustained_samples' => (int) env('CAPELL_HEALTH_HOST_SUSTAINED_SAMPLES', 5),
            'history_samples' => (int) env('CAPELL_HEALTH_HOST_HISTORY_SAMPLES', 60),
            // Five-minute load average divided by the number of CPU cores.
            'load' => [
                'warning_ratio' => (float) env('CAPELL_HEALTH_HOST_LOAD_WARNING', 0.75),
                'critical_ratio' => (float) env('CAPELL_HEALTH_HOST_LOAD_CRITICAL', 1.5),
            ],
            // Percentage of memory still available to programs.
            'memory' => [
                'warning_available_percent' => (float) env('CAPELL_HEALTH_HOST_MEMORY_WARNING', 15),
                'critical_available_percent' => (float) env('CAPELL_HEALTH_HOST_MEMORY_CRITICAL', 7),
            ],
            'swap' => [
                'warning_used_percent' => (float) env('CAPELL_HEALTH_HOST_SWAP_WARNING', 60),
                'critical_used_percent' => (float) env('CAPELL_HEALTH_HOST_SWAP_CRITICAL', 90),
            ],
            // Limits behind the Recommended settings panel on Site Health: the share of RAM PHP-FPM
            // workers may use, and the most workers worth running for each core.
            'fpm' => [
                'memory_share' => (float) env('CAPELL_HEALTH_HOST_FPM_MEMORY_SHARE', 0.6),
                'max_children_per_core' => (int) env('CAPELL_HEALTH_HOST_FPM_MAX_CHILDREN_PER_CORE', 10),
            ],
            // CPU seconds one scheduler run uses, as a share of what the cores can supply in a minute,
            // and how long a run takes. A run that lasts a minute overlaps the next one.
            'scheduler' => [
                'warning_cpu_ratio' => (float) env('CAPELL_HEALTH_HOST_SCHEDULER_CPU_WARNING', 0.3),
                'critical_cpu_ratio' => (float) env('CAPELL_HEALTH_HOST_SCHEDULER_CPU_CRITICAL', 0.6),
                'warning_wall_seconds' => (int) env('CAPELL_HEALTH_HOST_SCHEDULER_WALL_WARNING', 50),
                'critical_wall_seconds' => (int) env('CAPELL_HEALTH_HOST_SCHEDULER_WALL_CRITICAL', 90),
            ],
            // Hourly rollups of the readings, kept in the database so Site Health can show day and
            // week trends. Only the node name, load, memory, swap, queue depth and command names are stored.
            'history' => [
                'enabled' => (bool) env('CAPELL_HEALTH_HOST_HISTORY_ENABLED', true),
                // Days of hourly rollups kept; values are held between 1 and 365.
                'retention_days' => (int) env('CAPELL_HEALTH_HOST_HISTORY_RETENTION_DAYS', 90),
                // Waiting jobs, on the default queue, at which Site Health suggests another worker.
                'queue_backlog_warning' => (int) env('CAPELL_HEALTH_HOST_QUEUE_BACKLOG_WARNING', 500),
            ],
            // Lets scheduled work that can wait step aside while this server is critically busy.
            'defer' => [
                'enabled' => (bool) env('CAPELL_HEALTH_HOST_DEFER_ENABLED', false),
                // A deferred task runs once after this long even when the server stays busy, so it cannot be starved.
                'max_minutes' => (int) env('CAPELL_HEALTH_HOST_DEFER_MAX_MINUTES', 120),
            ],
            // Scheduled tasks, named as the scheduler names them (a command such as capell:backup:prune,
            // or the name given to a closure or job), that may skip runs while this server is critically
            // busy. Empty leaves every task alone. A task that skipped runs is caught up once, as soon as
            // the server is no longer busy or at the catch-up time, whichever comes first, and at most
            // once a day.
            'deferrable_tasks' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('CAPELL_HEALTH_HOST_DEFERRABLE_TASKS', ''))))),
            // Time of day (HH:MM, server time) after which a task that skipped runs is caught up even if the server is still busy.
            'deferrable_catch_up_at' => (string) env('CAPELL_HEALTH_HOST_DEFERRABLE_CATCH_UP_AT', '04:00'),
            'notifications' => [
                'enabled' => (bool) env('CAPELL_HEALTH_HOST_NOTIFY', false),
                // Any of: mail, webhook.
                'channels' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('CAPELL_HEALTH_HOST_NOTIFY_CHANNELS', 'mail'))))),
                'mail_to' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('CAPELL_HEALTH_HOST_NOTIFY_MAIL_TO', ''))))),
                // Receives a JSON body with a "text" field, which Slack and Mattermost incoming webhooks accept.
                'webhook_url' => env('CAPELL_HEALTH_HOST_NOTIFY_WEBHOOK_URL'),
                // The lowest status that sends a message: warning or critical.
                'minimum_status' => env('CAPELL_HEALTH_HOST_NOTIFY_MINIMUM', 'warning'),
                'reminder_minutes' => (int) env('CAPELL_HEALTH_HOST_NOTIFY_REMINDER_MINUTES', 360),
                'notify_on_recovery' => (bool) env('CAPELL_HEALTH_HOST_NOTIFY_RECOVERY', true),
            ],
        ],
    ],

    /*
     * Release-root writes are only supported for a directly addressed, writable
     * checkout or build root. Use "immutable" for container/serverless releases
     * and "atomic" when a current symlink points at versioned releases. Both
     * production modes block runtime writes to composer.json, vendor/, database/,
     * and public/; perform those changes while building the next release instead.
     */
    'release_root_mode' => env('CAPELL_RELEASE_ROOT_MODE', 'mutable'),

    /*
     * Whether this installation installs extensions and builds frontend assets on
     * the server itself. Leave this false when Composer runs and assets are built
     * during deployment, which is the usual production shape: the server then needs
     * no Composer or Node toolchain, and Capell Doctor reports their absence as
     * information rather than a failure.
     */
    'server_side_tooling' => (bool) env('CAPELL_SERVER_SIDE_TOOLING', false),

    /*
     * How this installation shells out. The binaries are resolved by
     * Capell\Core\Support\Process\RuntimeBinaryResolver, which falls back to the
     * legacy capell-installer.php_binary / composer_binary keys, then PHP_BINARY,
     * then the executable search path. Set these when Composer is a
     * composer.phar or a wrapper script, or when the web user has no usable PATH.
     */
    'process' => [
        'php_binary' => env('CAPELL_PHP_BINARY'),
        'composer_binary' => env('CAPELL_COMPOSER_BINARY'),

        'composer' => [
            /*
             * How long a single Composer run may take. The Marketplace install
             * job derives its own timeout from this value plus the buffer below,
             * and the queue connection's retry_after must exceed that total.
             */
            'timeout_seconds' => (int) env('CAPELL_COMPOSER_TIMEOUT_SECONDS', 600),
            'job_timeout_buffer_seconds' => (int) env('CAPELL_COMPOSER_JOB_TIMEOUT_BUFFER_SECONDS', 120),

            /*
             * Off by default: forcing --no-cache re-downloads every dependency on
             * every install, which is slow and hostile on metered or rate-limited
             * hosts. Turn it on only when a shared cache cannot be trusted.
             */
            'no_cache' => (bool) env('CAPELL_COMPOSER_NO_CACHE', false),

            /*
             * Left null, the cache lives under storage/, which is the one
             * directory a Capell install always owns.
             */
            'cache_dir' => env('CAPELL_COMPOSER_CACHE_DIR'),

            'memory_limit' => env('CAPELL_COMPOSER_MEMORY_LIMIT', '-1'),
        ],
    ],

    'assets' => [
        'disk' => env('CAPELL_ASSETS_DISK', 'local'),
    ],

    'default_colors' => [
        'base' => 'rgb(15, 23, 42)',          // main text
        'white' => 'rgb(255, 255, 255)',
        'black' => 'rgb(0, 0, 0)',
        'primary' => 'rgb(37, 99, 235)',       // blue-600
        'secondary' => 'rgb(71, 85, 105)',     // slate-600
        'success' => 'rgb(22, 163, 74)',       // green-600
        'warning' => 'rgb(217, 119, 6)',       // amber-600
        'danger' => 'rgb(220, 38, 38)',        // red-600
        'info' => 'rgb(2, 132, 199)',          // sky-600
        'muted' => 'rgb(100, 116, 139)',       // slate-500
        'border' => 'rgb(226, 232, 240)',      // slate-200
        'gray' => 'rgb(69, 69, 69)',        // cards/modals
        'light_gray' => 'rgb(241, 245, 249)',  // subtle panels
        'dark_gray' => 'rgb(231, 231, 231)',   // dark panels
    ],

    'default_pages' => [
        'home',
        'error_404',
        'maintenance',
    ],

    'sitemap' => [
        'disk' => 'local',
        'directory' => 'sitemaps',
        // Maximum number of URLs written to a single sitemap file.
        // When exceeded the generator creates numbered chunk files and a
        // <sitemapindex> index file.  Google's limit is 50 000.
        'max_urls_per_file' => env('CAPELL_SITEMAP_MAX_URLS_PER_FILE', 50000),
        // Public path appended to the domain base URL when building chunk
        // <loc> entries inside a sitemap index. /sitemap.xml is canonical;
        // the legacy /sitemap-xml path is 301-redirected to it by Site Discovery.
        'xml_path' => env('CAPELL_SITEMAP_XML_PATH', '/sitemap.xml'),
    ],

    'static_site' => [
        'internal_requests' => env('CAPELL_STATIC_SITE_INTERNAL_REQUESTS', false),
    ],

    'runtime' => [
        'auth_paths' => [
            'login',
            'register',
            'forgot-password',
            'reset-password/*',
            'email/verify*',
            'confirm-password',
            'two-factor-challenge',
        ],
    ],

    'blaze' => [
        'enabled' => env('CAPELL_BLAZE_ENABLED', env('BLAZE_ENABLED', true)),
        'debug' => env('BLAZE_DEBUG', false),
        'throw' => env('CAPELL_BLAZE_THROW', false),
    ],

    // Set explicitly when debugging cache behaviour or rendering uncached previews.
    'disable_cache' => env('CAPELL_DISABLE_CACHE', false),

    'analytics' => [
        'collection_enabled' => env('CAPELL_ANALYTICS_COLLECTION_ENABLED', true),
        'search_collection_enabled' => env('CAPELL_ANALYTICS_SEARCH_COLLECTION_ENABLED', false),
        'activity_retention_days' => (int) env('CAPELL_ANALYTICS_ACTIVITY_RETENTION_DAYS', 1),
        'visitor_retention_days' => (int) env('CAPELL_ANALYTICS_VISITOR_RETENTION_DAYS', 30),
        'daily_rollup_retention_days' => (int) env('CAPELL_ANALYTICS_DAILY_ROLLUP_RETENTION_DAYS', 365),
        'rate_limit_per_minute' => (int) env('CAPELL_ANALYTICS_RATE_LIMIT_PER_MINUTE', 30),
    ],

    // Consent decisions when no consent manager (such as Privacy Center) is installed, and the
    // key for hashed privacy identifiers.
    // Pages load window.CapellPrivacy from a cacheable script; it sets no cookie.
    'privacy' => [
        // Counts aggregate page views without consent: no cookie and no visitor identifier.
        // Visitor markers are still recorded only when analytics consent is granted, and an
        // explicit refusal, Global Privacy Control or Do Not Track stops the count.
        'first_party_counter' => env('CAPELL_PRIVACY_FIRST_PARTY_COUNTER', true),
        'consent' => [
            'runtime' => env('CAPELL_PRIVACY_CONSENT_RUNTIME', true),
            // granted, denied or undecided per category; essential is always granted.
            // Nobody has been asked, so every optional category starts undecided, which
            // keeps its scripts and signals off.
            'defaults' => [
                'functional' => env('CAPELL_PRIVACY_CONSENT_FUNCTIONAL', 'undecided'),
                'preferences' => env('CAPELL_PRIVACY_CONSENT_PREFERENCES', 'undecided'),
                'analytics' => env('CAPELL_PRIVACY_CONSENT_ANALYTICS', 'undecided'),
                'marketing' => env('CAPELL_PRIVACY_CONSENT_MARKETING', 'undecided'),
            ],
            // A Global Privacy Control or Do Not Track signal refuses these categories.
            'opt_out_signal_categories' => ['analytics', 'marketing'],
            // Named purposes mapped to their category, for example 'youtube' => 'marketing'.
            'purposes' => [],
        ],
        // Key for the hashes packages store people's email addresses under, so they look
        // people up without keeping the address in an index. Falls back to app.key. Lookups
        // also try the previous keys below, app.key and app.previous_keys. Never remove a key
        // until RehashPrivacyIdentifiersAction has moved every row off it: rows hashed under a
        // removed key can no longer be found by an export or erasure.
        'identifier_key' => env('CAPELL_PRIVACY_IDENTIFIER_KEY'),
        'identifier_previous_keys' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('CAPELL_PRIVACY_IDENTIFIER_PREVIOUS_KEYS', ''))))),
    ],

    'agent' => [
        'read_api' => env('CAPELL_AGENT_READ_API', true),
        'rate_limit' => env('CAPELL_AGENT_RATE_LIMIT', 60),
        // Phase 3 starts with an audit warning; releases can opt into the
        // future fail-closed mandate without changing package declarations.
        'audit_severity' => env('CAPELL_AGENT_AUDIT_SEVERITY', 'warning'),
    ],

    'debug' => [
        'relationship_diagnostics' => env('CAPELL_RELATIONSHIP_DIAGNOSTICS', false),
    ],

    /**
     * Prevent saving to cache for specific keys.
     * Accepts:
     *   - Exact string matches: e.g. 'my-key'
     *   - Wildcards: e.g. 'page-*' matches all keys starting with 'page-'
     *   - Regex: e.g. '/^user-\\d+$/' matches 'user-123', 'user-456', etc.
     * Example:
     *   'disable_cache_save_keys' => ['page-*', '/^user-\\d+$/', 'my-key'],
     */
    'disable_cache_save_keys' => env('CAPELL_DISABLE_CACHE_SAVE_KEYS', []),

    'publishing-studio' => [
        // When true, Capell registers a nightly schedule that runs
        // `capell:publishing-studio:prune` at 03:15 server time to release
        // shadowed live rows and delete abandoned publishing-studio.
        'prune_schedule_enabled' => env('CAPELL_WORKSPACES_PRUNE_SCHEDULE', false),
        'prune_schedule_cron' => env('CAPELL_WORKSPACES_PRUNE_CRON', '15 3 * * *'),

        'preview' => [
            'home_route' => env('CAPELL_WORKSPACE_PREVIEW_HOME_ROUTE', 'capell-frontend.home'),
        ],

        // Notifications fired on editorial state transitions. Each transition
        // maps to one or more role names (matched against the Spatie role
        // table). `channels` is the list of notification channels a listener
        // sends via; `mail` is always available, additional channels (slack,
        // teams) require their notifiables to be configured separately.
        'notifications' => [
            'enabled' => env('CAPELL_WORKSPACE_NOTIFICATIONS', true),
            'channels' => ['mail'],
            'recipients' => [
                'submitted' => ['workspace_reviewer', 'workspace_release_manager'],
                'approved' => ['workspace_editor', 'workspace_release_manager'],
                'rejected' => ['workspace_editor'],
                'changes_requested' => ['workspace_editor'],
                'published' => ['workspace_editor', 'workspace_reviewer', 'workspace_release_manager'],
                'abandoned' => [],
            ],
        ],

        // Review policy — controls which roles must sign off before a workspace
        // can be approved, based on the content blueprints it contains.
        //
        // 'default' applies when no content-type-specific rule matches.
        //   'minimum' sets how many generic reviewers are required.
        //
        // 'content_types' maps a draftable model class to a list of Spatie role
        //   names that must have at least one member approve the workspace.
        //   Useful when certain page blueprints (e.g. legal pages) need a specialist
        //   to sign off in addition to the standard reviewer tier.
        //
        // Example:
        //   'review_policy' => [
        //       'default' => ['minimum' => 1],
        //       'content_types' => [
        //           \App\Models\Page::class => ['required_roles' => ['legal']],
        //       ],
        //   ],
        //
        // Note: this controls *who must review*. The number of approvals needed
        // to flip a workspace to 'approved' is set per-workspace via the
        // "Approval workflow" section in the workspace edit form.
        'review_policy' => [
            'default' => ['minimum' => 1],
            'content_types' => [],
        ],

        // Optional publish release windows. When enabled, Publisher refuses
        // to flip a workspace live outside the configured windows unless
        // the caller passes `bypassWindow: true` (gated in the admin by the
        // `publish_outside_release_window` permission).
        'release_windows' => [
            'enabled' => env('CAPELL_RELEASE_WINDOWS', false),
            'timezone' => env('CAPELL_RELEASE_WINDOWS_TZ', 'UTC'),
            'windows' => [
                // Example: Mon–Fri 09:00–17:00 local time.
                // ['days' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'start' => '09:00', 'end' => '17:00'],
            ],
            'bypass_permission' => 'publish_outside_release_window',
        ],
    ],

    // Plugin packages remote source URL
    'plugins_source_url' => env('CAPELL_PLUGINS_SOURCE_URL', 'https://capell.app/api/v1/extensions?per_page=100'),
    // Cache TTL in seconds for plugin packages
    'plugins_cache_ttl' => env('CAPELL_PLUGINS_CACHE_TTL', 3600),
    // Outbound retry policy for the plugin packages catalogue fetch, an idempotent read.
    'plugins_http' => [
        'retry_times' => env('CAPELL_PLUGINS_RETRY_TIMES', 3),
        'retry_delay_ms' => env('CAPELL_PLUGINS_RETRY_DELAY_MS', 500),
        'retry_after_max_ms' => env('CAPELL_PLUGINS_RETRY_AFTER_MAX_MS', 60000),
    ],
    // Marketplace public web URL for package/theme image paths when marketplace config is not installed.
    'marketplace_web_url' => env('CAPELL_MARKETPLACE_WEB_URL', 'https://capell.app'),
    'marketplace' => [
        'auth_workspace_path' => env('CAPELL_MARKETPLACE_AUTH_WORKSPACE_PATH'),
        'auth_workspace_trust' => env('CAPELL_MARKETPLACE_AUTH_WORKSPACE_TRUST', 'posix'),
    ],
    // Cached plugin packages list
    'plugins' => [],
    // Packages that no longer exist and may remain only in an upgrade ledger. The version audit
    // ignores them, so a retired package is not reported as a missing install. The installer
    // is always ignored; list others here.
    'retired_packages' => [
        'capell-app/url-manager',
    ],

    'media' => [
        'backend' => env('CAPELL_MEDIA_BACKEND', 'spatie'),
        'model' => Media::class,
        'uploads' => [
            // File extensions that may be stored where the web server serves them. Stored files
            // share the site origin with the admin panel, so a type a browser renders as a
            // document would run with the session of whoever opens it. HTML, XML and script
            // extensions are refused even when listed here, and an SVG must be a static drawing.
            'allowed_extensions' => UploadContentPolicy::DEFAULT_ALLOWED_EXTENSIONS,
        ],
        'crop_presets' => [
            'thumbnail' => [
                'label' => 'Thumbnail',
                'ratio' => '1:1',
                'width' => 320,
                'height' => 320,
            ],
            'card' => [
                'label' => 'Card',
                'ratio' => '4:3',
                'width' => 800,
                'height' => 600,
            ],
            'hero' => [
                'label' => 'Hero',
                'ratio' => '16:9',
                'width' => 1600,
                'height' => 900,
            ],
            'open_graph' => [
                'label' => 'Open Graph',
                'ratio' => '1200:630',
                'width' => 1200,
                'height' => 630,
            ],
        ],
    ],

    // The super admin runs every site and the account. Every site has three default roles:
    // Author, Editor and Administrator. Developer tools are a per-person switch, not a role.
    'roles' => [
        'super_admin' => env('CAPELL_SUPER_ADMIN_ROLE', 'super_admin'),
        'administrator' => env('CAPELL_ADMINISTRATOR_ROLE', 'administrator'),
        'editor' => env('CAPELL_EDITOR_ROLE', 'editor'),
        'author' => env('CAPELL_AUTHOR_ROLE', 'author'),
    ],

    'install' => [
        // "standalone" gives Capell its own admin panel and Spatie role tables. "embedded" adds
        // Capell to a panel the host already runs and keeps Capell's role templates in its own
        // capell_role_assignments table, leaving the host's roles and permission tables untouched.
        // CAPELL_INSTALL_MODE is the Cloud bootstrap's own setting (capell.cloud.install_mode).
        'mode' => env('CAPELL_PANEL_MODE', 'standalone'),

        'debug' => (bool) env('CAPELL_INSTALL_DEBUG', env('CAPELL_INSTALL_DEBUG_PACKAGE_SELECTION', false)),
        'debug_package_selection' => (bool) env('CAPELL_INSTALL_DEBUG_PACKAGE_SELECTION', env('CAPELL_INSTALL_DEBUG', false)),
        'welcome_routes_web_path' => env('CAPELL_INSTALL_WELCOME_ROUTES_WEB_PATH', base_path('routes/web.php')),
        'welcome_env_path' => env('CAPELL_INSTALL_WELCOME_ENV_PATH', base_path('.env')),

        // Test harnesses set this so the installer leaves the shared framework caches in place; a real install never does.
        'skip_optimize_clear' => (bool) env('CAPELL_INSTALL_SKIP_OPTIMIZE_CLEAR', false),

        // Test harnesses set this so upgrade tests that do not cover the installer never meet its removal prompt.
        'skip_installer_removal_offer' => (bool) env('CAPELL_INSTALL_SKIP_INSTALLER_REMOVAL_OFFER', false),

        // Install suites, offered as "What are you building?" in the CLI installer.
        // `packages` always install; `recommended` entries are pre-ticked and `optional`
        // entries are offered unticked, each with a one-line reason (package => reason).
        // `description` is shown by the browser installer and `--recommendation`, which install only
        // `packages`, so it must not promise extensions; `suite_description` is the CLI suite line.
        // Downloads the catalogue does not mark free are never pre-ticked: they may need a licence.
        // Hosts may override these in their own config or capell-install-recommendations.php/json.
        // Keep package identities source-backed: the repository drops names that are neither
        // installed nor listed as downloadable, so a stale entry never reaches Composer.
        'recommendations' => [
            'blog' => [
                'label' => 'Blog',
                'description' => 'A public site with the admin workspace and frontend rendering.',
                'suite_description' => 'Publish articles with archives and tags, and be found in search.',
                'packages' => ['capell-app/admin', 'capell-app/frontend'],
                'recommended' => [
                    'capell-app/site-discovery' => 'Serve an XML sitemap so search engines find every published page.',
                    'capell-app/blog' => 'Article publishing, archive pages and article widgets.',
                    'capell-app/seo-suite' => 'SEO scoring, structured data and redirect management.',
                    'capell-app/search' => 'A themeable results page and header search field.',
                ],
                'optional' => [
                    'capell-app/tags' => 'Shared tags across pages and articles.',
                    'capell-app/newsletter' => 'Collect and segment subscribers with double opt-in.',
                    'capell-app/comments' => 'Moderated, threaded discussion on articles.',
                    'capell-app/ga4-reports' => 'Google Analytics 4 traffic on the admin dashboard.',
                ],
                'theme' => 'default',
                'demo' => true,
                'order' => 10,
            ],
            'marketing' => [
                'label' => 'Marketing site',
                'description' => 'A content-managed marketing site with the admin workspace and frontend rendering.',
                'suite_description' => 'A content-managed site with forms, navigation and SEO tooling.',
                'packages' => ['capell-app/admin', 'capell-app/frontend'],
                'recommended' => [
                    'capell-app/site-discovery' => 'Serve an XML sitemap so search engines find every published page.',
                    'capell-app/form-builder' => 'Spam-filtered forms with a submissions inbox.',
                    'capell-app/navigation' => 'A visual menu builder for every site and language.',
                    'capell-app/seo-suite' => 'SEO scoring, structured data and redirect management.',
                ],
                'optional' => [
                    'capell-app/hero' => 'A responsive home hero with video or overlay backgrounds.',
                    'capell-app/newsletter' => 'Collect and segment subscribers with double opt-in.',
                    'capell-app/ga4-reports' => 'Google Analytics 4 traffic on the admin dashboard.',
                    'capell-app/html-cache' => 'Full-page static HTML cache for faster delivery.',
                ],
                'theme' => 'default',
                'demo' => true,
                'order' => 20,
            ],
            'docs' => [
                'label' => 'Help centre or documentation',
                'description' => 'A help centre starting point with the admin workspace and frontend rendering.',
                'suite_description' => 'A structured knowledge base that readers can search and browse.',
                'packages' => ['capell-app/admin', 'capell-app/frontend'],
                'recommended' => [
                    'capell-app/site-discovery' => 'Serve an XML sitemap so search engines find every published page.',
                    'capell-app/knowledge-base' => 'Collections of articles grouped into a public help centre.',
                    'capell-app/search' => 'A themeable results page and header search field.',
                    'capell-app/navigation' => 'A visual menu builder for every site and language.',
                ],
                'optional' => [
                    'capell-app/publishing-studio' => 'Review-first release workflow with isolated workspaces.',
                    'capell-app/seo-suite' => 'SEO scoring, structured data and redirect management.',
                    'capell-app/html-cache' => 'Full-page static HTML cache for faster delivery.',
                ],
                'theme' => 'default',
                'demo' => true,
                'order' => 30,
            ],
            'client' => [
                'label' => 'Client or agency site',
                'description' => 'A client site with the admin workspace and frontend rendering.',
                'suite_description' => 'Visual page building with a media library and safe publishing.',
                'packages' => ['capell-app/admin', 'capell-app/frontend'],
                'recommended' => [
                    'capell-app/site-discovery' => 'Serve an XML sitemap so search engines find every published page.',
                    'capell-app/layout-builder' => 'Compose pages visually from reusable widgets and areas.',
                    'capell-app/media-library' => 'One consistent media field and a media-health dashboard.',
                    'capell-app/form-builder' => 'Spam-filtered forms with a submissions inbox.',
                ],
                'optional' => [
                    'capell-app/publishing-studio' => 'Review-first release workflow with isolated workspaces.',
                    'capell-app/site-monitor' => 'Uptime, SSL and domain-expiry monitoring.',
                    'capell-app/privacy-center' => 'A system of record for consent and privacy obligations.',
                ],
                'theme' => 'default',
                'demo' => true,
                'order' => 40,
            ],
            'headless' => [
                'label' => 'Headless API',
                'description' => 'Core content and delivery APIs without the bundled public frontend.',
                'packages' => [],
                'demo' => false,
                'order' => 50,
            ],
        ],

        'admin_user' => [
            'name' => env('CAPELL_SETUP_ADMIN_NAME', ''),
            'email' => env('CAPELL_SETUP_ADMIN_EMAIL', ''),
            'password' => env('CAPELL_SETUP_ADMIN_PASSWORD', ''),
        ],
    ],

    'cloud' => [
        'install_mode' => env('CAPELL_INSTALL_MODE'),
        'registration_url' => env('CAPELL_CLOUD_REGISTRATION_URL'),
        'registration_token' => env('CAPELL_REGISTRATION_TOKEN'),
        'site_url' => env('CAPELL_SITE_URL'),
        'install_packages' => env('CAPELL_INSTALL_PACKAGES', ''),
        'install_theme' => env('CAPELL_INSTALL_THEME', 'default'),
        'admin_user' => [
            'name' => env('CAPELL_ADMIN_NAME', 'Admin'),
            'email' => env('CAPELL_ADMIN_EMAIL', ''),
        ],
    ],

    'lockdown' => [
        'file' => env('CAPELL_LOCKDOWN_FILE', storage_path('framework/capell-lockdown.json')),
        'break_glass_user_ids' => (static fn (string $value): array => array_values(array_filter(
            explode(',', $value),
            static fn (string $entry): bool => $entry !== '',
        )))(env('CAPELL_LOCKDOWN_USER_IDS', '')),
        'break_glass_emails' => (static fn (string $value): array => array_values(array_filter(
            explode(',', $value),
            static fn (string $entry): bool => $entry !== '',
        )))(env('CAPELL_LOCKDOWN_EMAILS', '')),
    ],

    'dashboard' => [
        'developer_page_enabled' => env('CAPELL_DEVELOPER_PAGE', true),
        'system_health_enabled' => env('CAPELL_SYSTEM_HEALTH_PAGE', true),
    ],

    'diagnostics' => [
        'php_writes' => env('CAPELL_DEVELOPER_TOOLS_PHP_WRITES', 'local_only'),
        'database_writes' => env('CAPELL_DEVELOPER_TOOLS_DATABASE_WRITES', 'local_only'),
        'readonly_preview' => env('CAPELL_DEVELOPER_TOOLS_READONLY_PREVIEW', true),
        'editor_url_template' => env('CAPELL_DEVELOPER_TOOLS_EDITOR_URL_TEMPLATE'),
        'allowed_roots' => [
            app_path('Actions'),
            app_path('Blueprints'),
            app_path('Data'),
            app_path('Extenders'),
            app_path('Filament/Widgets'),
            app_path('Filament/Schemas'),
            app_path('Livewire'),
            app_path('Schemas'),
            app_path('Types'),
            resource_path('views'),
        ],
    ],
];
