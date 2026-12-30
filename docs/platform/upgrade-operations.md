---
path: /platform/upgrade-operations
title: Durable Upgrade Operations
primary_cta:
    label: See Capell upgrade operations
    url: /demo
secondary_cta:
    label: Read the upgrade runbook
    url: /docs/operations/upgrading
---

# Durable Upgrade Operations

![Capell admin Upgrade page showing upgrade status, readiness checks and recent events](../images/generated/admin/upgrade-page.png)

## What It Does

Capell records every upgrade in the database: its status, a timeline of its steps, and why it failed if it did. You start one on the **Upgrade** page, which you open from the account menu with **Tools → Upgrade Capell**, or with `php artisan capell:upgrade`.

If the server can run Composer, **Update everything** on that page brings the packages up to date as well: see [Upgrading](../operations/upgrading.md). Otherwise update the packages in your normal deployment first. After that, an upgrade from the admin goes like this:

1. You preview it or start it.
2. Capell checks whether the server can safely run it as a background job.
3. If it can, the upgrade is queued. If it cannot, for example because the queue driver is `sync` or a table is missing, the page shows the exact command to run on the server.
4. The timeline records each step: the checks, migrations, upgrade steps, and success or failure.

An upgrade from the admin does not clear the caches. Run `php artisan capell:runtime-refresh` on the server afterwards.

## For Developers And Operators

The next Core compatibility line is prepared, but not activated. See the
[Core Filament neutrality and 2.x preparation](../packages/core-filament-neutrality.md)
guide for the draft decision, dependency baseline, consumer fixture names, and
the exact old-package failure wording. A 1.x site must keep its compatibility
adapters and `filament/support`; removal waits for proven package adoption of the neutral seams and
a real 2.x release line.

The rest of this page is implementation detail for teams evaluating how Capell behaves during deployment, queue execution, manual recovery, and package lifecycle upgrades.

## Developer Detail

The implementation is split across three storage responsibilities:

| Table                       | Responsibility                                                                                                                                                                                             |
| --------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `capell_upgrade_runs`       | Mutable operation state: `queued`, `running`, `succeeded`, `failed`, `manual_required`, user, options, current stage, readiness warnings/errors, failure reason, manual commands, and safe output excerpt. |
| `capell_upgrade_run_events` | Append-only timeline events with level, stage, message, redacted context, and safe output excerpt.                                                                                                         |
| `capell_upgrade_log`        | Existing step/version ledger for `UpgradeStepContract` results and Composer version snapshots.                                                                                                             |

The command contract remains:

```bash
php artisan capell:upgrade --force --no-clear-cache --dry-run
php artisan capell:upgrade --force --no-clear-cache
```

Admin execution uses `QueueCapellUpgradeAction`, which returns structured queue result data instead of a boolean. It includes the run id, run status, queue/manual-required status, manual commands, and readiness report.

`RunCapellUpgradeJob` accepts an upgrade run id. It atomically claims queued runs, records timeline events through the database reporter, calls `RunCapellUpgradeAction`, and marks terminal success or failure from both `handle()` and `failed()`.

`RunCapellUpgradeAction` remains the pipeline owner. It still handles the database-backed coordination lock, version audit, migrations, tagged upgrade steps, repeated upgrade tasks, legacy per-package commands, version snapshots, and cache clearing. Installations upgrading from a version before the lock table existed use the configured cache lock for that one migration boundary. The reporter boundary lets the same pipeline write console output, durable database events, or both.

The activity-log compatibility migration uses Laravel's `Migration::shouldRun()` to defer adding `attribute_changes` while the configured activity table is absent. Laravel leaves that migration pending rather than recording a no-op as completed. Normal installation publishes the vendor create migration first; if a host publishes it later with a newer timestamp, run `php artisan migrate` again after the table is created. The column addition is idempotent, supports host-owned Eloquent activity models implementing Spatie's activity contract, and retains audit values on rollback.

Readiness checks cover:

- upgrade operation table availability;
- queue driver;
- database queue table when the database driver is active;
- upgrade coordination lock availability;
- migration lock path writability;
- database connectivity;
- legacy package upgrade command availability.

For package authors, the preferred path is a tagged `UpgradeStepContract`. Manifest `commands.upgrade` remains backward compatible, but Capell records warnings/events to make migration visible.

## Retention

Upgrade runs and events are operational audit records. Capell does not prune them automatically in v1 because teams have different compliance and hosting needs. Recommended policy:

- Keep successful dry-run events for at least 30 days.
- Keep successful production run events for at least 180 days.
- Keep failed and manual-required run events until an operator has exported or reviewed them.
- Redacted output excerpts are safe for admin review, but do not use the operation tables as long-term log storage.

## Related Docs

- [Upgrade runbook](../operations/upgrading.md)
- [Authoring upgrade steps](../../packages/core/docs/authoring-upgrade-steps.md)
- [Operations](../operations/index.md)
