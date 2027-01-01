# Configuration Reference

This page covers the host package configuration that a Laravel app may need to set directly. Install-facing setup lives in the [install guide](../getting-started/install.md); this page is for maintainers checking env vars, published config, disks, logs, and panel wiring.

## Publishable Config

Capell host packages publish config by package tag:

```bash
php artisan vendor:publish --tag=capell-core-config
php artisan vendor:publish --tag=capell-admin-config
php artisan vendor:publish --tag=capell-frontend-config
```

Marketplace config is loaded from its package. Publish or override them only when the app has a real deployment reason to do so.

## Application Baseline

| Variable           | Default                       | Used for                                                                                             |
| ------------------ | ----------------------------- | ---------------------------------------------------------------------------------------------------- |
| `APP_URL`          | `http://localhost` in Laravel | Default site URL, install prompts, generated callbacks, Marketplace webhook fallback                 |
| `APP_KEY`          | _(empty until generated)_     | Laravel encryption, signed URLs, cookies, and sessions                                               |
| `APP_ENV`          | Laravel app default           | Runtime environment; live public domains should normally use `production`                            |
| `APP_DEBUG`        | Laravel app default           | Exception rendering; must be `false` before public traffic                                           |
| `CACHE_STORE`      | Laravel app default           | Cache backend for runtime state, package flows, locks, and database-backed diagnostics               |
| `QUEUE_CONNECTION` | `sync` in a fresh Laravel app | Background jobs and package workflows; production installs should normally use `database` or `redis` |
| `SESSION_DRIVER`   | Laravel app default           | Session persistence for admins and authenticated users                                               |
| `LOG_LEVEL`        | Laravel default               | Capell log channel level when the app adds the recommended `capell` channel                          |

## Core Config

Source: `packages/core/config/capell.php`

`capell.database.table_prefix` defaults to an empty string. The resolver uses
`capell.database.table_aliases` (an empty array by default) for explicit
base-name-to-table-name mappings; an alias takes precedence over the prefix.
For example, the alias `pages => cms_pages` resolves `pages` to `cms_pages`.
External packages use their own configuration for the tables they own:
Spatie Permission uses `permission.table_names`, Settings uses
`settings.repositories.database.table`, Activitylog uses `activitylog.table_name`,
and Tags uses `tags.taggable.table_name` for its pivot table. For packages without
table-name keys, `capell.database.external_tables.media`,
`capell.database.external_tables.tags`, `capell.database.external_tables.stored_events`,
and `capell.database.external_tables.snapshots` configure their respective external
package tables. These names do not inherit the Capell table prefix or aliases.

`capell.database.adopted_tables` (empty by default) lists logical table names whose existing host table is
deliberately adopted, such as `login_audit` aliased to `authentication_log`. The installer then does not
report that table as a collision. Only list a table whose package migrations adopt an existing table.

`capell.database.legacy_table_owners` (`spatie/laravel-tags` by default) lists Composer packages that may
already hold a table a Capell package took over. A Capell package declares those tables in its manifest
`install.legacyTables`. The installer always checks the declared tables of the packages in the install plan;
while one of these owners is installed it checks the declared tables of every known package as well.

A prefix may contain letters, numbers and underscores, must not start with a number, and
must leave the longest Capell table name within 63 characters (the PostgreSQL identifier
cap). Capell never takes over a table it did not create: an upgrade or migration that
finds an existing table whose creating migration is not recorded stops, naming
`capell:tables:adopt` (for a Capell table that lost its `migrations` row) and, for another
application's table, `capell.database.table_prefix` and the table's alias key. Package migrations call
`Capell\Core\Actions\Install\AssertTableOwnershipAction::run($baseTable, $migration)`
for the same guard; it returns `true` when the table is already Capell's, meaning its creating migration is recorded (skip the create),
`false` when it is absent and throws `Capell\Core\Exceptions\ForeignTableException` otherwise.

