# Capell installer route

> **Optional.** The Learn Capell path uses [Hello world](hello-world.md). Use this page when you want the guided Installer and its demo content. Previous: [All stages](capell-learn.md) · Next: [Your first session](first-session.md)

Start a new Laravel project with the starter kit, or use the guided Installer route below for a disposable Capell 1.x demo. Then open the styled Pages screen, publish your own page and inspect its history.

The free Capell CMS packages are MIT-licensed and available from public Packagist repositories without a Capell account. Paid Marketplace packages use separate commercial terms and entitlement-scoped Composer access.

For a new project you intend to keep, use the [starter kit](install.md#new-project-from-the-starter-kit). For an existing application, use the [Install guide](install.md#existing-laravel-applications) and take a database and media backup before running migrations.

## Start a new project with the starter kit

The starter kit includes the Capell Core, Admin and Frontend packages for content, Filament editing and public rendering. It needs PHP 8.4+, Composer, SQLite and the Laravel installer, with no Node build or queue worker.

```bash
laravel new my-studio --using=capell-app/starter-kit
cd my-studio
php artisan serve
```

Open `http://localhost:8000` and `/admin`. Keep port 8000 free and follow the [starter kit sign-in instructions](install.md#new-project-from-the-starter-kit) for the administrator password. Continue at [Publish your first page and inspect history](#4-publish-your-first-page-and-inspect-history) and follow the starter-kit steps there.

The following Installer route selects Core, Admin, Frontend, Installer and Marketplace, with the default theme and demo content. Use it in a disposable Laravel application; use the [existing-application review](install.md#existing-laravel-applications) before changing an app you already run.

## Before you start the Installer route

Allow about ten minutes for the first Composer install.

| Requirement | Supported value                                                          |
| ----------- | ------------------------------------------------------------------------ |
| PHP         | 8.4+                                                                     |
| Laravel     | 13.x                                                                     |
| Filament    | Installed by the selected Capell Admin package; supported line `^5.12.1` |
| Node.js     | 20+                                                                      |
| Composer    | 2.7+                                                                     |
| Database    | MySQL 8+, MariaDB 10.5+, PostgreSQL 16+, or SQLite                       |

Required PHP extensions: `fileinfo`, `intl`, `mbstring`, `openssl`, `curl`, `simplexml`, `PDO`, and either `gd` or `imagick`. Enable the PDO driver for the database you selected: `pdo_sqlite` for SQLite, `pdo_mysql` for MySQL or MariaDB, or `pdo_pgsql` for PostgreSQL.

Run `php -m` with the PHP binary used for Composer and Artisan to check the CLI extensions. Check the web server's PHP configuration separately, and the queue worker's runtime if it uses another PHP binary or configuration; they may not use the CLI settings.

Capell renders through this Laravel application. This quickstart does not create a hosted Capell account or a public content-delivery API.

## 1. Create the Laravel application

```bash
composer create-project laravel/laravel capell-site
cd capell-site
```

Laravel's `create-project` scripts prepare `.env` and the application key. Configure `APP_URL` and a database in `.env`. SQLite is enough for a disposable local evaluation; its CLI and web PHP runtimes need `pdo_sqlite`:

```bash
touch database/database.sqlite
```

```env
APP_URL=http://localhost:8000
DB_CONNECTION=sqlite
QUEUE_CONNECTION=sync
```

## 2. Run the guided installer

Require the public Installer package first. Do not run `filament:install --panels` separately: Admin is one of the packages selected and configured by `capell:install`.

```bash
composer require capell-app/installer
php artisan capell:install --demo --package-mode=all --theme=default --url=http://localhost:8000 --update-app-url
```

This command selects the full set of free Capell CMS packages and the Capell Foundation theme. `--url` sets the browser address and `--update-app-url` writes it to `.env`.

For this disposable local application:

- create an administrator with an email and strong local password;
- accept the preselected cache-clearing options;
- let Capell handle the homepage;
- review the site, database, packages, theme and planned host-file changes, then confirm **Install Capell with these settings?**.

Declining the final review applies no installation changes. Cache clearing also clears application data in the default cache store. For existing applications, return to the [Install guide](install.md#existing-laravel-applications).

The final output is part of the install contract. A healthy run ends with this summary; the package list, URLs and warning count are yours:

```text
Installation complete

 Installed capell-app/admin, capell-app/block-library, ...
 Site http://localhost:8000/
 Admin http://localhost:8000/admin
 Checks Migrations completed, setup completed, doctor passed
 Warnings 16. List them with php artisan capell:doctor --warnings

Next steps
 1. Sign in http://localhost:8000/admin as owner@example.test
```

`doctor passed` means no health check failed. The `Warnings` line appears only when a check reported one, and a fresh install can still list a few. A warning does not stop the install or make the site unusable. Run `php artisan capell:doctor --warnings` to read each one and its `Fix:` line. A never-scanned security posture shows as a note, not a warning, in a `local` environment.

If a required package lifecycle, asset build, permission sync, or health check fails, the command exits non-zero and withholds the success message. Follow the printed `Fix:` instruction, then rerun the installer; do not treat a partial run as production-ready.

The handoff lists the installed packages, Admin and public URLs, first-page state, warnings, a short **What next** list (the asset build when one is still needed, sign-in, first page, theme, content packages) and the next action. Use those URLs to check your installation.

## 3. Start the application

If the handoff's **What next** list includes `php artisan capell:frontend-after-install --apply --no-interaction`, run it before starting the application; it installs the frontend dependencies and builds the production assets. Otherwise go straight to `php artisan serve`:

```bash
php artisan capell:frontend-after-install --apply --no-interaction
php artisan serve
```

The Frontend command applies the dependency and asset plan and builds once. It requires a supported Vite configuration with Capell's inputs integrated; if that is missing, follow the [frontend asset recovery steps](install.md#recover-missing-frontend-css). With `--no-interaction`, omitting `--apply` only prints the plan; interactive runs ask before applying. If the install handoff records a successful resource rebuild, skip that command and run `php artisan serve`.

Open:

- `http://localhost:8000/admin` and sign in with the administrator created by the installer;
- `http://localhost:8000` to see the seeded public page.

The Admin package should present a styled Pages workspace—not an unstyled Laravel or Filament shell:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/admin-pages-list-dark.png">
  <img src="../images/admin-pages-list.png" alt="Pages list with seeded pages, publish status, page types, and actions">
</picture>

[Light](../images/admin-pages-list.png) · [Dark](../images/admin-pages-list-dark.png)

_Your first check: Pages opens with its normal styling and the seeded records are visible._

## 4. Publish your first page and inspect history

Demo content lets you inspect the workspace. Create your own saved page for this check; leave any read-only demo records alone.

**Starter-kit projects:** the default Studio layout renders only the title, summary and Studio fields, so a paragraph added to a page does not appear publicly. Edit the title or summary of a page, publish it, and check that change at the page's public URL. Then follow steps 2 to 4 using the title or summary instead of a paragraph. The paragraph check below is for the Installer route and existing applications.

1. Select the intended site, open **Pages**, and create a page using the [first-page guide](create-your-first-page.md). Choose a suitable page type, title and slug, then add a short paragraph and **Save as draft**.
2. Follow [Preview and publish](create-your-first-page.md#preview-and-publish): check the signed draft preview, inspect the Publish panel and its blockers, then **Publish now**. Saving a draft or scheduling it for later does not make it public now.
3. Open the page's canonical public URL in a private browser window with no Admin session. Your paragraph should appear at the ordinary site URL; the signed preview is a separate check.
4. Edit one sentence on the published page and **Save**. Reload its public URL, then open the page's **History** tab and inspect the before/after change. Preview a rollback and cancel unless you deliberately want to apply it.

[![Capell page editor with content and publishing controls](../images/generated/admin/admin-page-edit-form.png)](../images/generated/admin/admin-page-edit-form.png)

Compare your result with the [published public-page example](../frontend/guide.md). Appearance depends on the selected theme and layout.

Page rollback restores the page and its owned content relationships. It does not restore the application database, media store, analytics counters or infrastructure. Read [Page event history](../development/page-event-history.md#previewing-and-applying-rollback) for the recovery boundaries.

## 5. Confirm health

```bash
php artisan capell:doctor
```

If you switch from `QUEUE_CONNECTION=sync` to `database` or `redis`, keep a worker running:

```bash
php artisan queue:work
```

Before production, also configure and prove the separate [database and media backup](../operations/backups.md) path. Page history is not disaster recovery.

## First-run fixes

| Symptom                                                | Action                                                                                                                     | Read next                                                                                                         |
| ------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------- |
| `php artisan` is not executable or writable paths fail | `chmod +x artisan && chmod -R u+rwX storage bootstrap/cache`                                                               | [Permissions troubleshooting](../operations/troubleshooting.md#php-artisan-says-permission-denied)                |
| A queued publish never finishes                        | Start `php artisan queue:work`                                                                                             | [Published pages never generate](../operations/troubleshooting.md#published-pages-never-generate)                 |
| The public page remains stale                          | Follow the refresh procedure for the installed cache package, then verify the canonical response                           | [Published pages still show old content](../operations/troubleshooting.md#published-pages-still-show-old-content) |
| A package class is missing after Composer              | `composer dump-autoload && php artisan optimize:clear`                                                                     | [Package discovery](../packages/debugging-package-discovery.md)                                                   |
| Frontend CSS is missing                                | Review the [frontend asset recovery plan and writes](install.md#recover-missing-frontend-css), then verify the styled page | [Themes and frontend assets](install.md#themes-and-frontend-assets)                                               |
| The installer stops at health review                   | Run the exact `Fix:` command shown, then rerun `php artisan capell:doctor`                                                 | [Site Health](../operations/site-health.md)                                                                       |

## Other install paths

### Suites and package choices

For a guided suite or custom package selection, omit `--package-mode=all` and `--theme=default` and follow the installer prompts. Suites can recommend optional extensions; review their package and licence requirements before accepting downloads. See [Run the CLI installer](install.md#3-run-the-cli-installer) and [Manual package selection](install.md#manual-package-selection).

Use [Useful installer options](install.md#useful-installer-options) for profiles, explicit recommendations and `--plan`. The [Browser installer](install.md#browser-installer) has its own reviewed-settings flow.

Hosts can replace the suite definitions through `capell.install.recommendations`, `config/capell-install-recommendations.php` or `capell-install-recommendations.json`.

### Ports and asset pipelines

For Docker, set `--url` to the published host port rather than assuming the container port is reachable. See [container development](../development/container-development.md).

Browser **Rebuild resources** uses the npm-only build path. pnpm, Yarn and Bun applications should leave it unselected and apply the explicit Frontend plan. Prepared asset pipelines are covered in [Themes and frontend assets](install.md#themes-and-frontend-assets).

### Reproducible non-interactive smoke command

CI and release verification can use the same public path without prompts:

```bash
php artisan capell:install \
  --fresh=force \
  --demo \
  --package-mode=all \
  --theme=default \
  --seed \
  --url=http://localhost:8000 \
  --name="Capell evaluation" \
  --email=owner@example.test \
  --password='replace-this-local-password' \
  --clear-cache \
  --install-welcome-route \
  --no-interaction
```

This command is destructive because `--fresh=force` rebuilds the database. Use it only in a disposable application or isolated CI database.

CI can persist the redacted install handoff with `--handoff-json=storage/app/capell-install-handoff.json`. A successful local evaluation still needs the separate [production verification](install.md#production-verification) checks before deployment.

## Next steps

- [Your first session](first-session.md) (Learn Capell stage 3) tours Admin before you create a page.

Dive deeper (optional):

- [Install matrix](install-matrix.md) for the other install paths.
- [Theme Library](../admin/theme-library.md) to change how the site looks.
- [Troubleshooting](../operations/troubleshooting.md) for first-run problems.
- [Upgrading and rollback](../operations/upgrading.md) and [Backups](../operations/backups.md) before the site is real.
