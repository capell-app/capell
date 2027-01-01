# Artisan Commands Reference

This reference covers commands shipped by the host packages in this repository: Core, Admin, and Frontend. Optional packages add their own commands; check their README or run `php artisan list capell` in the target app.

## Install And Upgrade

### `capell:install`

Runs the main install workflow: it installs the selected packages, sets up the default site, language and pages, configures a theme, creates or picks the administrator, generates sitemaps when the sitemap package is installed, removes Laravel's stock welcome route when a frontend is installed, builds the frontend and clears caches.

```bash
php artisan capell:install
php artisan capell:install --demo --url=https://example.test --admin-email=admin@example.com
php artisan capell:install --packages=capell-app/blog,capell-app/navigation
php artisan capell:install --site-type=blog --admin-email=you@example.com --no-interaction
```

For a non-interactive local or CI install of every Composer-installed Capell package:

```bash
php artisan capell:install \
  --no-interaction \
  --url="${APP_URL}" \
  --admin-email=admin@example.com \
  --packages=all
```

`--admin-email` uses an existing account with that address as it is, or creates one with a generated password. The install then ends with a one-time sign-in link; run `php artisan capell:user <email>` for a fresh one.

| Option           | Use it for                                                                         |
| ---------------- | ---------------------------------------------------------------------------------- |
| `--site-type=`   | Site type to start from: its packages and theme; add `--demo` for sample content   |
| `--packages=`    | Comma-separated package names, or `all` for every catalogue-visible Capell package |
| `--theme=`       | Theme key to activate, or `none`                                                   |
| `--site-name=`   | Name of the site (defaults to `APP_NAME`)                                          |
| `--url=`         | Site address, defaulting to `APP_URL`; `APP_URL` is updated when it differs        |
| `--admin-email=` | Administrator account: an existing account is used as it is, a new one gets a link |
| `--demo`         | Add sample content: one site in the application language                           |
| `--force`        | Delete all tables and data, then install, without asking; refused in production    |
| `--plan`         | Print the install plan and exit without changing anything                          |

A licensed package installs only with a receipt the Marketplace signed for this installation and domain. A new database has none stored yet, so set `CAPELL_MARKETPLACE_RECEIPTS` to the path of the receipt bundle the Marketplace wrote for this installation, for example `CAPELL_MARKETPLACE_RECEIPTS=/path/to/bundle.json php artisan capell:install`. `capell:extension-install` reads it too. Each receipt is checked when its package installs; receipts for packages you are not installing are ignored, and a bundle for another installation stops the install before anything changes.

The install runs unattended with `--no-interaction` or when `APP_ENV` is `production`. Without `--force`, an unattended install on an application where Capell is already installed stops without changing anything.

Steps that are not install options:

- Application seeders: run `php artisan db:seed --force` after the install.
- Site specs: run `php artisan capell:site-spec-import <path> --overwrite-shared` after the install (the install has already created the default language and theme, which the spec may change), adding `--site=<id> --publish` to apply a spec to an existing site and publish it. What somebody changed on the site stays unless you add `--overwrite-edited`.
- Developer tooling: run `composer require --dev laravel/boost capell-app/agent-bridge`, then `php artisan boost:install`.
- Table prefixes and aliases: set them in the `capell.database` configuration before installing.

Every successful install ends with an install handoff headed `Installation complete`. It records the selected packages, migration/setup/doctor outcomes, safe Admin and public URLs, the first-page state, warnings, a short `What next` list of install-shaped tips (also exported as `tips` in the JSON), and one next action. The same redacted contract is always written as JSON to `storage/app/capell/install-handoff.json` for CI and clean-consumer release checks. The file never requires an account connection or telemetry identity submission.

### `capell:upgrade`

Runs the host upgrade flow: migration phase, registered upgrade steps, cache cleanup, and upgrade ledger checks.

```bash
php artisan capell:upgrade
php artisan capell:upgrade --dry-run
php artisan capell:upgrade --only-steps --force-step=2026_05_01_example
```

| Option              | Use it for                                                      |
| ------------------- | --------------------------------------------------------------- |
| `--dry-run`         | Show the plan without making changes                            |
| `--force`           | Skip interactive confirmations                                  |
| `--force-downgrade` | Continue when Composer reports an older version than the ledger |
| `--no-clear-cache`  | Skip cache clearing after upgrade                               |
| `--caches=`         | Comma-separated cache list: `all`, `page`, `config`, `views`    |
| `--skip-migrations` | Skip migration publishing and running                           |
| `--skip-steps`      | Skip registered upgrade steps                                   |
| `--only-migrations` | Run only the migration phase                                    |
| `--only-steps`      | Run only registered upgrade steps                               |
| `--free-lock=`      | Let go of the lock of an upgrade that was stopped elsewhere     |
| `--force-step=*`    | Re-run a specific step ID                                       |

