# Production checklist: what must run and what to monitor

Use this page to set up a production host and its monitoring. Most Capell failures in production are not errors: a stopped queue worker or scheduler leaves pages that publish and never update, and nothing on the page says why. Tick each row below once, then connect each signal to your alerting.

## Must be running

| What                                                   | How to run it                                                                                                                                                                                                                                                                     | What breaks when it stops                                                                                                                       | Fix                                                                                                                       |
| ------------------------------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| Queue worker                                           | A persistent `queue:work` process under systemd or Supervisor, unless `QUEUE_CONNECTION` is `sync`. Run `queue:restart` on every deploy. Marketplace installs use their own queue, so give it a worker too.                                                                       | Publishing, HTML cache refresh, critical CSS and Marketplace installs stay queued for ever. No error is shown.                                  | [Queue worker](troubleshooting.md#queue-worker)                                                                           |
| Scheduler                                              | One crontab entry running `schedule:run` every minute for the application user.                                                                                                                                                                                                   | Scheduled publishing, backups, HTML cache stale processing and Core's scheduler heartbeat stop.                                                 | [Scheduler](troubleshooting.md#scheduler)                                                                                 |
| Package cache built in the release                     | `capell:runtime-refresh` in every deploy, after `composer install` and `capell:upgrade`. It rebuilds the package cache and caches, runs Doctor and restarts the workers.                                                                                                          | Production boots from the cache and never rediscovers packages: a new package is missing from the admin, and a removed one fails every request. | [Stale package cache](troubleshooting.md#a-package-is-missing-after-composer-install-or-every-page-fails-after-a-removal) |
| HTML cache stale processing (HTML Cache installed)     | The package schedules `capell:html-cache:process-stale` in every invalidation mode, the default instant mode included, so the scheduler must be running. Instant mode also uses the queue worker.                                                                                 | Published pages keep serving the old cached HTML.                                                                                               | [Old content after publishing](troubleshooting.md#published-pages-still-show-old-content)                                 |
| Critical CSS generation (Frontend Optimizer installed) | A queue worker on a host with Node and the package's Playwright Chromium, because `GenerateCriticalCssJob` opens each page in a browser. The default queue connection must use the database, Redis, SQS or Beanstalkd driver; on any other, `sync` included, the work is skipped. | Pages fall back to the full blocking stylesheet, and failed jobs collect in `failed_jobs`.                                                      | [Frontend Optimizer](https://docs.capell.app/packages/frontend-optimizer)                                                 |
| Backups                                                | `capell:backup:create` daily, then `capell:backup:health --json` after it, both on the scheduler.                                                                                                                                                                                 | No recent snapshot to restore from.                                                                                                             | [Backups and restore](backups.md)                                                                                         |

The full worker, Supervisor and crontab configuration is in [Going live](going-live.md#keep-the-queue-and-scheduler-running). The deploy order is in [Deploys and cache refresh](deploy-and-cache-refresh.md#deploy-sequence).

## Must be monitored

| What          | How to check                                                                                                                                                                                | How to alert                                                                                                                                                                     |
| ------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Capell Doctor | `php artisan capell:doctor --json`. It exits non-zero when a check fails. Warnings leave it passing; list them with `php artisan capell:doctor --warnings`.                                 | Run it on a schedule or from your monitoring agent and alert on a non-zero exit. Also alert on any warning you treat as urgent, such as the scheduler one below.                 |
| Scheduler     | Core records a scheduler heartbeat every five minutes. Doctor's `core.hosting.platform` check warns in production when the heartbeat is missing or older than 15 minutes.                   | Alert on that warning in the Doctor JSON. A stopped scheduler cannot report itself, so run the check from outside the scheduler (cron on another host or your monitoring agent). |
| Queue worker  | `php artisan queue:monitor` for the queues you run, and the age of the oldest waiting job.                                                                                                  | Alert when a queue grows or its oldest job is older than a few minutes.                                                                                                          |
| Failed jobs   | `php artisan queue:failed`, or the `failed_jobs` row count grouped by job class.                                                                                                            | Alert on new rows. Clear a row only after fixing its cause; see [Failed jobs](deploy-and-cache-refresh.md#failed-jobs).                                                          |
| Package cache | Doctor's `core.packages.cache-fresh` check (critical) and the Package cache row in Site Health. Laravel's `/up` answers 500 while the cache does not match the installed Composer packages. | Point an uptime monitor at `/up`; a 500 after a deploy means the package cache is stale.                                                                                         |
| Backups       | `php artisan capell:backup:health --json`. It exits non-zero when storage is unavailable, there is no completed snapshot, the newest is stale, retention is short, or a checksum is wrong.  | Alert on a non-zero exit.                                                                                                                                                        |
| Critical CSS  | `capell:frontend-optimizer:status --json` when Frontend Optimizer is installed.                                                                                                             | Alert on missing, stale or failed artifacts in the report.                                                                                                                       |
| Site Health   | The Site Health page in the admin. Red rows need action before traffic.                                                                                                                     | Review it after every deploy. [Site Health](site-health.md) lists every row.                                                                                                     |

The Frontend Optimizer status command registers only when the package is installed:

<!-- capell-docs-commands: optional-package -->

```bash
php artisan capell:frontend-optimizer:status --json
```

## Checks on the way

Two checks are being added to Core, and this page will list them when they ship:

- Site Health's scheduler row will read the same heartbeat as Doctor, instead of always showing amber.
- A queue worker check will notice a worker that has stopped while the scheduler is still running.

## Related guides

- [Going live](going-live.md)
- [Deploys and cache refresh](deploy-and-cache-refresh.md)
- [Site Health](site-health.md)
- [Backups and restore](backups.md)
- [Troubleshooting](troubleshooting.md)