| Variable                                       | Default                                             | Used for                                                                                                                                                                           |
| ---------------------------------------------- | --------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `CAPELL_SKIP_TWO_FACTOR_WHEN_LOCAL`            | `true`                                              | Sets `capell.auth.skip_two_factor_when_local`; consumers may skip 2FA only when the application environment is `local`. Set to `false` to exercise local 2FA.                      |
| `CAPELL_EXTENSION_VERIFICATION_STRICT`         | `true`                                              | Refuse local extension installation and enablement when verification fails; `false` logs failures and continues locally. Marketplace operations always fail on verification errors |
| `CAPELL_EXTENSION_ALLOW_COMPOSER_PLUGINS`      | `false`                                             | Allow extensions that declare Composer plugins through extension verification; Composer's plugin policy still applies                                                              |
| `CAPELL_VERSION`                               | _(null)_                                            | Optional Capell version override for Marketplace health reports                                                                                                                    |
| `CAPELL_RUNTIME_ROLE`                          | `combined`                                          | Immutable process composition: `combined`, `public`, or `authoring`; see [Runtime roles](../operations/runtime-roles.md)                                                           |
| `CAPELL_CACHE_PATH`                            | `bootstrap/cache/capell`                            | Directory used for Capell component cache files                                                                                                                                    |
| `CAPELL_CACHE_TTL`                             | `60`                                                | Default TTL in seconds for Capell's general cache helpers                                                                                                                          |
| `CAPELL_CACHE_LOCK_SECONDS`                    | `30`                                                | Lifetime in seconds of the lock Capell holds while filling a cache entry, preventing stampedes                                                                                     |
| `CAPELL_CACHE_LOCK_WAIT_SECONDS`               | `10`                                                | How long a request waits for another process to finish filling the same cache entry before failing                                                                                 |
| `CAPELL_MULTI_NODE`                            | `false`                                             | Declare a multi-node deployment so Doctor requires a shared cache store                                                                                                            |
| `CAPELL_SECURITY_SCAN_SCHEDULED`               | `true`                                              | Schedule the daily security scan                                                                                                                                                   |
| `CAPELL_SECURITY_SCAN_AT`                      | `04:10`                                             | Daily scan time in the scheduler timezone                                                                                                                                          |
| `CAPELL_SECURITY_FIX_APPROVED`                 | `true`                                              | Apply approved remediations during scheduled scans                                                                                                                                 |
| `CAPELL_SECURITY_ANALYSER_ENABLED`             | `true`                                              | Allow the configured security analyser to provide advice                                                                                                                           |
| `CAPELL_NODE_ID`                               | _(host name)_                                       | Stable, unique identity of this node in a multi-node deployment; used to track which nodes applied an approved security change                                                     |
| `CAPELL_SCHEDULE_IN_PROCESS`                   | `false`                                             | Run the per-minute and five-minute Capell commands inside the `schedule:run` process instead of starting a PHP process for each; a failed command still fails the event            |
| `CAPELL_SECURITY_NODE_TTL_MINUTES`             | `30`                                                | How long a node counts as live after it last reported to the shared cache store                                                                                                    |
| `CAPELL_SECURITY_NODE_REFRESH_GRACE_MINUTES`   | `60`                                                | How long an approved environment change waits for every node before its finding is re-opened, naming the nodes that did not refresh                                                |
| `CAPELL_RELEASE_ROOT_MODE`                     | `mutable`                                           | `mutable` permits guarded release-root writes; `immutable` and `atomic` require Composer and migration publication during the release build                                        |
| `CAPELL_SERVER_SIDE_TOOLING`                   | `false`                                             | Declare that this server installs extensions and builds assets itself, so Doctor requires Composer, Node, and `proc_open`                                                          |
| `CAPELL_PHP_BINARY`                            | _(null)_                                            | CLI PHP binary used for every Capell subprocess; falls back to `PHP_BINARY`, then the executable search path                                                                       |
| `CAPELL_COMPOSER_BINARY`                       | _(null)_                                            | Composer binary, `composer.phar`, or wrapper script used for every Capell subprocess; falls back to the executable search path                                                     |
| `CAPELL_COMPOSER_TIMEOUT_SECONDS`              | `600`                                               | How long one Composer run may take; the Marketplace install job timeout is this plus the buffer below, and the queue `retry_after` must exceed that total                          |
| `CAPELL_COMPOSER_JOB_TIMEOUT_BUFFER_SECONDS`   | `120`                                               | Extra time the Marketplace install job keeps after Composer returns, for finalizing the attempt and recording telemetry                                                            |
| `CAPELL_COMPOSER_NO_CACHE`                     | `false`                                             | Run Composer with `--no-cache`, re-downloading every dependency on every install; leave off unless a shared cache cannot be trusted                                                |
| `CAPELL_COMPOSER_CACHE_DIR`                    | `storage/framework/composer/cache`                  | Where Composer keeps its download cache for Capell-run installs                                                                                                                    |
| `CAPELL_COMPOSER_MEMORY_LIMIT`                 | `-1`                                                | Value passed to Composer as `COMPOSER_MEMORY_LIMIT`                                                                                                                                |
| `CAPELL_ASSETS_DISK`                           | `local`                                             | Filesystem disk checked by Capell Doctor for writable asset storage                                                                                                                |
| `CAPELL_SITEMAP_MAX_URLS_PER_FILE`             | `50000`                                             | Maximum URLs per generated sitemap file                                                                                                                                            |
| `CAPELL_SITEMAP_XML_PATH`                      | `/sitemap.xml`                                      | Public path used for sitemap index entries                                                                                                                                         |
| `CAPELL_STATIC_SITE_INTERNAL_REQUESTS`         | `false`                                             | Allows static-site generation to use internal request handling                                                                                                                     |
| `CAPELL_BLAZE_ENABLED`                         | `BLAZE_ENABLED`, then `true`                        | Enables Blaze support where installed                                                                                                                                              |
| `BLAZE_DEBUG`                                  | `false`                                             | Enables Blaze debug behaviour                                                                                                                                                      |
| `CAPELL_BLAZE_THROW`                           | `false`                                             | Throws during Blaze candidate auditing                                                                                                                                             |
| `CAPELL_DISABLE_CACHE`                         | `false`                                             | Disables Capell's general cache layer; set to `true` only for explicit uncached operation                                                                                          |
| `CAPELL_ANALYTICS_COLLECTION_ENABLED`          | `true`                                              | Collects public page-view and click activity; when `false`, the beacon script is not injected and the collection endpoint discards hits                                            |
| `CAPELL_ANALYTICS_SEARCH_COLLECTION_ENABLED`   | `false`                                             | Permits recording normalised, filtered on-site search terms; opt-in, and inert until a package calls the recording Action                                                          |
| `CAPELL_ANALYTICS_ACTIVITY_RETENTION_DAYS`     | `1`                                                 | Age, clamped to 1–7, after which raw activity rows are pruned by the daily `capell:activity:prune` schedule                                                                        |
| `CAPELL_ANALYTICS_VISITOR_RETENTION_DAYS`      | `30`                                                | Age, clamped to 14–400, after which visitor-day markers are pruned by the daily `capell:activity:prune-visitors` schedule                                                          |
| `CAPELL_ANALYTICS_DAILY_ROLLUP_RETENTION_DAYS` | `365`                                               | Age, clamped to 30–3650, after which daily metric rollups and daily referrer and campaign counts are pruned by the daily `capell:metrics:prune` schedule                           |
| `CAPELL_ANALYTICS_RATE_LIMIT_PER_MINUTE`       | `30`                                                | Per-IP limit on the activity collection endpoint; requests over the limit are dropped silently with a `204`                                                                        |
| `CAPELL_PRIVACY_FIRST_PARTY_COUNTER`           | `true`                                              | Counts aggregate page views and clicks while analytics is undecided; no cookie or visitor identifier                                                                               |
| `CAPELL_PRIVACY_CONSENT_RUNTIME`               | `true`                                              | Loads the default `window.CapellPrivacy` consent runtime in every public page head                                                                                                 |
| `CAPELL_PRIVACY_CONSENT_FUNCTIONAL`            | `undecided`                                         | Functional consent without a consent manager: `granted`, `denied` or `undecided`                                                                                                   |
| `CAPELL_PRIVACY_CONSENT_PREFERENCES`           | `undecided`                                         | Preferences consent without a consent manager                                                                                                                                      |
| `CAPELL_PRIVACY_CONSENT_ANALYTICS`             | `undecided`                                         | Analytics consent without a consent manager; the page-view visitor marker needs it granted                                                                                         |
| `CAPELL_PRIVACY_CONSENT_MARKETING`             | `undecided`                                         | Marketing consent without a consent manager; undecided sends no marketing signal                                                                                                   |
| `CAPELL_PRIVACY_IDENTIFIER_KEY`                | `app.key`                                           | Key for stored email hashes (`PrivacySubject::emailHash()`); lookups also try app.key and earlier keys                                                                             |
| `CAPELL_PRIVACY_IDENTIFIER_PREVIOUS_KEYS`      | None                                                | Earlier identifier keys, comma-separated; keep each until `RehashPrivacyIdentifiersAction` moves its rows                                                                          |
| `CAPELL_DISABLE_CACHE_SAVE_KEYS`               | `[]`                                                | Cache keys or patterns that should not be saved                                                                                                                                    |
| `CAPELL_RELATIONSHIP_DIAGNOSTICS`              | `false`                                             | Enables extra relationship diagnostics for page URL/site-domain checks                                                                                                             |
| `CAPELL_WORKSPACES_PRUNE_SCHEDULE`             | `false`                                             | Enables the publishing workspace prune schedule                                                                                                                                    |
| `CAPELL_WORKSPACES_PRUNE_CRON`                 | `15 3 * * *`                                        | Cron expression for workspace pruning                                                                                                                                              |
| `CAPELL_WORKSPACE_PREVIEW_HOME_ROUTE`          | `capell-frontend.home`                              | Route used for workspace home previews                                                                                                                                             |
| `CAPELL_WORKSPACE_NOTIFICATIONS`               | `true`                                              | Enables workspace state-change notifications                                                                                                                                       |
| `CAPELL_RELEASE_WINDOWS`                       | `false`                                             | Enforces configured release windows during publishing                                                                                                                              |
| `CAPELL_RELEASE_WINDOWS_TZ`                    | `UTC`                                               | Timezone used for release windows                                                                                                                                                  |
| `CAPELL_PLUGINS_SOURCE_URL`                    | `https://capell.app/api/v1/extensions?per_page=100` | Legacy plugin source URL                                                                                                                                                           |
| `CAPELL_PLUGINS_CACHE_TTL`                     | `3600`                                              | Legacy plugin cache TTL in seconds                                                                                                                                                 |
| `CAPELL_PLUGINS_RETRY_TIMES`                   | `3`                                                 | Maximum attempts for the idempotent plugin catalogue read                                                                                                                          |
| `CAPELL_PLUGINS_RETRY_DELAY_MS`                | `500`                                               | Base delay in milliseconds between plugin catalogue read attempts                                                                                                                  |
| `CAPELL_PLUGINS_RETRY_AFTER_MAX_MS`            | `60000`                                             | Maximum accepted Retry-After delay in milliseconds for plugin catalogue reads                                                                                                      |
| `CAPELL_MARKETPLACE_READ_RETRY_TIMES`          | `3`                                                 | Maximum attempts for idempotent Marketplace catalogue and extension reads                                                                                                          |
| `CAPELL_MARKETPLACE_READ_RETRY_DELAY_MS`       | `500`                                               | Base delay in milliseconds between Marketplace read attempts                                                                                                                       |
| `CAPELL_MARKETPLACE_READ_RETRY_AFTER_MAX_MS`   | `60000`                                             | Maximum accepted Retry-After delay in milliseconds for Marketplace reads                                                                                                           |
| `CAPELL_MEDIA_BACKEND`                         | `spatie`                                            | Media backend resolver key, such as `spatie` or `curator`                                                                                                                          |
| `CAPELL_SUPER_ADMIN_ROLE`                      | `super_admin`                                       | Role name used for the highest admin role                                                                                                                                          |
| `CAPELL_ADMINISTRATOR_ROLE`                    | `administrator`                                     | Role name used for the Administrator default role, which runs one site, its settings and its people                                                                                |
| `CAPELL_EDITOR_ROLE`                           | `editor`                                            | Role name used for the Editor default role, which writes, publishes and restores pages                                                                                             |
| `CAPELL_AUTHOR_ROLE`                           | `author`                                            | Role name used for the Author default role, which writes and previews pages but cannot publish                                                                                     |
| `CAPELL_PANEL_MODE`                            | `standalone`                                        | Sets `capell.install.mode`. `embedded` keeps Capell abilities in its own role assignments and leaves the host's roles and permission tables alone                                  |
| `CAPELL_REFUSE_ACCOUNTS_WITHOUT_POLICY`        | `true`                                              | Inside a host's own panel, keeps the host's Users and Roles screens to Capell's Administrators while the host has no policy for them. A new install sets `false`                   |
| `CAPELL_INSTALL_DEBUG`                         | `false`                                             | Logs installer events for support debugging                                                                                                                                        |
| `CAPELL_INSTALL_DEBUG_PACKAGE_SELECTION`       | `false`                                             | Logs installer package-selection mode, prompt defaults, and selected packages for support debugging                                                                                |
| `CAPELL_INSTALL_WELCOME_ROUTES_WEB_PATH`       | `routes/web.php`                                    | Routes file patched when the installer toggles the welcome route                                                                                                                   |
| `CAPELL_INSTALL_WELCOME_ENV_PATH`              | `.env`                                              | Env file patched when the installer toggles the welcome route                                                                                                                      |
| `CAPELL_INSTALL_MODE`                          | _(null)_                                            | Enables `capell:cloud-bootstrap` when set to `cloud`                                                                                                                               |
| `CAPELL_CLOUD_REGISTRATION_URL`                | _(null)_                                            | Capell Cloud registration endpoint used by `capell:cloud-bootstrap`                                                                                                                |
| `CAPELL_REGISTRATION_TOKEN`                    | _(null)_                                            | Secret token for Capell Cloud registration                                                                                                                                         |
| `CAPELL_SITE_URL`                              | _(null)_                                            | Public site URL assigned by the cloud host; never falls back to `APP_URL`                                                                                                          |
| `CAPELL_INSTALL_PACKAGES`                      | _(empty)_                                           | Comma-separated package list for cloud bootstrap installs                                                                                                                          |
| `CAPELL_INSTALL_THEME`                         | `default`                                           | Theme key used by cloud bootstrap installs                                                                                                                                         |
| `CAPELL_ADMIN_NAME`                            | `Admin`                                             | Bootstrap admin name fallback when cloud credentials omit a name                                                                                                                   |
| `CAPELL_ADMIN_EMAIL`                           | _(empty)_                                           | Bootstrap admin email fallback when cloud credentials omit an email                                                                                                                |
| `CAPELL_LOCKDOWN_FILE`                         | `storage/framework/capell-lockdown.json`            | Lockdown state file path                                                                                                                                                           |
| `CAPELL_LOCKDOWN_USER_IDS`                     | _(empty)_                                           | Comma-separated user IDs allowed to bypass Lockdown                                                                                                                                |
| `CAPELL_LOCKDOWN_EMAILS`                       | _(empty)_                                           | Comma-separated user emails allowed to bypass Lockdown                                                                                                                             |
| `CAPELL_DEVELOPER_PAGE`                        | `true`                                              | Shows the developer dashboard page                                                                                                                                                 |
| `CAPELL_SYSTEM_HEALTH_PAGE`                    | `true`                                              | Shows the system health dashboard page                                                                                                                                             |
| `CAPELL_DEVELOPER_TOOLS_PHP_WRITES`            | `local_only`                                        | Controls developer tooling PHP file writes                                                                                                                                         |
| `CAPELL_DEVELOPER_TOOLS_DATABASE_WRITES`       | `local_only`                                        | Controls developer tooling database writes                                                                                                                                         |
| `CAPELL_DEVELOPER_TOOLS_READONLY_PREVIEW`      | `true`                                              | Keeps developer tooling previews read-only                                                                                                                                         |
| `CAPELL_DEVELOPER_TOOLS_EDITOR_URL_TEMPLATE`   | _(null)_                                            | Editor URL template for opening local files                                                                                                                                        |