### `capell:rollback`

Rolls back a recorded upgrade step.

```bash
php artisan capell:rollback --step=2026_05_01_example --dry-run
php artisan capell:rollback --step=2026_05_01_example --force
```

Use `--dry-run` before a real rollback. Use `--force` only when the impact is already understood.

A `--force --demo` install with no other options creates the administrator `admin@example.test` with a generated password and ends with a one-time sign-in link, so no known credential exists.

## Backup And Recovery

### `capell:backup:create`

Creates a manifest-backed database and configured-media snapshot on the private
backup disk. Use `--database-only` to omit media.

```bash
php artisan capell:backup:create
php artisan capell:backup:create --database-only
```

### `capell:backup:health`

Checks configuration, freshness, minimum retention, manifests, artifact sizes,
and SHA-256 checksums. `--json` provides monitoring output; degraded health
returns a non-zero exit code.

```bash
php artisan capell:backup:health
php artisan capell:backup:health --json
```

### `capell:backup:prune`

Lists completed snapshots beyond configured retention. The default is a dry
run; `--force` applies deletion beneath the configured backup prefix.

```bash
php artisan capell:backup:prune
php artisan capell:backup:prune --force
```

### `capell:backup:restore`

Restores a manifest-backed snapshot into a new scratch database and optional
non-live media target, then runs doctor verification against the restored
database. Live database/media targets and occupied media prefixes are rejected.

```bash
php artisan capell:backup:restore SNAPSHOT_ID capell_restore_drill \
  --media-disk=restore-scratch \
  --media-prefix=drills/current
```

See the [backup and restore runbook](../operations/backups.md) for configuration,
scheduling, retention, restore drills, and the deliberate no-in-place boundary.

## Extension Lifecycle

### `capell:make:theme` (`capell:make-theme` is a deprecated alias)

Creates a Capell theme package and sets it up in the same run: it adds the package
with Composer, installs it, makes it the live theme of the default site, builds
its assets and runs `capell:theme:doctor`. The first failed step stops the run and
lists the commands still to do. Use `--local` for app-owned client themes that
should register runtime views during fresh installs before package install state
exists.

```bash
php artisan capell:make:theme equidynamics \
  --package=app/equidynamics-theme \
  --name=Equidynamics \
  --local
```

| Option            | Use it for                                                         |
| ----------------- | ------------------------------------------------------------------ |
| `theme`           | Stable theme key                                                   |
| `--package=`      | Composer package name                                              |
| `--name=`         | Human-readable theme name                                          |
| `--path=`         | Parent directory for the package, defaulting to `packages`         |
| `--extends=`      | Parent theme key, defaulting to `default`                          |
| `--local`         | Generate local runtime registration without installed-state gating |
| `--scaffold-only` | Create the files and print the setup commands without running them |

### `capell:theme:doctor`

Runs theme-specific diagnostics for a local or installed theme package.

```bash
php artisan capell:theme:doctor equidynamics --path=packages/equidynamics-theme
php artisan capell:theme:doctor equidynamics --json
```

| Option    | Use it for                                           |
| --------- | ---------------------------------------------------- |
| `theme`   | Theme key to inspect                                 |
| `--path=` | Theme package path, defaulting to `packages/{theme}` |
| `--json`  | Machine-readable diagnostic report                   |

### `capell:extension-install`

Runs install workflows for extension packages that are already present in Composer, then the setup each one declares, such as Blog's article type and pages. The setup runs once, for an extension that is new to the site. If it does not finish, the command says so and exits non-zero, Site Health names the extension (`core.extension-setup`), and running the same command again finishes it. An extension that was removed earlier and left its content keeps that content as it is; to run its setup on purpose, add `--include-installed --setup`. That can change pages, layouts and menus.

```bash
php artisan capell:extension-install
php artisan capell:extension-install capell-app/blog --url=https://example.test --languages=en --sites=Main
php artisan capell:extension-install --all --dry-run
```

| Option                | Use it for                                                                       |
| --------------------- | -------------------------------------------------------------------------------- |
| `extension`           | Package name to install; omit to choose interactively                            |
| `--all`               | Install every extension not already marked installed                             |
| `--include-installed` | Re-run install workflow for an installed extension                               |
| `--setup`             | Run the setup also for an extension that was here before                         |
| `--dry-run`           | Show the install plan without running commands                                   |
| `--url=`              | Forward a site URL to packages that declare a URL install param                  |
| `--languages=*`       | Forward language values to packages that declare language params                 |
| `--sites=*`           | Forward site values to packages that declare site params                         |
| `--user=`             | Forward a user value to packages that declare a user param                       |
| `--assets=*`          | Forward asset values to packages that declare asset params                       |
| `--param=*`           | Forward dynamic params as `name=value`, `--name=value`, or package-scoped values |

