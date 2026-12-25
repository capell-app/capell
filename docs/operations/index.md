# Operations

Use this section if you deploy, upgrade, or respond to incidents on an installed Capell site.

The operations surface brings the pre-deployment checks together: Site Health reports on sites, languages, themes, migrations, queues, and public-output readiness. Where the optional optimiser is installed, administrators can see PageSpeed status alongside page operations. Upgrade runs retain durable records and state their rollback boundary, so an operator can distinguish a reversible application step from a database or infrastructure restore.

| I need to...                                          | Read                                                     |
| ----------------------------------------------------- | -------------------------------------------------------- |
| Check what Capell runs on                             | [Compatibility matrix](compatibility.md)                 |
| Check what must run and what to monitor in production | [Production checklist](production-checklist.md)          |
| Put a new install on a public domain                  | [Going live](going-live.md)                              |
| Deploy on Laravel Cloud                               | [Deploy on Laravel Cloud](deploy-on-laravel-cloud.md)    |
| Check whether the site is ready for traffic           | [Site Health](site-health.md)                            |
| Report operational failures consistently              | [Operational reporting](reporting.md)                    |
| Back up or restore data                               | [Backups and restore](backups.md)                        |
| Block public traffic during an incident               | [Lockdown](lockdown.md)                                  |
| Upgrade packages and plan rollback                    | [Upgrades](upgrading.md)                                 |
| Review security weaknesses                            | [Security weakness scans](security-weaknesses.md)        |
| Diagnose an installed site                            | [Troubleshooting](troubleshooting.md)                    |
| Debug Marketplace connection or installs              | [Debugging Marketplace](debugging-marketplace.md)        |
| Prepare a host for Marketplace operations             | [Marketplace hosting](marketplace-hosting.md)            |
| Plan a reversible migration away                      | [Export and exit plan](export-and-exit.md)               |
| Check which extension APIs are stable                 | [Extension stability](../packages/stability.md)          |
| Configure nginx/Apache or scale to >1 node            | [Web server configuration](web-server.md)                |
| Make public and dynamic requests faster               | [Making Capell fast](making-capell-fast.md)              |
| Size PHP-FPM and read `pm.max_children` warnings      | [Sizing PHP-FPM](php-fpm-sizing.md)                      |
| Deploy, refresh caches, roll back, clear failed jobs  | [Deploys and cache refresh](deploy-and-cache-refresh.md) |
| Run Capell on Laravel Octane                          | [Octane](octane.md)                                      |
| Split public and authoring processes                  | [Runtime roles](runtime-roles.md)                        |
| See what a site sends to other servers                | [What a site sends by itself](outgoing-requests.md)      |

## First Checks