The three activity-collection env vars above are read only when the Capell Admin package is absent. With Admin present — the normal case — Admin's own **Settings → Dashboard** values (`analytics_collection_enabled`, `analytics_search_collection_enabled`, `analytics_activity_retention_days`) take over instead, and the env vars are silently ignored. If the settings table is unreadable, Admin falls back to its own field defaults, not to these env vars. Configure activity collection through Admin in a normal install; the env vars exist for Admin-less or headless deployments. `CAPELL_ANALYTICS_RATE_LIMIT_PER_MINUTE` has no Admin equivalent and is always read from config.

Without granted analytics consent the page-view beacon records no visitor marker; while analytics is undecided it records only the aggregate page-view and click counts, and only when `CAPELL_PRIVACY_FIRST_PARTY_COUNTER` is on. Clicks are recorded by where they went or which control they were, never by their text, and never write a visitor marker. A refusal, Global Privacy Control or Do Not Track stops both. `capell.privacy.consent.opt_out_signal_categories` (default `analytics` and `marketing`) lists the categories those signals refuse, and `capell.privacy.consent.purposes` maps named purposes such as `youtube` to a category. See [Privacy consent](../../packages/frontend/docs/privacy-consent.md).

Search-term recording is opt-in and currently has no built-in caller: enabling `CAPELL_ANALYTICS_SEARCH_COLLECTION_ENABLED` (or the Admin equivalent) does nothing on its own until a package records searches through `RecordSearchActivityAction`. When it does, the term is lowercased, whitespace-collapsed, and dropped if empty, over 160 characters, or the _entire_ term matches an email, URL, or phone-number pattern — a query only containing an address, such as a bare email, is filtered; the same address inside a longer sentence is not.

Raw activity rows are pruned daily by `capell:activity:prune`, scheduled at 00:40 UTC. `CAPELL_ANALYTICS_ACTIVITY_RETENTION_DAYS` (or its Admin equivalent) is clamped to 1–7 regardless of what is configured. The prune removes whole UTC days: with one day of retention, the night after 10 November removes every bucket from before 11 November. It refuses while any expired day lacks a daily metric rollup or a page and click rollup that counted the whole day. A day older than `CAPELL_ANALYTICS_DAILY_ROLLUP_RETENTION_DAYS` needs neither, as its daily counts would be pruned anyway.

Before then, `capell:activity:rollup` (00:25 UTC) rolls each UTC day into daily totals and into a daily count per page and per click name, so the dashboard's top pages, trending pages and top clicks can cover a year. A day is rolled up only once it is over: `--day=` refuses today, because views still arriving would be missed and the prune would then remove them as counted. A rollup counts a day whole only when the start it recorded, taken before it read the raw rows, is after the day ended. The rollup also rolls up any earlier day whose raw rows are still held but which has no such rollup, such as a night whose rollup failed or a day rolled up before it was over; a day that fails is reported and the other days still run. It counts every site and language that holds raw rows on the day as well as the enabled ones, so a site switched off or a language removed is counted before its rows are pruned, and the saved totals of a site or language a run does not count are kept. While collection is paused it still rolls up the activity already recorded.