### `capell:extension-uninstall`

Uninstalls extension packages that are already installed in Capell.

```bash
php artisan capell:extension-uninstall
php artisan capell:extension-uninstall capell-app/blog
php artisan capell:extension-uninstall capell-app/blog --delete-data
php artisan capell:extension-uninstall capell-app/blog --delete-package
```

| Option             | Use it for                                                               |
| ------------------ | ------------------------------------------------------------------------ |
| `extension`        | Package name to uninstall; omit to choose interactively                  |
| `--all`            | Uninstall every installed extension                                      |
| `--delete-data`    | Run the extension's optional data deletion hook during uninstall         |
| `--delete-package` | Delete extension data, then remove the Composer package                  |
| `--dry-run`        | Show the uninstall plan without running lifecycle or Composer operations |

### `capell:extensions:repair-composer-drift`

Repairs extension records where Capell and Composer disagree. The Extensions dashboard only reports this drift; it does not run Composer during a page request.

```bash
php artisan capell:extensions:repair-composer-drift vendor/example
php artisan capell:extensions:repair-composer-drift --all
php artisan capell:extensions:repair-composer-drift --all --force
```

| Option    | Use it for                                                                                         |
| --------- | -------------------------------------------------------------------------------------------------- |
| `package` | Repair one Composer-actionable drift record. This explicit repair ignores the all-package gate.    |
| `--all`   | Repair all Composer-actionable drift records when `CAPELL_EXTENSIONS_COMPOSER_DRIFT_AUTO_FIX=true` |
| `--force` | Allow `--all` repair even when `CAPELL_EXTENSIONS_COMPOSER_DRIFT_AUTO_FIX=false`                   |

The command stores the latest repair attempt in `capell_extensions.metadata` using:

| Metadata key                              | Meaning                                      |
| ----------------------------------------- | -------------------------------------------- |
| `composer_drift_last_detected_reason`     | Last drift reason detected for the extension |
| `composer_drift_last_repair_attempted_at` | Timestamp of the latest repair attempt       |
| `composer_drift_last_repair_status`       | `success`, `failed`, or `skipped`            |
| `composer_drift_last_repair_message`      | Operator-facing result or failure message    |

Composer repair is only safe for records where the registry manifest exists and Composer availability or version state is wrong. A stale database record with no current registry manifest, or an extension marked disabled/failed while Composer is present, should be reviewed manually instead of blindly requiring the package.

### `marketplace:qa:extensions-lifecycle`

Runs local Marketplace lifecycle QA for catalogue extensions. Use `--dry-run` first to confirm scope before running installs.

```bash
php artisan marketplace:qa:extensions-lifecycle --dry-run
php artisan marketplace:qa:extensions-lifecycle --dry-run --json
php artisan marketplace:qa:extensions-lifecycle --only=vendor/package
php artisan marketplace:qa:extensions-lifecycle --only=vendor/package --update-from=1.0.0
php artisan marketplace:qa:extensions-lifecycle --skip-delete --stop-on-failure
```

| Option              | Use it for                                                           |
| ------------------- | -------------------------------------------------------------------- |
| `--json`            | Emit a compact JSON report for CI/local automation                   |
| `--only=`           | Limit the run to one Composer package                                |
| `--update-from=`    | Install this exact version, then queue its update; requires `--only` |
| `--skip-delete`     | Uninstall packages without deleting extension-owned data             |
| `--stop-on-failure` | Stop after the first failed install, uninstall, or delete operation  |
| `--dry-run`         | Resolve catalogue records and print the plan without changing state  |

The report includes extension name, Composer package, install result, optional update result, uninstall result, delete result, and failure reason. Non-dry runs queue and execute the Marketplace install attempt locally, then uninstall the installed package and delete extension-owned data unless `--skip-delete` is set. Passing `--update-from` installs that exact earlier version and runs the normal queued update before uninstalling it.

### `capell:extension-files`

Puts the public files of every active extension, and the files of the admin, in place. Capell runs it by itself after an extension is installed, turned on or updated, so you need it only when Capell or Site Health tells you to, or when a deployment builds `public` afresh.

```bash
php artisan capell:extension-files
```

It copies only files that are missing or differ from the package's own, and reports a failure with the name of the extension. `--list` copies nothing; Site Health uses it to learn which files are needed.

### `capell:extension-audit`

Validates a package directory, `capell.json`, or package directory collection against Capell extension contracts.

```bash
php artisan capell:extension-audit packages/example
php artisan capell:extension-audit packages/example/capell.json
```

### `capell:package:lint`

Checks manifest validity, package naming, version syntax, referenced assets,
theme CSS registration, and the shared extension-audit contract. Errors return
a failing exit code.

```bash
php artisan capell:package:lint packages/example
php artisan capell:package:lint packages
```