| Symptom                             | Check                                                                                                               |
| ----------------------------------- | ------------------------------------------------------------------------------------------------------------------- |
| Public pages are stale              | Cache state, queue worker, optional HTML Cache package, CDN purge.                                                  |
| Admin is missing pages/settings     | `php artisan optimize:clear`, permissions, package install state.                                                   |
| Install exhausts PHP memory         | Rerun `capell:install` and identify the unbounded step in its output.                                               |
| Jobs or scheduled work are idle     | Check the [queue worker](troubleshooting.md#queue-worker) and [scheduler](troubleshooting.md#scheduler) separately. |
| A page fails with "table not found" | Pending migrations: [Missing migrations](troubleshooting.md#missing-migrations).                                    |
| Pages lack their critical CSS       | Optional optimiser: [Failed critical CSS job](troubleshooting.md#failed-critical-css-job).                          |
| Install fails in CI                 | Missing non-interactive flags or private Composer credentials.                                                      |
| Marketplace cannot install          | Account connection, Marketplace URL, webhook URL, package compatibility.                                            |
| Public output looks unsafe          | Search response HTML for authoring markers, model IDs, signed admin URLs, selectors, package names.                 |

## Site Health

Site Health is the operator-facing read-only page for launch and post-deploy checks. It shows whether public traffic can be served safely before anyone edits content.

**Use it to check:**

- cache and static-output state
- public HTML safety
- server/runtime readiness
- optimiser/static generation readiness when optional packages are installed
- package and extension health signals

If Site Health reports a missing optional package table, check whether the package is installed and whether its migrations have run before treating it as a host bug.

Use the [Site Health runbook](site-health.md) for the full check list.

## Lockdown

Lockdown blocks public frontend traffic and most admin access during a suspected compromise or high-risk maintenance window. Break-glass admins can still access the admin surface.

**Use Lockdown when:**

- public content may be unsafe
- package state is inconsistent after a failed deploy
- you need to stop cached public pages while investigating

After enabling or disabling Lockdown, clear runtime caches and verify public routes from a signed-out browser. The [Lockdown runbook](lockdown.md) covers enable/disable commands, break-glass access, and verification steps.

## Upgrades

Check the [support window and LTS policy](support-policy.md) for the Foundation line, security coverage and upgrade commitments before planning maintenance.

Standard host upgrade flow:

```bash
php artisan down --retry=60
composer update 'capell-app/*' --with-all-dependencies
php artisan capell:upgrade --force
npm ci --no-audit --no-fund
php artisan capell:frontend-after-install --apply --no-interaction
php artisan up
php artisan capell:runtime-refresh --no-interaction
```

The [upgrade guide](upgrading.md#standard-flow) explains each step, what visitors see meanwhile and how to go back.

Core, Admin and Marketplace move together. Naming Core alone can leave every package at the version you have, without an error.

Before upgrading production, check:

- database, `.env`, and `storage/` backups exist
- queue workers can run
- optional package migrations are included
- `php artisan list capell` shows expected package commands
- Site Health is clean or known issues are documented

Rollback behaviour depends on the app deploy platform and database backup strategy. Capell can record upgrade state, but it cannot replace infrastructure-level rollback.

Use the [backup and restore runbook](backups.md) before production changes. Use the [upgrade runbook](upgrading.md) for durable run tracking, package compatibility, migrations, cache clearing, and post-upgrade checks. For a product-facing explanation of the feature, use [Durable Upgrade Operations](../platform/upgrade-operations.md).

## Backup Health And Recovery Drills

Capell Core can create database/media snapshots, verify freshness and artifact checksums, enforce retention, and restore only into isolated scratch targets.

```bash
php artisan capell:backup:create
php artisan capell:backup:health --json
php artisan capell:backup:prune
```

Alert on a non-zero health exit. Run `capell:backup:prune` without `--force` first, and schedule a scratch restore drill at least monthly. The [backup and restore runbook](backups.md) contains configuration, scheduling, restore, cleanup, and production-recovery boundaries.

Use the [export and exit plan](export-and-exit.md) to inventory portable data, create Migration Assistant packages, rehearse a move, and retain a safe rollback window when leaving Capell or moving between installations.

## Marketplace

Marketplace account linking establishes the site identity used for protected installs and update access.

Useful checks:

```bash
php artisan config:show capell-marketplace.marketplace.base_url
php artisan config:show capell-marketplace.marketplace.webhook_url
php artisan config:clear
```

The default Marketplace API URL is:

```env
CAPELL_MARKETPLACE_URL=https://capell.app/api/v1
```

Use the [Marketplace package overview](../../packages/marketplace/docs/overview.md) for account connection, heartbeat, cache, and install-authorisation details. Use [Marketplace hosting](marketplace-hosting.md) for capability tiers and remediation, and [Troubleshooting](troubleshooting.md) for copy-paste checks.

For deeper Marketplace incidents, use [Debugging Marketplace](debugging-marketplace.md).

## Common Fixes

[Troubleshooting](troubleshooting.md) holds the full, copy-paste fix for each of these. Match your symptom, then click through for the cause, commands, and what you should see afterwards.

| Symptom                                          | Fix                                                                                                                                     |
| ------------------------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------- |
| `/admin` returns 403 or login loops              | [403 or cannot log in](troubleshooting.md#admin-returns-403-or-will-not-let-you-log-in)                                                 |
| Dashboard loads but Capell resources are missing | [Pages or Settings are missing](troubleshooting.md#the-dashboard-loads-but-pages-or-settings-are-missing)                               |
| Published pages still show old content           | [Published pages still show old content](troubleshooting.md#published-pages-still-show-old-content)                                     |
| Frontend shows Laravel's welcome page            | [Laravel's default welcome page](troubleshooting.md#the-frontend-shows-laravels-default-welcome-page)                                   |
| Non-interactive install fails with `Required.`   | [`NonInteractiveValidationException: Required.`](troubleshooting.md#laravelpromptsexceptionsnoninteractivevalidationexception-required) |
| Composer cannot find Capell packages             | [`composer require` cannot find the package](troubleshooting.md#composer-require-capell-appcapell-cannot-find-the-package)              |
| PHP runs out of memory during install            | [Find the failing install step](troubleshooting.md#installation-logs)                                                                   |
| A queued install or task never starts            | [Configure and check the queue worker](troubleshooting.md#queue-worker)                                                                 |
| Scheduled tasks never run                        | [Configure Laravel's scheduler](troubleshooting.md#scheduler)                                                                           |
| The visible error is too generic                 | [Find the installation logs](troubleshooting.md#installation-logs)                                                                      |
| Vite cannot resolve package CSS imports          | [`Can't resolve 'swiper/...'` during `npm run build`](troubleshooting.md#cant-resolve-swiper-during-npm-run-build)                      |

For the full list of error strings and fixes, see [Troubleshooting](troubleshooting.md).