The first `capell:activity:rollup` after the upgrade to this release counts again every day whose raw rows are held, back to the daily-count retention, before anything else, whether collection is on or off and whichever sites are enabled. The release before it recorded a rollup's start only once it had read the day, so none of its rollups is taken as proof that a day was counted whole. The rollup records in the upgrade log (`core.activity-counted-days`) that the recount finished without a failure, and until it has, the three prunes refuse and say why. The previous bucket prune removed rows up to a time of day, so a day may have lost part of its rows after it was rolled up. A saved total is never lowered by the recount: where it is higher than the rows still held count, it is kept and the day is recorded as partial, so its page and click counts come from what is left and no page trends against it. Where the recount is higher, the earlier rollup missed views that arrived after it read the day, or a site or language it left out, and the recount is saved. The first night's rollup therefore reads every held bucket and visitor marker once, so it takes longer than a usual night.

The rollup, with its arrival-source fold, and the three prunes (`capell:activity:prune`, `capell:activity:prune-visitors` and `capell:metrics:prune`) share one lock, whether the scheduler or a person runs them, so they run one after another and none removes a day while another is counting it. A command that finds the lock held waits up to 15 minutes, then stops without changing anything and says so; the next scheduled run tries again. The lock is held by the database the activity is stored in, so it covers every process and server using that database whatever cache store each uses: a named lock (`GET_LOCK`) on MySQL and MariaDB, an advisory lock on PostgreSQL and a lock file beside an SQLite database file. It is held on a connection of its own to the server the activity is written to, never a read replica, and never a persistent connection the work could share, and let go when the process ends, so a process that dies cannot block the work. Before each removal a command checks that it still holds the lock, and stops without removing anything more if its lock connection has closed. On any other database the commands refuse, as the work could not be kept apart there. They also refuse a PostgreSQL connection through a transaction pooler such as PgBouncer (`pooled` without a `direct` endpoint; with one, the lock uses the direct endpoint) and a connection whose settings list several servers to write to, as each server keeps its own locks, even though the database manager connects to just one of them. A pooler the connection does not declare cannot be detected, so point the activity connection past it. On a Galera cluster each node keeps its own locks too, so every process must reach the same node, as through a single-writer proxy. The operations health check `core.activity-maintenance-lock` warns when the lock has been held for more than six hours, as a run that hangs keeps every later rollup and prune waiting. On a database that offers no such lock it warns that it cannot tell, as the rollup and prunes refuse to run there.

Trending compares the last 30 days with the 30 before, so it is shown only once every day of both periods is counted, from its daily counts or from raw rows still held. A day whose page counts cover only part of it, such as a day the previous prune cut through, is not counted whole, so trending waits until both periods are past it. An earlier period counted in full with no views is known, so a page that gained from nothing trends: after an upgrade it returns about 60 days later, when the rollup has covered both periods. A day with more than 200 pages keeps the busiest 200 by name and counts the rest under `(other)`, so a page left out had at most as many views as the least viewed page kept that day. Trending counts a page's gain as the least it can be, adding that many views to its earlier period for each such day it was left out. What the daily counts keep is allow-listed:

- Page views per page address and clicks per click name, at most 200 of each per site, language and day. The busiest are kept and the rest count under `(other)`, so each day's total stays true.
- Never a search term. It is free text a visitor typed and can hold personal data, so it lives only as long as the raw rows.

Rolling a day up again rewrites its counts from the raw rows, never adding to them, so a correction such as a recount after bots are filtered out takes effect. That is allowed only while the day's raw rows are all still held, whatever the day's age: a day past the retention that the prune has not yet removed can still be recounted. A rollup from the raw buckets records the day's earliest bucket, and once that bucket is gone the day has lost its start. A rollup from before this release did not record its earliest bucket, so it cannot show whether the day has lost its start: such a day is counted again, and none of its saved totals falls below what that rollup saved. Once the prune has removed a day's raw rows, or the day has lost its start, `capell:activity:rollup --day=` refuses to roll it up again, keeps its stored daily totals and says why, because counting what is left would replace them with less. The same rule applies to the visitor rollup and the visitor-marker retention. The first rollup of a day is never refused, so a held day that was never rolled up is still rolled up from what remains. A day that held no raw rows when it was rolled up, such as a quiet day on a new site, loses nothing by being counted again, so it is never refused either, however old it is. The daily counts are pruned with the daily metric rollups.

Visitor-day markers are separate rows with their own schedule, `capell:activity:prune-visitors` at 00:45 UTC, and their own window: `CAPELL_ANALYTICS_VISITOR_RETENTION_DAYS` is clamped to 14–400 and has no Admin settings equivalent. The floor of 14 is deliberate — the dashboard compares the last seven days against the seven before them. Each marker is a truncated HMAC of site, address and user agent, salted with the application key and the UTC day; the daily rotation means the same person is unlinkable across days, so a returning visitor counts once per day. A multi-day figure is therefore visitor-days, never a number of people: the dashboard shows it as average daily visitors. A day whose markers are still held is counted from them, and an older day from its daily unique-visitor rollup. The marker does not depend on the language, so a site-wide figure counts a visitor who read two languages once that day; the rollup keeps a site-wide count for that reason, besides one per language. A day rolled up before this release has no site-wide count, so the rollup counts it again from its markers while they are held, and the visitor prune keeps them until it has. An older day whose markers are already gone keeps adding up its languages.

Where visits arrived from is kept as daily totals per site, language and UTC day: another public site's hostname for a referrer, and the `utm_source`, `utm_medium` and `utm_campaign` values for a campaign. They have no visitor link and are recorded only alongside a page view the consent rules above allow. Each site gathers at most 200 distinct names per language, type and day; later new names count under `(other)`. Once a day is over, `capell:activity:rollup` counts a name that brought fewer than three arrivals that day under `(other)` as well. The totals have no visitor link, so the rule counts arrivals, not people: one person who arrives three times from the same name keeps it. Each day is folded in its own transaction, which adds to `(other)` only the arrivals of the names it removed, so running the fold again over a day already folded changes nothing and an arrival is never counted twice. The totals are kept for a year, and a rare name is the likeliest to point to one person, such as a personal site, a private dashboard or a campaign made for one recipient, while a name many visitors share says where traffic comes from and little about anyone. A referrer is kept as the full hostname of the referring site. These totals are pruned with the daily metric rollups by `capell:metrics:prune` at 00:50 UTC, after `CAPELL_ANALYTICS_DAILY_ROLLUP_RETENTION_DAYS`.

`CAPELL_DISABLE_CACHE_SAVE_KEYS` accepts exact keys, wildcard patterns, or regex patterns:

```env
CAPELL_DISABLE_CACHE_SAVE_KEYS=page-*,/^user-\d+$/,my-key
```

Up to Capell 1.0.100 this line changes nothing: set `disable_cache_save_keys` in `config/capell.php`.

Source: `packages/core/config/capell-redirects.php`

| Variable                        | Default | Used for                             |
| ------------------------------- | ------- | ------------------------------------ |
| `CAPELL_REDIRECTS_AUTO_ENABLED` | `true`  | Enables automatic redirect behaviour |

## Admin Config

Source: `packages/admin/config/capell-admin.php`