### `capell:extension-playground`

Inspects an extension package or manifest without installing it.

```bash
php artisan capell:extension-playground capell-app/blog --path=packages
```

### `capell:make:extension` (`capell:make-extension` is a deprecated alias)

Scaffolds a local Capell package and manifest. In interactive mode, the command asks for any missing package name, profile, target directory, and display name. In non-interactive scripts, pass `package`, `--profile`, and `--path`.

```bash
php artisan capell:make:extension
php artisan capell:make:extension vendor/example --profile=minimal --path=packages --name="Example Extension"
php artisan capell:make:extension vendor/example-tools --profile=full --path=packages --premium
```

## Developer Makers

### `capell:make`

Lists or runs makers registered in `MakerRegistry`.

```bash
php artisan capell:make --dry-run
php artisan capell:make core.action --name=PublishPage --dry-run
```

| Option       | Use it for                                              |
| ------------ | ------------------------------------------------------- |
| `maker`      | Registered maker key                                    |
| `--name=`    | Primary generated name                                  |
| `--type=`    | Optional type, schema, or component type                |
| `--source=`  | Optional source schema/component key                    |
| `--livewire` | Generate Livewire files when the maker supports it      |
| `--database` | Allow database writes when the environment permits them |
| `--dry-run`  | Preview without writing                                 |
| `--force`    | Overwrite existing files after warning                  |

### `capell:make:page-type` and `capell:make:layout`

Create a page type (a page blueprint editors choose when they add a page) or a layout, as database records. Both refuse a key that already exists, and `--dry-run` shows the record without writing. Database writes follow `capell.diagnostics.database_writes`, which allows them only in local, development and testing environments by default.

```bash
php artisan capell:make:page-type service-page --name="Service page"
php artisan capell:make:layout two-column --name="Two column" --from=default
```

`--from` copies the containers of an existing layout, so the new layout has the same areas to place widgets in. The same makers run through `capell:make core.page-type --name="Service page" --database` and `capell:make core.layout --name="Two column" --source=default --database`.

### `capell:theme:activate`

Makes a theme the live theme for sites. It creates the theme record when the theme package is installed but has no record yet.

```bash
php artisan capell:theme:activate aurora
php artisan capell:theme:activate aurora --site=2 --site=3
php artisan capell:theme:activate aurora --all-sites --default
php artisan capell:theme:activate aurora --default-site
```

With one site, `--site` is optional. With more than one, pass `--site` for each site, `--default-site` to switch only the default site, or `--all-sites`; use one of the three, not several. `--default` also makes it the theme new sites start with.

### `capell:settings:get` and `capell:settings:set`

Read and change registered Capell settings from the command line.

```bash
php artisan capell:settings:get
php artisan capell:settings:get core --json
php artisan capell:settings:set core.allow_relative_image_urls false
```

`set` converts the value to the setting's declared type and refuses a value of the wrong type. Encrypted settings are shown as `(hidden)`.

### Legacy maker wrappers

These commands still exist for scripts and muscle memory:

```bash
php artisan capell:make:action CreatePage --data
php artisan capell:make:data PageAuthoringInput
php artisan capell:make:extender HeroFields AfterTitle
php artisan capell:make:schema LandingPage
php artisan capell:make:blueprint LandingPage
```

`capell:make:blueprint` creates a model class that can carry blueprints. To give editors a new kind of page, use `capell:make:page-type` instead.

Prefer `capell:make` for new docs and examples because it shows registered makers and supports dry runs.

## Package Cache And Published Files

### Package cache

```bash
php artisan capell:package-cache
php artisan capell:package-cache:clear
```

Use these after changing installed package metadata, manifests, or local Composer path repositories.
The build command also writes role-aware Laravel provider manifests below
`bootstrap/cache/capell-runtime`. See [Runtime roles](../operations/runtime-roles.md)
before deploying separate public and authoring processes.

### Components

```bash
php artisan capell:publish-components
php artisan capell:cache-components
php artisan capell:clear-components-cache
```

Publishing components is an override path. Prefer package extension points when you only need to add behaviour.

### Migrations

```bash
php artisan capell:publish-migrations
php artisan capell:publish-migrations --type=settings
php artisan capell:publish-migrations --items=create_sites_table --path=database/migrations
php artisan capell:delete-migrations --all
php artisan capell:delete-migrations vendor/example
```

Use package install commands for normal installs. Reach for direct migration publishing when building packages or debugging install flow.
`capell:delete-migrations` removes published schema migration files whose basenames match registered package `database/migrations` directories. Extension uninstall runs the same cleanup for the selected extension automatically.

### capell:tables:adopt

```bash
php artisan capell:tables:adopt languages --confirm
```

