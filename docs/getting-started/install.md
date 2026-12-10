# Install Capell

This is the first getting-started page: **install**, [first page](create-your-first-page.md), [your theme](your-theme.md), [a widget](add-a-widget.md), [go live](go-live.md).

Install Capell into a Laravel application with two commands:

```bash
composer require capell-app/capell
php artisan capell:install
```

`capell-app/capell` brings the free Capell 1.x CMS packages: Core, Admin, Frontend, Installer and Marketplace. `capell:install` asks for the site name, the site type and your email, runs the packages' lifecycle commands, configures editing and public rendering, and creates the first site and user. It reports success once the required health checks pass.

[![Capell guided installer showing environment and package checks](../images/generated/package-surfaces/install-guide-page.png)](../images/generated/package-surfaces/install-guide-page.png)

For a step-by-step install on a new Laravel application, follow [Fresh Laravel application](#fresh-laravel-application). For an application you already run, start at [Existing Laravel applications](#existing-laravel-applications). Starting a new project from scratch? The [starter kit](#new-project-from-the-starter-kit) is a Laravel application with Capell already installed. For a throwaway look around, [try the demo](#try-the-demo).

Working locally? Start with [Mac and Windows local development](local-development.md) for Docker setup and links to the container recipe.

## New project from the starter kit

The [starter kit](https://github.com/capell-app/starter-kit) is a complete Laravel application with the Capell Core, Admin and Frontend packages already installed. It needs PHP 8.4+, Composer, SQLite and the [Laravel installer](https://laravel.com/docs/installation), with no Node build or queue worker.

```bash
laravel new my-studio --using=capell-app/starter-kit
cd my-studio
php artisan serve
```

Open `http://localhost:8000` for the site and `http://localhost:8000/admin` for Admin. Keep port 8000 free, because the site is bound to `APP_URL`. Sign in as `admin@example.test` with the random password saved in `storage/app/private/starter-admin-password`, then store it securely and delete that file.

To add Capell to an application you already run, continue below.

## Try the demo

For a disposable Capell 1.x demo with sample content in a new Laravel application:

```bash
composer create-project laravel/laravel capell-site
cd capell-site
touch database/database.sqlite
```

Set `APP_URL=http://localhost:8000`, `DB_CONNECTION=sqlite` and `QUEUE_CONNECTION=sync` in `.env`, then:

```bash
composer require capell-app/capell
php artisan capell:install
php artisan serve
```

The install asks for the site name, the site type and your email, then sets up everything else, including the frontend build. It reads the site address from `APP_URL` and asks only when that is not a usable address. It ends with the site link and a one-time sign-in link for your account. Leave read-only sample records alone and [create your own page](create-your-first-page.md).

## Requirements

| Requirement | Supported value                                    |
| ----------- | -------------------------------------------------- |
| PHP         | 8.4+                                               |
| Laravel     | 13.x                                               |
| Filament    | `^5.12.1`, installed by the selected Admin package |
| Database    | MySQL 8+, MariaDB 10.5+, PostgreSQL 16+, or SQLite |
| Node.js     | 20+                                                |
| Composer    | 2.7+                                               |

Required PHP extensions: `fileinfo`, `intl`, `mbstring`, `openssl`, `curl`, `simplexml`, `PDO`, and either `gd` or `imagick`. Enable the PDO driver for the database you selected: `pdo_sqlite` for SQLite, `pdo_mysql` for MySQL or MariaDB, or `pdo_pgsql` for PostgreSQL.

Run `php -m` with the PHP binary used for Composer and Artisan to check the CLI extensions. Check the web server's PHP configuration separately, and the queue worker's runtime if it uses another PHP binary or configuration; they may not use the CLI settings.

Before changing an existing application, back up its database and media and confirm that the backup can be read. Capell page history is not a substitute for that backup.

### Hosting checklist

- Capell supports immutable 128 MB shared-hosting limits by running bounded, resumable install steps. It does not inspect or change PHP's `memory_limit`.
- Browser requests can time out during Composer or package setup on managed hosting. Reopen the installer to resume the interrupted step, or use `php artisan capell:install` from the terminal.
- A non-`sync` queue needs a persistent queue worker. Laravel's scheduler is separate and needs `php artisan schedule:run` every minute in production.
- Keep `storage/` and `bootstrap/cache/` writable by the web and worker users, and know where the host records PHP and web-server errors.
- Process execution (`proc_open`) is required for local automated Composer and package lifecycle work. Marketplace readiness reports this before confirmation and changes the call to action to deployment/manual instructions when the limitation is deliberate. Do not bypass the check or increase browser timeouts; enable the process API, use a deployment publisher, or apply the recorded commands during deployment. Database backup commands have their own binary checks.
- Database backups shell out to `mysqldump` or `pg_dump`. Slim containers usually ship neither — install them, point `capell-backup.binaries.*` at them, or use SQLite, which needs no external binary.
- Installing extensions from the admin UI runs Composer against the application root, so it cannot work on a read-only or immutable deployment. Install extensions during your build instead. Paid packages need a Capell-issued Composer credential that expires 30 minutes after issue (and, when issued for an installation, is bound to that instance and domain), so request it immediately before the build and never bake it into a reusable image or long-lived CI secret. See [Paid package access](#paid-package-access).
- Rebuilding frontend assets from the admin UI needs Node and npm on the server. If your image has neither, build assets in CI and deploy the output.
- Marketplace installs use their own queue. A plain `php artisan queue:work` will not process them — see [configuration](../development/configuration.md#marketplace-config).
- Host-specific Marketplace capability tiers and every readiness remediation are documented in [Marketplace hosting](../operations/marketplace-hosting.md).
- Running more than one application node adds requirements of its own, including a shared cache store. Read [web server configuration](../operations/web-server.md#multiple-nodes) first.

Run `php artisan capell:doctor` after installing to confirm the environment.

See [hosting and installation troubleshooting](../operations/troubleshooting.md#install-and-hosting) for the exact errors, checks, worker setup, scheduler command, and log locations.

## Fresh Laravel application

### 1. Create and configure Laravel

```bash
composer create-project laravel/laravel capell-site
cd capell-site
cp .env.example .env
php artisan key:generate
```

Set `APP_URL`, database credentials, cache, session, and queue values in `.env`, then confirm the application can boot and reach its database:

```bash
php artisan about
php artisan migrate:status
```

### 2. Install the free Capell CMS packages

The free Capell CMS packages are MIT-licensed. Capell Core, Admin, Frontend, Installer and Marketplace install from public Packagist repositories without a Capell account or Marketplace credentials.

Paid Marketplace packages use separate commercial terms and entitlement-scoped Composer access. A customer organisation uses those credentials to install its protected packages.

```bash
composer require capell-app/capell
```

#### Paid package access

Paid packages are served from `https://capell.app/composer` with a short-lived bearer credential that Capell issues for a purchase. The customer account does not reveal one: its **Packages** page lists the credentials already issued to an organisation (package, creation date, last use, expiry) and lets you revoke them. That section is shown to Owners, Billing members, and members with private Composer access. Credentials are issued by one of two flows:

- **Site builder handoff.** After purchase, the handoff for the site build lists the commands to run in order: `composer config repositories.capell composer <repository-url>`, `composer config bearer.<host> <token>`, `composer require` for the purchased packages at exact versions, then `php artisan capell:install --spec=<file> --theme=<theme>`. Run those commands as given rather than assembling repository credentials by hand.
- **Marketplace in Admin.** Installing a paid package from Marketplace requests a credential for that installation and passes it to Composer for you, so there is nothing to copy.

To install a purchased package by hand, require that package, not the root package, then run its install step:

```bash
composer require <vendor>/<purchased-package>
php artisan capell:extension-install <vendor>/<purchased-package>
```

Themes need one further step in Admin: open **Sites**, edit the site, choose the installed theme in the **Theme** field, and save.

The credential expires 30 minutes after it is issued and is stored only as a hash by Capell. A credential issued for a single package installation is also bound to that installation's instance and domain, so it cannot be reused for another site. Composer may retain the supplied credential in its local authentication configuration, so keep that file out of source control and replace the credential when it expires. Never put the token in deployment output, support requests, queue payloads, or application logs.

Do not run `filament:install --panels` first. The Installer requires and configures the selected Admin package in the correct lifecycle order.

### 3. Run the CLI installer

```bash
php artisan capell:install
```

The default interactive flow asks six questions, each with a default:

1. **What are you building?** Choose the closest site type. It sets the packages, the starter theme and the free extensions that suit it (Marketing site is the default).
2. **What is the site called?** Defaults to `APP_NAME`.
3. **What is the site's address?** Defaults to `APP_URL`, or, in the `local` environment only, to `http://localhost:8000` (the address `php artisan serve` uses) when `APP_URL` is empty, as it is in the starter. Under Laravel Sail (`LARAVEL_SAIL` is set), the default is `http://localhost` instead.
4. **Who is the first administrator?** Name, email and password, or an existing user.
5. **Start with sample content so you can see how pages work?** Defaults to yes. You can replace or delete the sample pages in the admin. An installation that already has sites does not ask this question and adds no sample content.
6. **Install Capell with these settings?** Nothing is installed until you confirm.

The flow keeps existing data and homepage routes, skips application seeders and
installer removal, refreshes Capell caches without clearing application data, and
installs frontend dependencies and builds the assets at the end, so `php artisan serve`
needs no second Capell command. Pass `--no-frontend-build` to skip that build. Flag-driven
and non-interactive runs (`--no-interaction`, CI) build the frontend by default too; only the
detailed `--customise` questionnaire asks first. Existing installations do not offer a
database reset in this flow.

For the smallest working site, pass `--minimal`. It installs Core, Admin, Frontend and
the default theme only, with no sample content, Marketplace, welcome route or developer
tooling, and asks just the site name, address and administrator questions. It cannot be
combined with options that choose packages, content or tooling. Pass `--site-name=...` to
answer the site name without a prompt. The detailed `--customise` questionnaire and the
browser installer ask for the site name as well, defaulting to `APP_NAME`.

To skip the "What are you building?" question, pass `--preset=<name>`. A preset is one of
the site types the installer offers (`blog`, `marketing`, `docs`, `client` or `headless`,
plus any you configure under `capell.install.recommendations`). It installs that site type's
packages, its free recommended extensions and its starter theme, and starts with sample
content when the site type does. An unknown name stops the install before anything changes
and lists the valid names. `--packages`, `--package-mode`, `--theme` and `--demo` still
override the preset, and it cannot be combined with `--minimal`, `--recommendation` or
`--profile`.

Pass `--publish` on a first install to publish draft pages once everything else is in
place, so the public site is live as soon as the install finishes. It runs after the
optional `--spec` import, so an imported site is published with the rest. It only touches
draft pages: pages that are already live or scheduled are left alone. It is refused before
anything changes on an installation that already exists, so editors' drafts are never
published, and for a `--spec` that imports as private, because a private import keeps its
first page as "Coming soon". If a page cannot be published the install reports which, and
you publish it from the admin.

```bash
php artisan capell:install --preset=marketing --publish
```

Pass `--customise` for the detailed questionnaire: choose packages, extensions and a
theme, opt into frontend dependency installation/building, choose whether to update
`APP_URL`, or save a reusable profile. Explicit package, profile, demo, fresh-install and
other advanced flags retain their detailed flow; `--fresh` always requires its
destructive confirmation unless explicitly forced.

When the first-site URL differs from `APP_URL`, the review shows that the application
URL will remain unchanged. Opt into `--update-app-url` or its customisation choice to
update it after confirmation. Profiles saved with `--save-profile=my-settings` go into
`capell-install-profiles.json`, can be reused with `--profile=my-settings`, and exclude
administrator credentials, URL credentials, query strings and fragments. Config/PHP
profiles retain precedence over JSON profiles; existing named profiles are never replaced.

Frontend builds use the existing frontend installation workflow to detect npm, pnpm,
Yarn or Bun, install required dependencies and build assets. Failed installation steps
report completed work and a read-only inspection command. An asset failure gives a
frontend-only retry command, without repeating package or demo setup. Where Frontend
is unavailable, the existing npm build fallback retains its npm recovery command.

Interactive installation asks for the first site's full URL when `--url` is omitted,
using `APP_URL` as the default, or `http://localhost:8000` when `APP_URL` is empty in the `local` environment (`http://localhost` under Laravel Sail). Include any port and mount path, for example
`https://example.test:8443/blog`; site creation stores the scheme, hostname, port and
path separately. Plan previews and unattended installs use that same default without a prompt. Outside `local`, an unattended install with an empty `APP_URL` stops and asks you to set `APP_URL` or pass `--url`.

Extension choices show explicit catalogue states: **Free**, **Capell licence required**,
**Licence status unavailable**, or **Currently unavailable**. **Already downloaded**
is a separate status and does not imply that an extension is free. Recommended free
or already downloaded extensions are selected by default; other downloads require a
deliberate choice. For selected paid downloads, an available account connection checks
licence coverage for the chosen hostname. An unverified connection can fall back to
the Composer access check; a confirmed denial offers retry or deselection. Purchase
links are shown for reference, without starting a purchase.

The final review separates selected packages from already downloaded dependencies,
counts requested downloads, and lists database, administrator and application changes.
**Install Capell with these settings?** defaults to **Yes**; choosing **No** exits
without applying the installation. Composer checks downloads before application
preparation or database changes, with its diagnostic output retained below actionable
access, licence, compatibility or connectivity guidance. For a local Core path
repository, targeted downloads explicitly include Core with the application's
existing constraint so Composer can resolve the path package during its partial update.

For a fresh install of the full free Capell CMS, select:

- all the free CMS packages;
- the Capell Foundation theme, or no theme when the host application already owns presentation;
- the public site URL;
- a new first administrator;
- cache clearing after installation;
- welcome-route replacement only when Capell should own `/`.

Before migrations, the installer checks the selected packages' table names against the database. If a table already exists without its creation migration, choose a prefix or names for the colliding tables. The installer records your choices in published configuration before migrations. On a clean database, it writes table-name configuration only if you supply a prefix or aliases. In the web installer, enter a prefix or one `name=alias` pair per line in the table-name options, then review the changes. For unattended installs, pass `--table-prefix=cms_` or repeat `--table-alias=pages=content_pages`. Without a choice the command stops and names any collisions. External packages use their own table configuration where available; see the [configuration reference](../development/configuration.md#core-config).

The installer may change `composer.json`, `composer.lock`, `app/Models/User.php`, the Filament Admin panel provider, `routes/web.php`, configuration, migrations, and generated frontend assets. Review the printed plan before accepting changes in an established repository.

For an unattended disposable smoke install:

```bash
php artisan capell:install \
  --fresh=force \
  --demo \
  --package-mode=all \
  --theme=default \
  --seed \
  --url=http://localhost:8000 \
  --name="Capell owner" \
  --email=owner@example.test \
  --password='replace-this-local-password' \
  --clear-cache \
  --install-welcome-route \
  --no-interaction
```

`--fresh=force` deletes existing database data. Keep it out of real environments.

### 4. Read the result correctly

A successful install ends with this summary; the package list, URLs and warning count are yours:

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

The extension selector uses the current marketplace catalogue, including package names, licence tiers and advertised versions. Selected packages that are absent from Composer are required before fresh-install data deletion, migrations or account creation. The Composer preflight and download use the same constraints; a published beta is requested explicitly for that package rather than lowering the application’s minimum stability. Custom catalogues remain configurable with `CAPELL_PLUGINS_SOURCE_URL`; changing the source invalidates the old catalogue cache.

Required lifecycle, asset, permission, and health failures stop the command with a non-zero exit code. The installer prints a separate `Fix:` line for actionable failures and does not print the final success message.

Rerunning `capell:install` is supported after correcting a failed step. Keep the Installer package present until the summary shows `doctor passed`.

### 5. Open Admin and the public page

Before opening either page, apply the Frontend dependency plan and build production assets unless the installer recorded a successful resource rebuild:

```bash
php artisan capell:frontend-after-install --apply --no-interaction
```

This supported command installs registered dependencies using the application's detected package manager, prepares the asset inputs, and builds once. After it succeeds, start the application; a second npm build is unnecessary. If the installer already recorded a successful rebuild, start the application directly.

Run the Laravel application with your normal local workflow, then open:

- `/admin` for the admin where editors work;
- `/` for the Capell-owned public page when the welcome route was replaced.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/admin-pages-list-dark.png">
  <img src="../images/admin-pages-list.png" alt="Pages list after a healthy install with page state and actions available">
</picture>

[Light](../images/admin-pages-list.png) · [Dark](../images/admin-pages-list-dark.png)

_A healthy install reaches the styled Pages resource with the expected records, state, and actions; this is separate from command success alone._

Sign in with the created administrator, then:

1. Select the intended site and open **Pages**. Open a seeded page to edit, or choose **New page** to create an About or Contact page.
2. Follow [Create your first page](create-your-first-page.md) to add useful content, optionally add an image, and save a draft.
3. [Preview and publish](create-your-first-page.md#preview-and-publish), then open the canonical public URL in a private browser window. Your new text should appear without needing an Admin login.

Reaching `/admin` or seeing a draft preview confirms only that part of the journey. The anonymous public page is the publication check. If it does not appear, follow the recovery links in the first-page guide.

## Browser installer

The browser installer asks for a temporary access code. If someone else manages the server, ask them for the code. If you manage it, create one in a trusted terminal in the application environment:

```bash
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL; echo time() + 1800, PHP_EOL;'
```

1. The first line is the access code. Set it as `CAPELL_INSTALLER_BOOTSTRAP_SECRET` in the application's environment or `.env`.
2. The second line is its expiry time. Set it as `CAPELL_INSTALLER_BOOTSTRAP_EXPIRES_AT` in the same place.
3. If Laravel configuration is cached, rebuild it so the application can read both values. Open `/install` over HTTPS and enter the first line in **Installer access code**.

The code expires within 30 minutes. If it expires before you finish, create a new code and expiry time, update both values and refresh cached configuration. The browser session stores a hash of the code, and the server checks it on every installer change. Remove both settings after setup. Keep the code out of URLs, logs, reports and source control.

Browser setup preserves existing database data. A destructive refresh is available only through `php artisan capell:install --fresh` with explicit confirmation (or `--fresh=force` for a deliberate disposable CLI install).

After requiring `capell-app/installer`, the temporary `/install` route offers the same guided setup in a browser. Use it when the web process has permission to write the application files that the selected plan changes.

After a successful install with Frontend, the completion page offers to remove the default Laravel welcome route if it is still unchanged. Choose it before removing the Installer if Capell should serve the homepage. The route is checked again when you confirm; customised routes are left in place. The web process must be allowed to update `routes/web.php`, `.env` and Laravel caches.

The browser path is not a way around server permissions or Composer restrictions. On immutable deployments, shared hosting, or containers where PHP-FPM cannot change the release, use the CLI during the build/deploy phase instead.

Remove the Installer only after a green review. The CLI can do that at the end of a successful run:

```bash
php artisan capell:install --remove-installer
```

If an install fails, removal is skipped so the report and retry path remain available.

## Existing Laravel applications

An existing application requires an ownership review before installation:

1. Back up the database and media and record the restore command.
2. Identify routes that must remain ahead of Capell's public routes, especially `/`.
3. Identify the existing user model, authentication, Filament panels, roles, and policies.
4. Decide whether Capell Frontend should own public page delivery or whether the app will integrate Core/Admin only.
5. Run the install plan without changing the application.

```bash
composer require capell-app/installer
php artisan capell:install --plan
```

Then run the guided installer and select the Capell CMS packages your application needs. Point `--user` at an existing account's email address when that person should become the global administrator and default author:

```bash
php artisan capell:install \
  --user=admin@example.com \
  --url=https://your-site.test
```

`--user=` selects an existing account as the default content author; it does not set or change that account's login credentials. It finds the account by email address and grants it the global administrator role, so point it only at the person who should own the installation. To create a new administrator non-interactively, pass `--name`, `--email`, and `--password` together.

Review the Installer's changes to the user model and Filament panel provider before committing them. Preserve host authentication, existing routes, policies, middleware, and frontend assets that Capell does not own.

## Manual package selection

Use this path when a build pipeline must pin the package set before Artisan runs. Capell Core provides the shared CMS model. Admin handles editing, Frontend delivers the public site, and Marketplace manages extensions.

```bash
# Install the free Capell CMS packages directly with Composer
composer require \
  capell-app/core \
  capell-app/admin \
  capell-app/frontend \
  capell-app/marketplace \
  -W

php artisan capell:install --package-mode=all
```

For an internal application that deliberately has no Capell public delivery layer:

```bash
composer require capell-app/core capell-app/admin -W
php artisan capell:install --packages=capell-app/admin --theme=none
```

This is a Core/Admin installation, not a headless CMS product and not a public content API. The host application owns any content integration it builds around Core.

## Useful installer options

| Option                             | Purpose                                                           |
| ---------------------------------- | ----------------------------------------------------------------- |
| `--minimal`                        | Deprecated: use `--packages=capell-app/admin,capell-app/frontend` |
| `--preset=name`                    | Install a site type's packages, theme and sample content          |
| `--publish`                        | Publish the new site's draft pages at the end of the install      |
| `--site-name=name`                 | Name the first site without a prompt (defaults to `APP_NAME`)     |
| `--no-frontend-build`              | Skip the frontend dependency install and build at the end         |
| `--customise`                      | Open the full installation questionnaire                          |
| `--build-assets`                   | Install frontend dependencies and build with the detected manager |
| `--update-app-url`                 | Update APP_URL to the reviewed site URL after confirmation        |
| `--save-profile=name`              | Save reusable settings without administrator credentials          |
| `--profile=name`                   | Deprecated: use `--preset`                                        |
| `--recommendation=key`             | Select a deterministic install bundle (for example `blog`)        |
| `--recommendation-action=...`      | Answer the bundle prompt: `select`, `confirm`, `custom` or `skip` |
| `--spec=path`                      | Install from a site spec file                                     |
| `--plan`                           | Print the resolved install plan without changing the application  |
| `--demo`                           | Seed the verified evaluation content                              |
| `--package-mode=core\|all\|custom` | Deprecated: use `--packages`                                      |
| `--packages=...`                   | Select installed Capell package names explicitly                  |
| `--all-packages`                   | Deprecated: use `--packages`                                      |
| `--theme=default`                  | Use the verified default theme                                    |
| `--theme=none`                     | Install without activating a theme                                |
| `--url=https://...`                | Set the site URL without a prompt                                 |
| `--name= --email= --password=`     | Create the first administrator; pass all three                    |
| `--user=email`                     | Use an existing account by email; grants it global administrator  |
| `--seed`                           | Run the host application's database seeder                        |
| `--clear-cache`                    | Clear Laravel and Capell caches after installation                |
| `--install-welcome-route`          | Remove Laravel's stock welcome route so Capell can own `/`        |
| `--remove-installer`               | Remove the temporary Installer only after success                 |
| `--handoff-json=path`              | Write a redacted machine-readable install handoff                 |
| `--fresh` / `--fresh=force`        | Rebuild the database; destructive                                 |
| `--production`                     | Force unattended production-safe mode and refuse `--fresh`        |

Use `php artisan capell:install --help` for the authoritative option list in the installed release.

The install shows a progress bar across its steps. In CI, pipes and `--no-interaction` runs it prints one plain line per step instead, with no terminal control codes. The run ends with a summary of 60 lines or fewer: what was installed, the site and Admin addresses, any warnings and the next steps. If a step fails, the output names that step and prints the command that resumes the install. Add `-v` for the detailed install log and the full handoff.

A successful run also prints an install handoff (**Installation complete**) with the selected packages, verified outcomes, safe Admin/public URLs, first-page state, warnings, a short **What next** list and one next action. The list is shaped by the install: where to sign in and with which account (never the password), how to edit or create the first page, which theme is active, and which installed content packages still need their first record. Until frontend assets are built, it shows the build command instead. For release automation, pass `--handoff-json=storage/app/capell-install-handoff.json`; the JSON uses the same versioned, redacted contract and does not connect a Capell account or submit a telemetry identity.

## Themes and frontend assets

The default install runs the Frontend lifecycle and generates Capell's Tailwind entry assets. If an existing application needs to regenerate them explicitly:

```bash
php artisan capell:frontend-install
```

The Frontend after-install lifecycle prepares registered dependencies in `package.json`, generated CSS, and the Vite input manifest. Preparation does not install Node dependencies or build assets. For an optional prepared CI or host asset pipeline, first ensure that the registered dependency plan has been written to `package.json` and the generated CSS/Vite input manifest is present. Then run the application's package manager install and production build. For npm:

```bash
npm install
npm run build
```

When preparation has not already completed, explicitly run `php artisan capell:frontend-after-install --apply --no-interaction`. This applies registered dependencies and builds assets; without `--apply`, non-interactive use is report-only. Browser installation runs Node only when **Rebuild resources** is selected. That installer build path supports npm; pnpm, Yarn, and Bun hosts should leave it unselected and use the explicit Frontend command or their normal package manager install/build after preparation. A completed setup/doctor handoff alone does not verify built assets.

### Recover missing frontend CSS

Use a writable build environment with Node.js 20+ and the package manager selected by the application. First print the dependency and build plan without changing files:

```bash
php artisan capell:frontend-after-install --no-interaction
```

If the command stops on conflicting lockfiles, a `packageManager` declaration, or dependency constraints, resolve the reported conflict and run it again. The Vite integration advice is printed only after the dependency plan can be resolved.

If the plan says Vite integration is missing, add its exact import and input snippet to the application's Vite configuration while preserving existing inputs. Capell looks for `vite.config.js`, `vite.config.mjs` or `vite.config.ts` in the application root. If none exists, create a supported Laravel Vite configuration before adding the snippet. Both `frontend-install` and Frontend preparation require a supported configuration; a custom build pipeline does not remove that requirement.

Review the Frontend lifecycle writes before regenerating assets: it publishes settings migrations, force-publishes Frontend assets and configuration, generates CSS and a Vite input manifest, and may edit the Vite configuration. Keep the lockfile and existing Vite inputs under version control, then run:

```bash
php artisan capell:frontend-install
php artisan capell:frontend-after-install --no-interaction
```

If `frontend-install` cannot update a customised Vite configuration, apply the printed integration manually and rerun the command. Review the fresh plan and its package-manager commands. If the application dependencies have not been installed, run the selected package manager's install command first. Apply the reviewed plan and check that its production build completes successfully:

```bash
php artisan capell:frontend-after-install --apply --no-interaction
```

The apply step prepares registered dependencies, installs those required by the plan, and runs the selected package manager's build. A custom build pipeline can run the package-manager install and production build after the Frontend lifecycle and preparation have completed with a supported, integrated Vite configuration. Apply the reviewed dependency plan in that pipeline and deploy its output. Generated input files or a printed plan alone do not prove a successful build. Reload the Admin and public pages and confirm that the expected styling is present.

Do not copy package-specific Tailwind paths from an unrelated project. Use the generated entry file and the installed package's documented integration.

Choose optional themes only from a listing that states a released Composer path, compatible Capell line, screenshots, install command, support boundary, and removal path. Source-only examples and Labs packages are not part of this installation guide.

<a id="file-permissions"></a>

## Install-time write permissions

The install user needs write access to the paths selected by the plan. Common paths are:

- `.env`;
- `composer.json` and `composer.lock` when packages are added or removed;
- `app/Models/User.php`;
- `app/Providers/Filament/AdminPanelProvider.php`;
- `config/`, `routes/web.php`, and `database/migrations/`;
- `resources/css/filament/admin/` and generated frontend CSS;
- `storage/`, `bootstrap/cache/`, and `public/` asset links.

Prefer running Composer and Artisan as the deployment user that owns the release. Do not make the whole application writable by the web process. After installation, retain only normal Laravel runtime write access to `storage/`, `bootstrap/cache/`, and any configured generated-output directories.

Set `CAPELL_RELEASE_ROOT_MODE` to match the deployed layout:

- `mutable` accepts a directly addressed checkout or build root when every target path is writable. Set `CAPELL_SERVER_SIDE_TOOLING=true` as well only when the running server is deliberately allowed to install Marketplace extensions itself.
- `immutable` covers read-only containers and serverless-style releases. Runtime Composer and migration publication are blocked; apply them while building the next image or release.
- `atomic` covers a `current` symlink pointing at versioned releases. Runtime release-root writes are blocked even when the target directory is writable, preventing a long-running request from modifying the old release after promotion.

Capell also detects symlink components in a root declared `mutable` and blocks the write. Do not work around this protection by making versioned release directories writable.

## Production verification

Putting the installation on a public domain — DNS records, TLS, trusted proxies behind a CDN, and the queue worker and scheduler as supervised processes — is covered in [Going live](../operations/going-live.md). Work through that page first; the checks below assume it is done.

Before sending traffic to the installation:

```bash
php artisan optimize:clear
php artisan capell:doctor
php artisan capell:upgrade --dry-run
```

Also verify:

- the administrator can sign in and the Pages workspace is styled;
- a published page returns 200 on the canonical domain;
- the queue worker and scheduler are running when the selected packages need them;
- database and media backups are enabled, offsite, monitored, and restorable;
- no optional package reports an unresolved health, compatibility, or removal issue.

Read [Site Health](../operations/site-health.md), [Upgrading](../operations/upgrading.md), and [Backups](../operations/backups.md) before launch.

## Troubleshooting

| Symptom                                         | First action                                                                                         |
| ----------------------------------------------- | ---------------------------------------------------------------------------------------------------- |
| Installer cannot write a file                   | Correct ownership for the specific path, then rerun the installer                                    |
| Admin command or page is missing after Composer | `composer dump-autoload && php artisan optimize:clear`                                               |
| Frontend CSS is missing                         | Follow the [frontend asset recovery steps](#recover-missing-frontend-css) and verify the styled page |
| Public content is stale                         | Use **Tools > Clear all site caches** in Admin, then inspect the installed cache package             |
| A queued task never finishes                    | Follow the [queue worker checks](../operations/troubleshooting.md#queue-worker)                      |
| Scheduled work never runs                       | Configure the [Laravel scheduler](../operations/troubleshooting.md#scheduler)                        |
| PHP reports `Allowed memory size ... exhausted` | Reopen the installer, identify the failing step in its report, and report it as a batching defect    |
| Install health remains red                      | Run the printed `Fix:` command and `php artisan capell:doctor`                                       |

Continue with [Operations troubleshooting](../operations/troubleshooting.md) when the first action does not resolve the cause.

## Related guides

- [Create your first page](create-your-first-page.md)