| Variable                                                        | Default      | Used for                                                                                                                             |
| --------------------------------------------------------------- | ------------ | ------------------------------------------------------------------------------------------------------------------------------------ |
| `CAPELL_ADMIN_PATH`                                             | `admin`      | Filament panel path and admin-owned route prefix                                                                                     |
| `CAPELL_ADMIN_DOMAIN`                                           | _(null)_     | Optional host restriction for admin panel and admin-owned routes                                                                     |
| `CAPELL_ADMIN_PANEL_IN_EVERY_COMMAND`                           | `false`      | Makes the admin panel at the start of every Artisan command and visitor's request, instead of when one first asks for it             |
| `CAPELL_AUTO_CLEAR_CACHE`                                       | `true`       | Clears relevant caches after admin writes                                                                                            |
| `CAPELL_AUTO_REFRESH_CACHE`                                     | `false`      | Refreshes page cache after admin writes where supported                                                                              |
| `CAPELL_ADMIN_SECURITY_HEADERS_ENABLED`                         | `true`       | Adds admin response security headers                                                                                                 |
| `CAPELL_ADMIN_LOGIN_LINKS_ENABLED`                              | `true`       | Allows one-time admin sign-in links, including `capell:user`                                                                         |
| `CAPELL_ADMIN_LOGIN_LINK_EMAIL_REQUESTS`                        | `false`      | Shows "Email me a sign-in link" on the admin login page (off by default)                                                             |
| `CAPELL_ADMIN_LOGIN_LINK_EXPIRES_IN_MINUTES`                    | `15`         | Minutes an admin sign-in link works before it expires                                                                                |
| `CAPELL_ADMIN_AGENT_TOOL_INVOCATIONS_PER_MINUTE`                | `30`         | Admin agent tool invocations each signed-in user may make per minute before receiving 429                                            |
| `CAPELL_AUTO_TRANSLATE_LANGUAGE_TEXT`                           | `true`       | Shows the auto-translate action on language repeater tabs                                                                            |
| `CAPELL_TRANSLATION_TABS_ORIENTATION`                           | `horizontal` | Default tab layout (`horizontal` or `vertical`) for translation tabs; config key `capell-admin.translation_tabs_orientation`         |
| `CAPELL_BIN_DAYS`                                               | `30`         | Whole days that deleted content stays in the bin; `0` never clears it. Config key `capell-admin.bin.days`                            |
| `CAPELL_SHOW_CONFIGURATOR_TYPE_HINT`                            | `false`      | Allows developer-only configurator class path hints in blueprint selectors when the admin setting also enables them                  |
| `CAPELL_LAYOUT_BUILDER_PREVIEW_MATCH_FRONTEND_CONTAINER_LAYOUT` | `true`       | Keeps admin layout previews aligned with frontend container behaviour                                                                |
| `CAPELL_ASK_HOW_IT_WENT`                                        | `true`       | Asks once on the dashboard, after the first publish, how it went; Capell sends nothing itself                                        |
| `CAPELL_UPDATE_DANGER_THRESHOLD`                                | `3`          | Version-behind count treated as dangerous in upgrade notices                                                                         |
| `CAPELL_UPDATE_API_ENABLED`                                     | _(null)_     | Turns the update check on or off; empty leaves it to "Look for new versions of Capell" in Settings, which starts off                 |
| `CAPELL_UPDATE_API_TIMEOUT_SECONDS`                             | `10`         | Update check timeout                                                                                                                 |
| `CAPELL_UPDATE_NOTIFICATIONS_ENABLED`                           | `true`       | Enables scheduled upgrade summary notifications                                                                                      |
| `CAPELL_UPDATE_NOTIFICATION_FREQUENCY`                          | `weekly`     | Schedule frequency for upgrade summary notifications                                                                                 |
| `CAPELL_UPDATE_NOTIFICATION_EMAILS`                             | _(empty)_    | Comma-separated email recipients for upgrade summaries                                                                               |
| `CAPELL_EXTENSIONS_COMPOSER_DRIFT_AUTO_FIX`                     | `false`      | Allows all-package Composer drift repair through `capell:extensions:repair-composer-drift --all`; dashboard reads never run Composer |

Use the shared admin entrypoint helper when configuring Filament:

```php
use Capell\Admin\Support\AdminPanelEntrypoint;

return $panel
    ->domain(AdminPanelEntrypoint::domain())
    ->path(AdminPanelEntrypoint::path());
```

See [Admin domain and path](../admin/admin-domain.md) for path-only and subdomain examples.

## Frontend Config

Source: `packages/frontend/config/capell-frontend.php`

| Variable                                               | Default                                          | Used for                                                                                               |
| ------------------------------------------------------ | ------------------------------------------------ | ------------------------------------------------------------------------------------------------------ |
| `CAPELL_FRONTEND_LAYOUT_FILE`                          | `capell::app`                                    | Default Blade layout for frontend page rendering                                                       |
| `CAPELL_FRONTEND_CONTAINER_WIDTH_DEFAULT`              | _(null)_                                         | Default layout container width key when the layout has no override                                     |
| `CAPELL_FRONTEND_PUBLIC_AGGRESSIVE_PREFETCH`           | `false`                                          | Enables Laravel Vite aggressive prefetching for public assets                                          |
| `CAPELL_FRONTEND_STYLESHEET_RECOVERY_ENABLED`          | `true`                                           | Enables stable fallback and bounded retry for failed critical stylesheets                              |
| `CAPELL_FRONTEND_STYLESHEET_FALLBACK_URL`              | `/vendor/capell-frontend/capell-frontend.css`    | Stable local stylesheet used while the intended asset is unavailable                                   |
| `CAPELL_FRONTEND_STYLESHEET_RECOVERY_RUNTIME_URL`      | `/vendor/capell-frontend/stylesheet-recovery.js` | Stable local URL for the recovery runtime                                                              |
| `CAPELL_FRONTEND_STYLESHEET_RECOVERY_INLINE`           | `true`                                           | Inlines the recovery runtime (authorise it in `script-src` by hash); `false` keeps the external script |
| `CAPELL_HTML_CACHE`                                    | `true`                                           | Enables static HTML cache reads                                                                        |
| `CAPELL_WRITE_HTML_CACHE`                              | `true`                                           | Allows static HTML cache writes                                                                        |
| `CAPELL_PUBLIC_RENDER_DATA_CACHE`                      | `true`                                           | Caches hydrated public render payloads                                                                 |
| `CAPELL_MINIFY_HTML`                                   | `true`                                           | Minifies rendered HTML before returning or caching                                                     |
| `CAPELL_MODEL_EVENT_REGISTRATION_MODE`                 | `deferred`                                       | Cache event tracking mode: `sync`, `deferred`, or `async`                                              |
| `CAPELL_FRONTEND_REDIRECT_EXTRA_SLASHES`               | `true`                                           | Moves a path with a slash at its end, or doubled slashes, to the path without them                     |
| `CAPELL_FRONTEND_REGISTER_HOME_ROUTE`                  | `false`                                          | Registers `/` to the Capell frontend controller                                                        |
| `CAPELL_FRONTEND_USE_SITE_DOMAIN_FOR_URLS`             | `false`                                          | Rewrites generated frontend URLs to the resolved site domain                                           |
| `CAPELL_THROW_ON_NO_SITES`                             | `false`                                          | Throws instead of returning 404 when no sites exist                                                    |
| `CAPELL_AUTO_CREATE_SYSTEM_PAGES`                      | `true`                                           | Auto-creates missing system pages when resolving fallback pages                                        |
| `CAPELL_FRONTEND_DEFAULT_SCHEME`                       | _(null)_                                         | Optional forced scheme for generated frontend URLs, such as `https`                                    |
| `CAPELL_SITE_BASE_URL`                                 | _(null)_                                         | Base URL override for generated site URLs                                                              |
| `CAPELL_FRONTEND_PURGE_QUEUE`                          | `default`                                        | Queue used for CDN purge jobs                                                                          |
| `CAPELL_FRONTEND_CDN_PROVIDER`                         | _(null)_                                         | CDN purge provider: `cloudflare`, `fastly`, or `varnish`                                               |
| `CAPELL_FRONTEND_CLOUDFLARE_PURGE_TOKEN`               | _(null)_                                         | Cloudflare API token for tag purges                                                                    |
| `CAPELL_FRONTEND_CLOUDFLARE_ZONE_ID`                   | _(null)_                                         | Cloudflare zone ID for tag purges                                                                      |
| `CAPELL_FRONTEND_FASTLY_API_KEY`                       | _(null)_                                         | Fastly API key for surrogate-key purges                                                                |
| `CAPELL_FRONTEND_FASTLY_SERVICE_ID`                    | _(null)_                                         | Fastly service that the surrogate keys belong to                                                       |
| `CAPELL_FRONTEND_VARNISH_URL`                          | _(null)_                                         | Varnish endpoint used for BAN requests                                                                 |
| `CAPELL_DEBUG_LOG`                                     | `false`                                          | Adds frontend resolution debug logging                                                                 |
| `CAPELL_FRONTEND_STATIC_ARTIFACTS_PATH`                | _(null)_                                         | Override directory for `capell:generate-html` output; defaults to storage                              |
| `CAPELL_ERROR_PAGE_MANIFEST_DIRECTORY`                 | _(null)_                                         | Directory for the generated error-page manifests; defaults to `storage/framework`                      |
| `CAPELL_FRONTEND_TAILWIND_OUTPUT_CSS`                  | `resources/css/capell/frontend.css`              | Path the generated frontend Tailwind stylesheet is written to                                          |
| `CAPELL_FRONTEND_EXTERNAL_INTEGRITY_POLICY`            | `warn`                                           | Subresource-integrity policy for external assets: `off`, `warn`, or `require`                          |
| `CAPELL_CACHE_INVALIDATION_GRAPH_MAX_DEPTH`            | `20`                                             | Maximum traversal depth when resolving which cache entries a change invalidates                        |
| `CAPELL_CACHE_INVALIDATION_GRAPH_MAX_NODES`            | `5000`                                           | Safety bound on nodes visited during cache-invalidation traversal                                      |
| `CAPELL_CACHE_INVALIDATION_GRAPH_MAX_EDGES`            | `10000`                                          | Safety bound on edges walked during cache-invalidation traversal                                       |
| `CAPELL_FRONTEND_PUBLIC_VIEW_QUERY_GUARD_ENABLED`      | `true`                                           | Detects database queries executed from public Blade views                                              |
| `CAPELL_FRONTEND_PUBLIC_VIEW_QUERY_GUARD_MODE`         | `exception`                                      | Guard reaction: `exception` to fail loudly, or `log` to record and continue                            |
| `CAPELL_FRONTEND_PUBLIC_VIEW_QUERY_GUARD_DOCS_URL`     | _(docs.capell.app symptom table)_                | Help URL embedded in the guard's error message                                                         |
| `CAPELL_FRONTEND_PUBLIC_RENDER_CONTRACT_RECORD_PASSED` | `false`                                          | Records passing public render-contract checks as events                                                |
| `CAPELL_FRONTEND_PUBLIC_RENDER_CONTRACT_RECORD_FAILED` | `true`                                           | Records failing public render-contract checks as events                                                |