Records the creating migration of a Capell table whose `migrations` row was lost, but only when every column of the table exists with the same type, nullability and primary-key membership. The expected shape is built on a scratch SQLite database from the create migration plus every recorded migration that changes the table; a migration that cannot run on SQLite makes the command refuse and name it. Without `--confirm` it reports what it would record. A table that does not match is refused: that is another application's table, so use `capell.database.table_prefix` or `capell.database.table_aliases.<table>` instead. Upgrades never adopt a table on their own: they stop and name this command whenever a table exists without its creating migration recorded.

## Admin Commands

### `capell:admin-install`

Installs Admin package requirements and can integrate Capell into a Filament panel.

```bash
php artisan capell:admin-install --admin-panel-changes=auto --panel=admin
php artisan capell:admin-install --admin-panel-changes=manual
```

### `capell:admin-setup`

Runs admin setup and Filament panel integration.

```bash
php artisan capell:admin-setup --panel=admin --configurators=auto
php artisan capell:admin-setup --integration-only --preview
```

Common options:

- `--url=`, `--user=`, `--languages=`, `--sites=`, and `--theme=` seed initial admin context.
- `--integration-only` edits the panel without running the wider setup.
- `--skip-panel-integration` leaves the Filament panel untouched.
- `--configurators=auto` discovers configurators automatically.
- `--no-colors`, `--no-widgets`, and `--no-navigation` skip those panel changes.
- `--skip-permission-sync` skips the permission sync that normally follows admin install.
- `--preview` shows proposed file changes without writing.
- `--force` skips confirmation prompts.

See [Admin setup](../admin/setup.md) for the panel integration flow.

### Admin cache and publishing

```bash
php artisan capell:admin-clear-cache
php artisan capell:admin-cache-widgets
php artisan capell:admin-clear-widgets-cache
php artisan capell:admin-cache-configurators
php artisan capell:admin-clear-configurators-cache
php artisan capell:admin-publish-resources --type=page --force
php artisan capell:admin-publish-resources --resource=PageResource
```

| Option        | Use it for                                        |
| ------------- | ------------------------------------------------- |
| `--type=`     | Only publish resources of the given type          |
| `--resource=` | Only publish one resource, by label or class name |
| `--force`     | Overwrite resource files that already exist       |

`capell:admin-publish-resources` is an advanced escape hatch. Most package work should use resources, extenders, configurators, bridges, and settings schemas instead of publishing host resources.

### Upgrade summary email

```bash
php artisan capell:admin-upgrade-summary-email
```

Upgrade summary email recipients come from `CAPELL_UPDATE_NOTIFICATION_EMAILS`. To upgrade Admin, run `php artisan capell:upgrade`: it refreshes Admin permissions and cached components on every upgrade.

### `capell:admin-sync-permissions`

Re-synchronises Capell's admin permissions with the roles defined in configuration. Run it when an upgrade reports missing permissions. Installing an extension with `capell:extension-install`, the Extensions page or the Marketplace already runs the `extension` mode, so its screens open straight away for the super admin, and for the Authors, Editors and Administrators the extension declares them for. Only the extensions just added give anything, and only permissions the site did not hold before, so adding one again gives nothing back. Your own roles never change, and an extension cannot give a default role one of Capell's own permissions. The output and the notification say who can now use the extension.

```bash
php artisan capell:admin-sync-permissions
php artisan capell:admin-sync-permissions --mode=upgrade
php artisan capell:admin-sync-permissions --mode=extension --added=vendor/package:1766534400
```

| Option     | Use it for                                                                                                                                                                                                                                  |
| ---------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `--mode=`  | `install` (default) for a first sync, `upgrade` when reconciling an existing install, `extension` to create missing permission records, grant them to the super admin and give the default roles what the added extensions declare for them |
| `--added=` | With `--mode=extension`: an extension just added and the Unix time its install began, as `package:time`. Repeatable. Without it no default role changes                                                                                     |
| `--json`   | With `--mode=extension`: also print who gained access as one line of JSON                                                                                                                                                                   |

## Deployment And Maintenance

### `capell:doctor`

Runs Capell's health checks and reports what is wrong with an installation. This is the first command to run when something is broken, and the last one to run after a deploy.

```bash
php artisan capell:doctor
php artisan capell:doctor --json
php artisan capell:doctor --warnings
```

| Option                      | Use it for                                                                                                                                 |
| --------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------ |
| `--json`                    | Machine-readable report for monitoring or CI                                                                                               |
| `--warnings`                | List only the checks that reported warnings (ignored by `--json`, which always carries every check)                                        |
| `--install-summary`         | The installer-focused summary, including package-owned checks                                                                              |
| `--skip-package-doctors`    | Skip package-owned doctor commands when building the install summary                                                                       |
| `--connection=`             | Verify against an existing database connection instead of the default                                                                      |
| `--database=`               | Override that connection's database name or path for isolated verification                                                                 |
| `--repair-page-url-domains` | **Writes data.** Creates or restores a site domain at a free address for each site and language whose page URLs have none, before checking |