The public view query guard is a development safeguard: queries belong in the render
pipeline, not in Blade. Set `CAPELL_FRONTEND_PUBLIC_VIEW_QUERY_GUARD_MODE=log` in
production if you would rather record violations than return an error page. Any value
other than `log` is treated as `exception`.

HTML content rendering is sanitized by `RenderHtmlContentAction`; Blade directives are not evaluated. It uses the Core `RichText` sanitiser profile; declare any extra markup as an `HtmlSanitizerProfileExtension`. See `packages/frontend/docs/security.md`.

## First Administrator From The Environment

Source: `capell.install.admin_user` in `packages/core/config/capell.php`

| Variable                      | Default   | Used for                                                      |
| ----------------------------- | --------- | ------------------------------------------------------------- |
| `CAPELL_SETUP_ADMIN_NAME`     | _(empty)_ | First administrator name used by `php artisan capell:install` |
| `CAPELL_SETUP_ADMIN_EMAIL`    | _(empty)_ | First administrator email                                     |
| `CAPELL_SETUP_ADMIN_PASSWORD` | _(empty)_ | First administrator plaintext password; hashed on create      |

`capell:install` uses these values only when all three are set. For a local demo install:

```dotenv
CAPELL_SETUP_ADMIN_NAME="Demo Admin"
CAPELL_SETUP_ADMIN_EMAIL=admin@example.test
CAPELL_SETUP_ADMIN_PASSWORD=password123
```

`CAPELL_SETUP_ADMIN_PASSWORD` is not encrypted in `.env` and should not be pre-hashed. Laravel hashes it before saving the admin user. Remove all three values once the install has finished.

## Marketplace Config

Set `capell.marketplace.auth_workspace_path` (or `CAPELL_MARKETPLACE_AUTH_WORKSPACE_PATH`) to a suitable workspace when the default `storage/framework/composer` cannot be used. The parent must exist. In the default `posix` trust mode, PHP POSIX support is required and every directory in both the original and resolved symlink ancestor chains must be owned by root or the worker and must not be group- or world-writable. A sticky world-writable ancestor is allowed only with an explicit override whose immediate parent belongs to the worker. The workspace itself cannot be a symlink. The doctor checks the parent even before the workspace exists and reports an indeterminate scan if directory metadata cannot be read.

A sticky, world-writable ancestor such as `/tmp` is accepted when the workspace's own parent directory belongs to the worker, because the sticky bit stops other users renaming or removing entries they do not own; a world-writable ancestor without the sticky bit is always refused.

On Windows, an operator may explicitly set `capell.marketplace.auth_workspace_trust` (or `CAPELL_MARKETPLACE_AUTH_WORKSPACE_TRUST`) to `acl` and configure `auth_workspace_path`. This skips POSIX owner checks and logs a warning; the operator must secure the override and its ancestors using Windows ACLs. The default `posix` mode refuses operation without POSIX support.

Source: `packages/marketplace/config/capell-marketplace.php`