A check ends in one of three outcomes. A passed check is clean. A warning is a problem the site can run with, such as a missing optional binary or an extension manifest that does not meet the v3 contract. A failure is a problem that stops the site working. The summary shows how many checks reported warnings and the exact command to list them.

Failures exit non-zero. Warnings alone exit `0`, so a warning never blocks a deploy or an install. The JSON report carries the same information: each check has an `outcome` (`passed`, `warning` or `failed`) and the report has a `warning_count`.

Every option except `--repair-page-url-domains` is read-only. That one repairs records before reporting, so run the command without it first and read the result before letting it change anything.

Checks cover required tables, the morph map, storage writability, seed data, config files, manifest contracts, installed packages, Vite inputs, generated Tailwind CSS, admin access, the homepage route, the default theme and layout, page URL site domains, whether every page is under its own parent, runtime tooling, database backup binaries, whether the cache store can be shared between nodes, the hosting platform, and the queue worker.

These relate directly to hosting:

| Check                           | Fails when                                                                                                                                                                                                                                                                    |
| ------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `core.runtime.tooling`          | `proc_open` is disabled, or `composer`/`npm` are missing — extension installs, package setup, backups, and asset rebuilds depend on them                                                                                                                                      |
| `core.backup.database-binaries` | Backups are enabled but `mysqldump`/`pg_dump` cannot be found for the active connection                                                                                                                                                                                       |
| `core.cache.shared-store`       | The cache store is `file`, `array`, or `null` — fine on one server, unsafe behind a load balancer                                                                                                                                                                             |
| `core.hosting.platform`         | Reports the detected platform and release-root mode; warns on a `mutable` release root on Laravel Cloud, `QUEUE_CONNECTION=sync` in production, or no scheduler heartbeat in the last 15 minutes in production                                                                |
| `core.queue.worker`             | In production, no worker has taken Capell's heartbeat job from a monitored queue in the last 15 minutes while the scheduler is running, or, on the `database` driver, a job has waited more than 15 minutes. Also warns when a worker is within 32 MB of its `--memory` limit |
| `core.uploads.limit`            | PHP takes uploads of less than 8 MB, so an ordinary photo from a phone is refused                                                                                                                                                                                             |
| `core.php.command-memory`       | Commands may use less than 256 MB without OPcache, or less than 128 MB with it. Listed only when it warns; see [PHP memory](../operations/marketplace-hosting.md#php-memory)                                                                                                  |

`core.cache.shared-store` is a warning by design: single-node installs on the file driver are fully supported. See [web server configuration](../operations/web-server.md#multiple-nodes). `core.uploads.limit` and `core.php.command-memory` are warnings too. The first reads the PHP that runs the command, and the website can have a `php.ini` of its own. `core.hosting.platform` and `core.queue.worker` are also warnings, because each hazard stops background work rather than page rendering. The scheduler sends the queue heartbeat jobs every five minutes to each queue in `CAPELL_HEALTH_QUEUES` (comma-separated, `queue` or `connection:queue`; empty means the default connection's queue), so a stopped scheduler is reported by `core.hosting.platform` alone. See [Deploy on Laravel Cloud](../operations/deploy-on-laravel-cloud.md).

### `capell:repair-page-tree`

Puts every page back under its own parent when the page tree is wrong. `capell:doctor` reports that as `core.pages.tree`.

```bash
php artisan capell:repair-page-tree --check
php artisan capell:repair-page-tree
```

`--check` changes nothing and exits non-zero when there is something to repair. Without it, the command **writes data**: it works out each page's place again from its parent, in one transaction. No address, status, date or parent changes. Pages whose parent is missing, or on another site, are listed for you to correct.

### `capell:agent:doctor`

Orients an AI agent (or a person new to the site) in one call. It reports the
installed Capell packages, registered themes and whether each has a theme record,
page types, widgets and blocks that packages contributed, every maker with the
command that previews it, and whether Agent Bridge and `laravel/mcp` are ready.
When MCP is not ready, `mcp.nextStep` holds the command to run.

```bash
php artisan capell:agent:doctor
php artisan capell:agent:doctor --json
```

The JSON report carries `"capell-agent-doctor": 2` so a script can check the
format before reading it. A theme's `installed` is `true` or `false`, or `null`
when the theme records could not be read. Then `diagnostics` holds an entry with
the id `themes.records-unreadable` that names the database connection and its
SQLSTATE code, never the driver's message. Version 1 reported every theme as not
installed in that case. A non-core package's `installed` follows the same rule:
`null` when the extension records that decide it could not be read, with a
`packages.records-unreadable` diagnostic. Core packages do not depend on those
records and keep their answer.

### `capell:health`

Runs read-only operational checks with deterministic grouped output and a non-zero exit code for warnings, failures, exceptions, or timeouts. Use `--json` for monitoring and scheduled execution. Each check runs in an isolated subprocess, so a timed-out check cannot prevent later checks from reporting.

```bash
php artisan capell:health
php artisan capell:health --json
```

Core includes `core.disk-capacity`. Configure its storage path, minimum free bytes, and timeout with `CAPELL_HEALTH_DISK_PATH`, `CAPELL_HEALTH_MINIMUM_FREE_BYTES`, and `CAPELL_HEALTH_DISK_TIMEOUT_SECONDS`. The default minimum is 1 GiB.

Core also includes `core.package-cache`, which fails when the Capell package cache no longer matches `vendor/composer/installed.json` or the automatic rebuild after `composer install` failed. It is critical in production and a warning elsewhere, where Capell rediscovers packages Composer changed. `capell:doctor` reports the same finding as `core.packages.cache-fresh`, and in production Laravel's `/up` route answers 500 until `php artisan capell:package-cache` rebuilds the cache.

Packages add checks by implementing `Capell\Core\Contracts\Health\HealthCheck` and tagging the service with `HealthCheck::TAG`. IDs and categories must be stable lowercase identifiers. Summaries and remediation are sanitized before output; sensitive diagnostic detail belongs in protected application logs.

Laravel owns dispatch policy. Applications may schedule `capell:health --json`; Core does not register a schedule or choose alert destinations.

### `capell:runtime-refresh`

The single command to run after deploying new code. It refreshes Capell's deployment caches, warms critical pages, and verifies the result, exiting non-zero if any stage fails — so a bad deploy fails the pipeline instead of surfacing as a broken site.

```bash
php artisan capell:runtime-refresh
```

It runs six stages in order, reporting each as passed, failed, or skipped:

| Stage    | What it does                                                                        |
| -------- | ----------------------------------------------------------------------------------- |
| Packages | Rebuilds the Capell package cache (`capell:package-cache`)                          |
| Views    | Clears compiled Blade views (`view:clear`)                                          |
| Config   | Refreshes the Laravel configuration cache                                           |
| Routes   | Refreshes the Laravel route cache                                                   |
| Warm     | Requests critical runtime pages so the first visitor does not pay for a cold render |
| Doctor   | Runs Capell Doctor and fails the command on a failing check                         |

A stage that throws is caught and recorded as failed rather than aborting the run, so one command reports every problem at once. Prefer this over calling the individual cache commands yourself.

On multi-server hosting, run it on every node — the caches it rebuilds are node-local.

### `capell:audit-media-uploads`

Reports media files stored before uploads were restricted that Capell would refuse today: a type a browser runs as a page (HTML, XML, script), or an SVG that is not a plain drawing. Those files are still served from your site's address. The command exits with a failure when it finds any, so you can run it before a launch or from a monitor.

```bash
php artisan capell:audit-media-uploads
php artisan capell:audit-media-uploads --quarantine
```

| Option         | Use it for                                                                                                       |
| -------------- | ---------------------------------------------------------------------------------------------------------------- |
| `--quarantine` | Move each refused file to `capell-media-quarantine` on the private `local` disk and soft-delete its media record |

Run it without options first and review the list. Quarantine destroys nothing: the file is kept privately and the media record can be restored after you replace its file.

### `capell:media:repair-video-links`

Corrects linked video media items that were saved as YouTube videos even though their link points at a video file. Those items showed the file type `video/youtube`, a `.youtube` file name and a size of 0 B in the media library. The command rewrites the file type, file name and size from the video's link, and fills in the size when the file is in your public directory. The link itself is not changed, so public pages play the video exactly as before.

```bash
php artisan capell:media:repair-video-links
php artisan capell:media:repair-video-links --apply
```

| Option    | Use it for                                   |
| --------- | -------------------------------------------- |
| `--apply` | Save the corrections instead of listing them |

Without `--apply` it only lists what it would change. With `--apply` it writes only the file type, file name and size columns, and logs each corrected item at info level with its old and new values. Running it again after `--apply` changes nothing.

### `capell:purge-soft-deleted-media`

Force-deletes media that has been soft-deleted for longer than the retention window, reclaiming disk space. A file stays while something still needs it: content or a property points at it, its address is in stored text, or the page or layout it belongs to was already in the bin when the file was moved to the trash.

The command reads every text and JSON column of every content table that Capell or a package registers, or that a package lists under `database.requiredTables` in its `capell.json`. Your package's content is covered once it does either. Tokens, and Capell's own logs, event stores and visitor counts, are left out. If a table cannot be read, the error is reported, the command names the table and no file is deleted that night. A value that cannot be decrypted is read as it is stored, so a link inside it is not seen.

```bash
php artisan capell:purge-soft-deleted-media --pretend
php artisan capell:purge-soft-deleted-media --days=30
```

| Option      | Use it for                                            |
| ----------- | ----------------------------------------------------- |
| `--days=`   | Retention window in days; defaults to `30`            |
| `--pretend` | Report what would be purged without deleting anything |

Capell already schedules this daily at 03:00 with `withoutOverlapping()` and `onOneServer()`, so you do not need to register it yourself — you only need Laravel's scheduler running. Use `--pretend` first if you want to see the effect before trusting the schedule.

### `capell:marketplace:doctor`

Checks the health of queued Marketplace operations. Reach for this first when an extension install is stuck at "queued" in the admin UI — the usual cause is a worker that is not consuming the `capell-marketplace` queue.

```bash
php artisan capell:marketplace:doctor
php artisan capell:marketplace:doctor --json --stale-after=15
```

| Option           | Use it for                                                                               |
| ---------------- | ---------------------------------------------------------------------------------------- |
| `--json`         | Machine-readable output for monitoring                                                   |
| `--stale-after=` | Minutes without a heartbeat before an active operation counts as stuck; defaults to `15` |

## Frontend Commands

```bash
php artisan capell:frontend-install
php artisan capell:frontend-install --dev
php artisan capell:frontend-after-install
php artisan capell:frontend-after-install --dev
php artisan capell:frontend-upgrade
```

`--dev` runs the Vite development build path instead of the production build where supported.

### `capell:generate-html`

Renders published frontend pages to static HTML files plus a `manifest.json`, for export — uploading to a CDN or object store, diffing rendered output between deploys, or archiving a site.

This is **not** the visitor-facing page cache. Artifacts are written to
`storage/framework/capell-static-artifacts` (override with
`CAPELL_FRONTEND_STATIC_ARTIFACTS_PATH`), and nothing in Capell serves them back to
visitors — they are output for you to consume. The HTML cache that visitors hit is a
separate subsystem owned by `capell-app/html-cache`.

```bash
php artisan capell:generate-html
php artisan capell:generate-html --site=1
php artisan capell:generate-html --url=/ --url=/about
php artisan capell:generate-html --check
```

| Option    | Use it for                                            |
| --------- | ----------------------------------------------------- |
| `--site=` | Limit generation to one site ID                       |
| `--url=`  | Limit generation to specific public URLs; repeatable  |
| `--check` | Check the export's Livewire version without rendering |

Completed manifests record `livewire_version`. After a Livewire version change,
`capell:frontend-upgrade` clears the stale export's version stamp, withdraws its HTML
and continues with a warning. Run `capell:generate-html` without site or URL filters
from the new current release after switching. That complete regeneration replaces
the version stamp and removes obsolete HTML from the stale export directory,
including foreign `.html` files Capell did not generate. Keep the export root
dedicated to this output; non-HTML assets are kept. `--check` and filtered generation
fail until a successful complete regeneration certifies the export. Legacy exports
without a version stamp or manifest also need a complete regeneration.

Use `--check` as a required step before publishing exports. Replace the complete
export at its external host after regeneration, including removal of obsolete
HTML. Capell cannot withdraw copies already uploaded to a CDN or object store.

On multi-server hosting the artifacts land on whichever node ran the command. See [Web server configuration](../operations/web-server.md).

### `capell:generate-error-pages`

Generates the static error page cache for every enabled site, so error responses can be served without booting a full render.

The installation and `capell:frontend-after-install --apply` do this as they end. Run it yourself after a first build with your own command, such as `npm run build`: until the styles exist, a new site has no stored error pages.

```bash
php artisan capell:generate-error-pages
```

## Demo Helpers

```bash
php artisan capell:faker --count=25 --packages --sites=Main --languages=en --force
php artisan capell:core-faker --count=10 --sites=Main --languages=en
```

These create local content for development and testing. Do not run them against production data.

## Optional-Package Commands

Commands such as static-site generation, sitemap generation, and package-specific demo commands are provided by optional packages in a consuming app. `capell:frontend-tailwind-assets` ships in `capell-app/frontend`. Keep those commands in the package README or package docs that own them.

| Command                     | Package                     |
| --------------------------- | --------------------------- |
| `capell:static-site`        | `capell-app/html-cache`     |
| `capell:xml-sitemap`        | `capell-app/site-discovery` |
| `capell:admin-demo`         | `capell-app/demo-kit`       |
| `capell:demo-kit-full-demo` | `capell-app/demo-kit`       |

`php artisan list capell` shows only the everyday commands. Hidden commands still run; confirm one with `php artisan help <command>`.

## Related guides

- [Install guide](../getting-started/install.md)
- [Configuration reference](configuration.md)
- [Admin setup](../admin/setup.md)
- [Creating Capell packages](../packages/README.md)
- [Approved packages](../packages/catalog.md)