| Variable                                                   | Default                                                          | Used for                                                                                                            |
| ---------------------------------------------------------- | ---------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------- |
| `CAPELL_MARKETPLACE_ENABLED`                               | `true`                                                           | Enables Marketplace integration                                                                                     |
| `CAPELL_INSTANCE_ID`                                       | _(null)_                                                         | Existing Marketplace instance ID                                                                                    |
| `CAPELL_MARKETPLACE_URL`                                   | `https://capell.app/api/v1`                                      | Marketplace API base URL                                                                                            |
| `CAPELL_MARKETPLACE_WEB_URL`                               | `https://capell.app`                                             | Public Marketplace web URL                                                                                          |
| `CAPELL_MARKETPLACE_TRUSTED_HOSTS`                         | `capell.app`                                                     | Comma-separated first-party hosts (each with its subdomains) that remote Marketplace links may use, over https only |
| `capell-marketplace.marketplace.timeout_seconds`           | `10`                                                             | Marketplace API request timeout                                                                                     |
| `capell-marketplace.marketplace.telemetry_timeout_seconds` | `3`                                                              | Marketplace telemetry request timeout                                                                               |
| `capell-marketplace.marketplace.cache_ttl_seconds`         | `300`                                                            | Fresh Marketplace response cache TTL                                                                                |
| `capell-marketplace.marketplace.stale_cache_ttl_seconds`   | `3600`                                                           | Stale Marketplace response cache TTL                                                                                |
| `capell-marketplace.marketplace.warm_throttle_seconds`     | `60`                                                             | Minimum seconds between catalogue cache warm runs                                                                   |
| `CAPELL_MARKETPLACE_CATALOGUE_PAGE_LIMIT`                  | `3`                                                              | Page limit for catalogue fetches                                                                                    |
| `CAPELL_MARKETPLACE_WEBHOOK_URL`                           | _(null)_                                                         | Explicit public callback URL for Marketplace events                                                                 |
| `CAPELL_MARKETPLACE_WEBHOOK_SECRET`                        | _(null)_                                                         | Shared secret for Marketplace webhook verification                                                                  |
| `CAPELL_MARKETPLACE_TROUBLESHOOTING_URL`                   | `https://docs.capell.app/core/operations/debugging-marketplace/` | Help URL shown in Marketplace diagnostics                                                                           |
| `CAPELL_MARKETPLACE_QUEUE_CONNECTION`                      | `database`                                                       | Queue connection Marketplace install jobs are sent to                                                               |
| `CAPELL_MARKETPLACE_HTTP_PROXY`                            | _(null)_                                                         | Proxy URL applied to every outbound marketplace call                                                                |
| `CAPELL_MARKETPLACE_HTTP_VERIFY`                           | _(null)_                                                         | Path to a CA bundle, or `false`, for every outbound marketplace call                                                |
| `CAPELL_MARKETPLACE_QUEUE`                                 | `capell-marketplace`                                             | Named queue Marketplace install jobs are sent to                                                                    |
| `CAPELL_MARKETPLACE_QUEUED_STALE_AFTER_SECONDS`            | `120`                                                            | How long an install may sit queued before Capell reports that nothing is consuming the queue                        |
| `CAPELL_MARKETPLACE_WORKER_HEARTBEAT_STALE_AFTER_SECONDS`  | `300`                                                            | How long a recorded worker heartbeat still counts as evidence a worker is running                                   |
| `CAPELL_MARKETPLACE_HEALTH_HTTP_PROBE`                     | `true`                                                           | Whether the post-install health check also requests the site's own homepage                                         |
| `CAPELL_MARKETPLACE_HEALTH_HTTP_TIMEOUT_SECONDS`           | `5`                                                              | Timeout for that homepage request                                                                                   |
| `CAPELL_MARKETPLACE_HEARTBEAT_SCHEDULED`                   | `true`                                                           | Whether the scheduled Marketplace heartbeat runs                                                                    |
| `CAPELL_MARKETPLACE_HEARTBEAT_AT`                          | `02:40`                                                          | Local scheduler time for the Marketplace heartbeat                                                                  |
| `CAPELL_LICENCE_KEY`                                       | empty                                                            | Comma-separated licence keys for Capell Pro and paid packages                                                       |
| `CAPELL_LICENCE_CHECK_SCHEDULED`                           | `true`                                                           | Whether the daily site licence check runs                                                                           |
| `CAPELL_LICENCE_CHECK_AT`                                  | `03:10`                                                          | Local scheduler time for the daily site licence check                                                               |
| `CAPELL_MARKETPLACE_SHARE_SETUP_MILESTONES`                | `false`                                                          | Opt in to reporting the first fully passing `capell:doctor` run, once, as a timestamp in the next heartbeat         |
| `CAPELL_MARKETPLACE_AUTO_UPDATE_SCHEDULED`                 | `false`                                                          | Whether unattended Marketplace updates are scheduled                                                                |
| `CAPELL_MARKETPLACE_AUTO_UPDATE_AT`                        | `03:20`                                                          | Local scheduler time for unattended Marketplace updates                                                             |
| `CAPELL_MARKETPLACE_DEPLOYMENT_WAIT_HOURS`                 | `72`                                                             | Hours an operation waits for its deploy before it fails so the operator can act                                     |

Marketplace installs do not use `QUEUE_CONNECTION`. They are pinned to
`CAPELL_MARKETPLACE_QUEUE_CONNECTION` (default `database`) and the named queue
`capell-marketplace`. A worker started as plain `php artisan queue:work` consumes the
`default` queue and will never pick these jobs up — the admin UI stays at "queued"
with no error. Run a worker that names the queue, and allow enough time for Composer:

```bash
php -d memory_limit=640M artisan queue:work database --queue=capell-marketplace --timeout=900 --memory=512
```

If you set this connection to `sync`, the Composer install runs inside the web request
and will be killed by `max_execution_time`. Keep it on a real queue connection.

After every package change, Capell runs a health check before it calls the operation a
success, and rolls `composer.json`, `composer.lock` and `vendor/` back to how they were
if that check refuses the site. The primary probe boots a fresh PHP process — it needs
no web server and no publicly reachable hostname, and it checks bootstrap and autoload
state rather than that something answers on a port. `CAPELL_MARKETPLACE_HEALTH_HTTP_PROBE`
controls only the secondary request to your own homepage; turning it off loses a
confirmation but can never turn a failure into a pass, because a probe that cannot
connect already skips rather than failing. A site that is not reachable from inside
itself — behind a load balancer, or in a container — is a normal deployment, not a
broken one.

Only override `CAPELL_MARKETPLACE_URL` for staging or self-hosted Marketplace APIs. If Marketplace reports that `api/registration-sessions` cannot be found, the app is probably using an old unversioned API URL.

## Security-Relevant Keys Without Env Vars

These change what anonymous visitors can reach, or what protections apply. None has an
env var, so they are only settable by publishing the config file — and easy to miss.

The agent tool throttle uses Laravel’s rate limiter cache store (`cache.limiter`, or the default cache store when unset). In production, configure it to use a shared store with atomic increments, such as Redis or a shared database, across all application workers and nodes. The `array` store is process-local and cannot enforce this limit across requests.

| Config key                                                    | Default                                                                                                                                                                              | Effect                                                                                                                                                                                                                                                                                                                                                                                                      |
| ------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `capell-admin.security_headers.headers`                       | `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy: camera=(), microphone=(), geolocation=()`, `X-Frame-Options: SAMEORIGIN` | Literal header map stamped on every admin response. Publishing replaces the whole map, so add a CSP or change the frame policy here. Only the `enabled` flag has an env var.                                                                                                                                                                                                                                |
| `capell-admin.agent.tool_invocations_per_minute`              | `30`                                                                                                                                                                                 | Admin agent tool invocations each signed-in user may make per minute; further calls receive 429 with `Retry-After`.                                                                                                                                                                                                                                                                                         |
| `capell-frontend.fallback_public_views.view_names`            | `[]`                                                                                                                                                                                 | Allowlist of full Blade view names unresolved public paths or route names may render; top-level views also require registration                                                                                                                                                                                                                                                                             |
| `capell-frontend.fallback_public_views.prefixes`              | `[]`                                                                                                                                                                                 | Permitted leading view segments for fallback views. Widening this exposes more application templates to anonymous visitors.                                                                                                                                                                                                                                                                                 |
| `capell-frontend.route.reserved_domains`                      | `[]`                                                                                                                                                                                 | Hosts the frontend catch-all must never serve. The admin domain is reserved automatically.                                                                                                                                                                                                                                                                                                                  |
| `capell-frontend.route.reserved_prefixes`                     | `[]`                                                                                                                                                                                 | Path prefixes excluded from frontend catch-all routing                                                                                                                                                                                                                                                                                                                                                      |
| `capell-frontend.route.reserved_exact_paths`                  | `[]`                                                                                                                                                                                 | Exact paths excluded from frontend catch-all routing                                                                                                                                                                                                                                                                                                                                                        |
| `capell-frontend.route.url_regex`                             | negative-lookahead regex                                                                                                                                                             | Decides which URLs the frontend catch-all claims. Excludes admin, api, livewire, storage, and asset extensions; allows `.html`.                                                                                                                                                                                                                                                                             |
| `capell-frontend.public_view_query_guard.ignored_connections` | `[]`                                                                                                                                                                                 | Connections exempt from the public-render query guard. Adding one silently disables leak detection for it.                                                                                                                                                                                                                                                                                                  |
| `capell-frontend.public_html_authoring_markers`               | `[]`                                                                                                                                                                                 | Extra substrings treated as unsafe authoring markers when inspecting public HTML                                                                                                                                                                                                                                                                                                                            |
| `capell-frontend.cache_skip_authenticated`                    | `true`                                                                                                                                                                               | Bypasses the frontend HTML cache for signed-in requests. Leave enabled unless you are certain no per-user content is rendered.                                                                                                                                                                                                                                                                              |
| `capell.runtime.auth_paths`                                   | `login`, `register`, `forgot-password`, `reset-password/*`, `email/verify*`, `confirm-password`, `two-factor-challenge`                                                              | Path patterns the runtime resolver classifies as auth context                                                                                                                                                                                                                                                                                                                                               |
| `capell-admin.user_resource.role_schema_types`                | `['super_admin' => 'administrator']`                                                                                                                                                 | Maps a role to the user form schema it sees, controlling which fields that role can edit                                                                                                                                                                                                                                                                                                                    |
| `filament-shield.panel_user.enabled`                          | `false`                                                                                                                                                                              | When `true`, every user created in a web request (a registration, a customer account, an import) receives the `panel_user` role and a login to the admin panel. Capell sets `false` unless the application's own `config/filament-shield.php` sets it; `capell:doctor` fails while it is `true`. Invited users, installer users and users created in the Users resource are admitted explicitly either way. |
| `capell-redirects.auto_redirects.status_code`                 | `301`                                                                                                                                                                                | HTTP status for redirects created automatically when a page URL changes. Only `enabled` has an env var.                                                                                                                                                                                                                                                                                                     |

## Other Keys Without Env Vars

Commonly adjusted, and not settable through the environment:

| Config key                                            | Default                                                                     | Effect                                                                                                                                                                             |
| ----------------------------------------------------- | --------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `capell.default_pages`                                | `home`, `error_404`, `maintenance`                                          | Pages created automatically for a new site                                                                                                                                         |
| `capell.retired_packages`                             | `capell-app/url-manager`                                                    | Packages that no longer exist and may remain only in an upgrade ledger. The version audit does not report them as missing installs                                                 |
| `capell.date_formats.date`                            | `j M Y`                                                                     | How a date is written for people, in the admin, on public pages and in emails, as "13 Jul 2027". Stored public pages show a new format after `php artisan capell:html-cache:clear` |
| `capell.date_formats.date_time`                       | `j M Y, H:i`                                                                | The same for a date with its time, as "13 Jul 2027, 19:30". In your own code: `Capell\Core\Support\Dates\DisplayDate`                                                              |
| `capell.media.crop_presets`                           | `thumbnail` 320×320, `card` 800×600, `hero` 1600×900, `open_graph` 1200×630 | Named crop presets offered on media edit; changing these changes generated derivative sizes                                                                                        |
| `capell.media.uploads.allowed_extensions`             | Common image, video, audio, document, caption, font and `zip` extensions    | File extensions the media library and admin upload fields will store. HTML, XML and script extensions stay refused even when listed, and an SVG must be a static drawing           |
| `capell.media.model`                                  | `Capell\Core\Models\Media`                                                  | Media model class override                                                                                                                                                         |
| `capell-frontend.default_layout` / `foundation_theme` | `default` / `default`                                                       | Fallbacks when a site or page specifies none                                                                                                                                       |
| `capell-frontend.redirect_default_site`               | `true`                                                                      | Redirects unmatched hosts to the default site instead of returning 404                                                                                                             |
| `capell-frontend.pagination_limit`                    | `12`                                                                        | Page-list page size when a caller passes no limit                                                                                                                                  |
| `capell-frontend.meta_title_seperator`                | `' \| '`                                                                    | Separator between site and page name in `<title>`. Note the spelling of the key.                                                                                                   |
| `capell-frontend.date_format`                         | `null`                                                                      | Date format on public pages. Null follows `capell.date_formats.date`                                                                                                               |
| `capell-frontend.tailwind.sources`                    | `resources/views/**/*.blade.php`                                            | Globs scanned for Tailwind class extraction                                                                                                                                        |
| `capell-frontend.tailwind.validate_sources`           | `false`                                                                     | Validates those globs before generating assets                                                                                                                                     |
| `capell-admin.navigation_badge_counts`                | `false`                                                                     | Global switch for admin navigation badge count queries                                                                                                                             |
| `capell-admin.resources.page.navigation_badge`        | `false`                                                                     | Hides the Pages navigation badge even when counts are enabled                                                                                                                      |
| `capell-admin.resources.user.navigation_badge`        | `false`                                                                     | Hides the Users navigation badge even when counts are enabled                                                                                                                      |
| `capell-admin.shortcuts`                              | `g p`, `g s`, `g t`, `g ,`, `g w`, `/`                                      | Admin keyboard shortcut map                                                                                                                                                        |
| `capell-admin.social_types`                           | 8 networks                                                                  | Social link types offered in the site social-icons form                                                                                                                            |

### Keys read by optional packages, not by this repository

Several keys live in a host config file but are consumed by an optional package. They do
nothing until that package is installed, and searching this repository for a consumer
finds none — which does not mean they are dead. Do not remove them.

| Config key                                                                           | Read by                                                                                  |
| ------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------- |
| `capell.publishing-studio.release_windows.*`, `.notifications.*`, `.review_policy.*` | `capell-app/publishing-studio` (`ReleaseWindowGuard`) and `capell-app/automation-studio` |
| `capell.sitemap.xml_path`, `.disk`, `.directory`                                     | `capell-app/site-discovery`                                                              |
| `capell-frontend.breakpoints.lg`                                                     | `capell-app/theme-foundation` views                                                      |

Release windows in particular are enforced by the Publishing Studio package. Without it
installed, setting those keys restricts nothing.

## Optional Static HTML Cache Disk

Static HTML cache output is owned by the installed cache/static package, not by `capell-app/frontend` alone. Only add a dedicated disk when that package's docs expect it. Older installs commonly use:

```php
'page_cache' => [
    'driver' => 'local',
    'root' => public_path('page-cache'),
    'throw' => false,
],
```

The web server user must be able to write to this path when the installed cache package has `CAPELL_WRITE_HTML_CACHE=true`. Do not configure Nginx or Apache to serve `public/page-cache` unless an installed cache package owns that directory and its public-output safety tests pass.

## Logging Channel

Add a dedicated Capell channel to `config/logging.php`:

```php
'capell' => [
    'driver' => 'single',
    'path' => storage_path('logs/capell.log'),
    'level' => 'debug',
],
```

Frontend logging uses this channel when it exists and falls back to Laravel logging when it does not.

## Morph Map

Register a morph map in the consuming app if polymorphic records may outlive class renames:

```php
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Blueprint;
use Illuminate\Database\Eloquent\Relations\Relation;

Relation::morphMap([
    'language' => Language::class,
    'page' => Page::class,
    'site' => Site::class,
    'blueprint' => Blueprint::class,
]);
```

## Related guides

- [Install guide](../getting-started/install.md)
- [Artisan commands](artisan-commands.md)
- [Admin setup](../admin/setup.md)
- [Frontend guide](../frontend/guide.md)
- [Operations troubleshooting](../operations/troubleshooting.md)

Package providers can register migration roots and their created tables with
`Capell\Core\Support\Migration\MigrationRootRegistry` during registration. Pass
the Composer package name, the migration directory, and a map from the creating
migration name to its base table name:

```php
app(\Capell\Core\Support\Migration\MigrationRootRegistry::class)->register(
    'example/widgets',
    __DIR__ . '/../database/migrations',
    ['2026_01_01_000000_create_widgets_table' => 'widgets'],
);
```

The installer checks registered roots for the selected packages before migrations.
Package migrations and models must use `TableName::resolve()` for those names;
registering a literal migration alone does not make that migration honour aliases.
External dependencies retain their own table-name configuration.

Security scans and approved remediation are described in [Security weakness scans](../operations/security-weaknesses.md). A security scan dry run still records findings.
