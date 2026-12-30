# Install Matrix

Use this page to choose an install route, answer an install question or run the install with options. For a new application, use the [install guide](install.md).

| Situation                         | Use                                                                                 | Notes                                                                            |
| --------------------------------- | ----------------------------------------------------------------------------------- | -------------------------------------------------------------------------------- |
| New Laravel application           | [Install guide](install.md)                                                         | One command, on SQLite.                                                          |
| Fast local demo                   | [Try the demo](#try-the-demo)                                                       | A disposable site with sample content.                                           |
| Existing Laravel application      | [Existing Laravel applications](#existing-laravel-applications)                     | Keeps users, routes, deploy flow and existing data.                              |
| Existing Filament panel           | [Install into an existing Filament panel](#install-into-an-existing-filament-panel) | Leaves your User model, roles, theme and home page alone.                        |
| Build pipeline that pins packages | [Manual package selection](#manual-package-selection)                               | Composer runs before Artisan.                                                    |
| CI or another unattended run      | [Unattended installs](#non-interactive-flags)                                       | Pass the address, administrator email, packages and theme.                       |
| Paid package                      | [Paid package access](#paid-package-access)                                         | Needs a purchase and a short-lived credential.                                   |
| Optional package                  | Package README or package docs                                                      | Confirm commands with `php artisan list capell`.                                 |
| Upgrade an installed site         | [Upgrading](../operations/upgrading.md)                                             | Back up the database and include optional package migrations.                    |
| Local monorepo development        | [Development](../development/index.md)                                              | Use sibling `capell-4` and `capell-packages-4` checkouts with path repositories. |

## Try the demo

For a disposable Capell 1.x demo with sample content, create a new Laravel application:

```bash
composer create-project laravel/laravel capell-site
cd capell-site
```

It uses SQLite, so there is no database to set up. Set `QUEUE_CONNECTION=sync` in `.env` so that queued work runs without a worker, then:

```bash
composer require capell-app/capell
php artisan capell:install --site-type=marketing --demo --admin-email=owner@example.test --no-interaction
php artisan serve
```

The install asks nothing. It ends with the site link and a one-time sign-in link for `owner@example.test`. Leave read-only sample records alone and [create your own page](create-your-first-page.md).

## Existing Laravel applications

Capell installs into an existing Laravel 13 application. Upgrade an older application to Laravel 13 first. Review who owns what before installation:

1. Back up the database and media, confirm that the backup can be read and record the restore command. Capell page history is not a substitute for that backup.
2. Identify routes that must remain ahead of Capell's public routes, especially `/`.
3. Identify the existing user model, authentication, Filament panels, roles, and policies. The `id` of the `users` table must be a whole number: Capell does not work with UUID or ULID keys for users, and the installer stops when it finds them.
4. Decide whether Capell Frontend should own public page delivery or whether the app will integrate Core/Admin only.
5. Run the install plan, which prints the changes without making them. It says whether your own home page is kept, and which lines your User model needs if Capell cannot add them itself.

Confirm that the application boots and reaches its database. Both commands must finish without an error:

```bash
php artisan about
php artisan migrate:status
```

If your application already has a Filament panel, go to [Install into an existing Filament panel](#install-into-an-existing-filament-panel) now. The commands below are for an application without one: they give Capell a panel of its own and edit your User model.

Then add Capell and read the plan. `composer require` alone changes nothing in how your application works: your type names in polymorphic relations, your policies, your routes and your scheduled tasks stay as they are until you run the install.

```bash
composer require capell-app/capell
php artisan capell:install --plan
```

The install edits only a User model close to Laravel's own. When yours has a trait, interface or method of its own, the plan prints the class line and the lines to paste, and `capell:install` stops before it changes anything until they are there. If the plan tells you to run `composer require capell-app/admin -W`, do that before pasting.

Laravel's welcome page is replaced by Capell's home page. When its route is named `home`, as Laravel's own sign-in pages expect, a redirect at `/home` keeps the name, so `route('home')` still works there. A `/` route you wrote yourself stays as it is and is served instead of Capell's home page. So does the welcome route once you wrote a note inside it, or replaced the welcome view with a page of your own.

Then run `php artisan capell:install`. `--site-type` sets the packages; to name them yourself, pass `--packages`. Pass an existing account's email address with `--admin-email` when that person should become the global administrator and default author:

```bash
php artisan capell:install \
  --admin-email=admin@example.com \
  --url=https://your-site.test
```

When an account with that email address exists, the install uses it as it is: its login credentials do not change. It is granted the global administrator role, so name only the person who should own the installation. When no account has that address, the install creates one with a generated password and ends with a one-time sign-in link.

Review the install's changes to the user model and Filament panel provider before committing them. Preserve host authentication, existing routes, policies, middleware, and frontend assets that Capell does not own.

### Install into an existing Filament panel

When the application already runs its own Filament panel, users and roles, install Capell into that panel instead:

```bash
composer require capell-app/capell
php artisan capell:install --panel=backoffice --admin-email=you@example.com --plan
php artisan capell:install --panel=backoffice --admin-email=you@example.com
```

If Composer stops because Filament or another package is locked to an older version, add `-W` to the first command. Composer then updates those packages too, so test your application afterwards.

`--panel` takes the panel ID, the provider class or the provider file in `app/Providers/Filament`. `--admin-email` must name an account that already exists: it gets Capell's Administrator role on every site, and the install never creates accounts.

The install changes two of your files: it adds `->plugin(CapellAdminPlugin::make()->embedded())` and its import to that panel provider, and sets `CAPELL_PANEL_MODE=embedded` and `CAPELL_REFUSE_ACCOUNTS_WITHOUT_POLICY=false` in `.env`. It leaves your User model, your roles and permission tables, your existing users' details and passwords, your theme and your `/` route alone. Capell's roles are kept in its own `capell_role_assignments` table, so your other accounts can reach your panel but not Capell's screens until they are given a Capell role.

Afterwards, add Capell's views to your panel theme and build it, or its screens open without their styles: see [Add Capell to an existing Filament panel](../admin/embedded-panel.md#set-it-up).

It installs Core and Admin, and Frontend and Marketplace when Composer brought them, as `capell-app/capell` does. It cannot be combined with `--force`, `--demo`, `--theme`, `--site-type` or `--packages`; add themes and extensions afterwards. Visitors see no Capell pages until you follow [Show pages to visitors](../admin/embedded-panel.md#show-pages-to-visitors). The visual editor, menus and themes are free extensions: see [Add the visual editor, menus and a theme](../admin/embedded-panel.md#add-the-visual-editor-menus-and-a-theme). `--plan` lists every file and table the install would change without changing anything. Running the command again reports that Capell is already installed and changes nothing. If the provider already registers Capell, or its `panel()` method is not a single `return $panel->...` chain, the command stops and asks you to add the plugin line by hand.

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

php artisan capell:install --packages=all
```

For an internal application that deliberately has no Capell public delivery layer:

```bash
composer require capell-app/core capell-app/admin -W
php artisan capell:install --packages=capell-app/admin --theme=none
```

This is a Core/Admin installation, not a headless CMS product and not a public content API. The host application owns any content integration it builds around Core.

## What the install asks and changes

The default install asks one question: your **email**. An existing account with that address is used as it is. Otherwise install creates your account, with a generated password, and ends with a one-time sign-in link. Signing in opens **Set up your site**, where you name the site and say what it is for. Once setup is finished or skipped, signing in opens the homepage editor until someone has edited the home page.

It installs the Brochure site type. Choose another with `--site-type`: `blog`, `product` (Product or app site), `docs` (Help centre) or `agency` (Agency, multi-site). The type sets the packages, the free extensions that suit it and the theme: the free Blog theme for a blog, the free Foundation theme for the others. You can change the theme later in the admin. `--site-name` names the site without asking, for an install nobody sets up by hand.

The install starts as soon as you give the email, and prints what it is installing. Over a site that already holds data it asks first. Sample content is added only when you pass `--demo`.

### Site address

The site's address is read from `APP_URL`. In the `local` environment, an empty `APP_URL` or a plain `http://localhost` becomes `http://localhost:8000` (`http://localhost` under Laravel Sail), and the install saves that address in `.env`. It asks for an address only when `APP_URL` is not usable.

Include any port and mount path, for example `https://example.test:8443/blog`: site creation stores the scheme, hostname, port and path separately. When `--url` names a different address from `APP_URL`, the install updates `APP_URL` to match. Plan previews and unattended installs use the same default without a prompt. Outside `local`, an unattended install with an empty `APP_URL` stops and asks you to set `APP_URL` or pass `--url`.

When the site is addressed on `localhost` and nothing is serving it yet, the install ends with the `php artisan serve` command to run. With `--open` it runs that command and opens your sign-in link in the browser; press Ctrl+C to stop the site.

### What it changes

The installer may change `composer.json`, `composer.lock`, `app/Models/User.php`, the Filament Admin panel provider, `routes/web.php`, configuration, migrations, and generated frontend assets. Review the printed plan before accepting changes in an established repository.

The flow keeps existing data and skips application seeders. It removes Laravel's stock welcome route when a frontend is installed, clears Capell caches at the end, generates sitemaps when the sitemap package is installed, and installs frontend dependencies and builds the assets, so `php artisan serve` needs no second Capell command. Unattended runs do the same.

Do not run `filament:install --panels` first. `capell:install` requires and configures the selected Admin package in the correct lifecycle order.

Frontend builds detect npm, pnpm, Yarn or Bun, install required dependencies and build assets. An asset failure gives a frontend-only retry command, without repeating package or demo setup. Where Frontend is unavailable, the npm build fallback keeps its npm recovery command.

### Run it again

Rerunning `capell:install` is supported after correcting a failed step. When Capell is already installed, an interactive run asks whether to delete everything and install again, and an unattended run stops without changing anything. Pass `--force` to delete all tables and data and install without asking; it is refused when `APP_ENV` is `production`. To update an installed site, run `php artisan capell:upgrade` instead.

### Table names

Before migrations, the installer checks the selected packages' table names against the database. If a table already exists without its creation migration, choose a prefix or names for the colliding tables. The installer records your choices in published configuration before migrations. On a clean database, it writes table-name configuration only if you supply a prefix or aliases. For unattended installs, set the table prefix or aliases in the `capell.database` configuration first. Without a choice the command stops and names any collisions. External packages use their own table configuration where available; see the [configuration reference](../development/configuration.md#core-config).

### Review before it installs

The review separates selected packages from already downloaded dependencies, counts requested downloads, and lists database, administrator and application changes. The default flow prints it and carries on. With `--packages`, `--demo` or `--force`, it ends with **Install Capell with these settings?**, which defaults to **Yes**; choosing **No** exits without applying the installation. Composer checks downloads before application preparation or database changes, with its diagnostic output retained below actionable access, licence, compatibility or connectivity guidance. For a local Core path repository, targeted downloads explicitly include Core with the application's existing constraint so Composer can resolve the path package during its partial update.

With `--demo` or `--force`, an interactive run also lets you tick extensions. Extension choices show explicit catalogue states: **Free**, **Capell licence required**, **Licence status unavailable**, or **Currently unavailable**. **Already downloaded** is a separate status and does not imply that an extension is free. Recommended free or already downloaded extensions are selected by default; other downloads require a deliberate choice. For selected paid downloads, an available account connection checks licence coverage for the chosen hostname. An unverified connection can fall back to the Composer access check; a confirmed denial offers retry or deselection. Purchase links are shown for reference, without starting a purchase.

The extension selector uses the current marketplace catalogue, including package names, licence tiers and advertised versions. Selected packages that are absent from Composer are required before fresh-install data deletion, migrations or account creation. The Composer preflight and download use the same constraints; a published beta is requested explicitly for that package rather than lowering the application’s minimum stability. Custom catalogues remain configurable with `CAPELL_PLUGINS_SOURCE_URL`; changing the source invalidates the old catalogue cache.

For a fresh install of the full free Capell CMS, select:

- all the free CMS packages;
- the Capell Foundation theme, or no theme when the host application already owns presentation;
- the public site URL;
- a new first administrator.

## Installer options

| Option                | Purpose                                                                                |
| --------------------- | -------------------------------------------------------------------------------------- |
| `--site-type=name`    | Install a site type's packages and theme; add `--demo` for its sample content          |
| `--packages=...`      | Select Capell package names explicitly, or `all` for every catalogue-visible package   |
| `--theme=key`         | Theme to activate (`default`, or `none` to install without a theme)                    |
| `--site-name=name`    | Name the first site without a prompt (defaults to `APP_NAME`)                          |
| `--url=https://...`   | Set the site URL without a prompt; updates `APP_URL` when it differs                   |
| `--admin-email=email` | Administrator account: a new one gets a sign-in link, an existing one is used as it is |
| `--demo`              | Add sample content: one site in the application language                               |
| `--force`             | Delete all tables and data, then install, without asking; refused in production        |
| `--plan`              | Print the resolved install plan without changing the application                       |
| `--panel=id`          | Install into an existing Filament panel; needs `--admin-email` of an existing account  |
| `--open`              | On a local address, start the site when the install finishes and open it signed in     |

Use `php artisan capell:install --help` for the authoritative option list in the installed release.

`--site-type` takes `marketing` (Brochure), `blog`, `product` (Product or app site), `docs` (Help centre) or `agency` (Agency, multi-site). The list is fixed in Capell; it cannot be changed in configuration. An unknown name stops the install before anything changes and lists the valid names. `--packages` and `--theme` still override the site type.

For the smallest working site, pass `--packages=capell-app/admin,capell-app/frontend --theme=default`. It installs Core, Admin, Frontend and the Foundation theme, with Layout Builder and Navigation, which that theme needs.

Other steps that used to be install options are separate commands now:

- Run the application's own seeders with `php artisan db:seed --force` after the install.
- Import a site spec with `php artisan capell:site-spec-import <path> --overwrite-shared` after the install, so the spec's language and theme replace the defaults the install created.
- Add developer tooling with `composer require --dev laravel/boost capell-app/agent-bridge`, then `php artisan boost:install`.
- Set table name prefixes or aliases in the `capell.database` configuration before installing.

The install runs unattended with `--no-interaction` or when `APP_ENV` is `production`.

The install shows a progress bar across its steps. In CI, pipes and `--no-interaction` runs it prints one plain line per step instead, with no terminal control codes. The run ends with a summary of 60 lines or fewer: what was installed, the site and Admin addresses, any warnings and the next steps. If a step fails, the output names that step and prints the command that resumes the install, with a read-only `--plan` command that shows the remaining work. Add `-v` for the detailed install log and the full handoff.

### Start from a site spec

To build a site from a site spec file, install first, then import the spec. Add `--site=<id> --publish` to apply it to an existing site and publish its pages:

```bash
php artisan capell:install --site-type=marketing
php artisan capell:site-spec-import site-spec.json --overwrite-shared
```

<a id="non-interactive-flags"></a>

## Unattended installs

For CI, seed jobs, or agent runs, avoid prompts:

```bash
php artisan capell:install \
  --no-interaction \
  --url=https://example.com \
  --packages=all \
  --theme=default \
  --admin-email=admin@example.com
```

This answers every required install decision explicitly. When no account has the administrator email, the install creates one with a generated password and ends with a one-time sign-in link; run `php artisan capell:user admin@example.com` for a fresh one. When an account has that email, the install grants it the global administrator role and makes it the default author, without changing its login credentials.

For an unattended disposable smoke install:

```bash
php artisan capell:install \
  --force \
  --demo \
  --packages=all \
  --theme=default \
  --url=http://localhost:8000 \
  --admin-email=owner@example.test \
  --no-interaction
php artisan db:seed --force
```

`--force` deletes existing database data. Keep it out of real environments. Run `db:seed` only when the application has seeders of its own. The administrator signs in with the one-time link the install prints; run `php artisan capell:user owner@example.test` for a fresh one.

## Read the install result

A successful run also prints an install handoff (**Installation complete**) with the selected packages, verified outcomes, safe Admin/public URLs, first-page state, warnings, a short **What next** list and one next action. The list is shaped by the install: where to sign in and with which account (never the password), how to edit or create the first page, which theme is active, and which installed content packages still need their first record. Until frontend assets are built, it shows the build command instead. Every install also writes the same versioned, redacted handoff as JSON to `storage/app/capell/install-handoff.json` for release automation. It does not connect a Capell account or submit a telemetry identity.

Required lifecycle, asset, permission, and health failures stop the command with a non-zero exit code. The installer prints a separate `Fix:` line for actionable failures and does not print the final success message.

`doctor passed` in the summary means no health check failed. The `Warnings` line appears only when a check reported one, and a fresh install can still list a few. A warning does not stop the install or make the site unusable. A never-scanned security posture shows as a note, not a warning, in a `local` environment.

The anonymous public page is the publication check. Reaching `/admin` or seeing a draft preview confirms only that part of the journey. If a published page does not appear, follow [Preview and publish](create-your-first-page.md#preview-and-publish).

## Paid package access

Paid Marketplace packages use separate commercial terms and entitlement-scoped Composer access. A customer organisation uses those credentials to install its protected packages.

Paid packages are served from `https://capell.app/composer` with a short-lived bearer credential that Capell issues for a purchase. The customer account does not reveal one: its **Packages** page lists the credentials already issued to an organisation (package, creation date, last use, expiry) and lets you revoke them. That section is shown to Owners, Billing members, and members with private Composer access. Credentials are issued by one of two flows:

- **Site builder handoff.** After purchase, the handoff for the site build lists the commands to run in order: `composer config repositories.capell composer <repository-url>`, `composer config bearer.<host> <token>`, `composer require` for the purchased packages at exact versions, then `php artisan capell:install --theme=<theme>` followed by `php artisan capell:site-spec-import <file> --overwrite-shared`. Run those commands as given rather than assembling repository credentials by hand.
- **Marketplace in Admin.** Installing a paid package from Marketplace requests a credential for that installation and passes it to Composer for you, so there is nothing to copy.

To install a purchased package by hand, require that package, not the root package, then run its install step:

```bash
composer require <vendor>/<purchased-package>
php artisan capell:extension-install <vendor>/<purchased-package>
```

Installing needs a PHP `memory_limit` of 384 MB on the command line when many extensions are installed; see [PHP memory](../operations/marketplace-hosting.md#php-memory).

Themes need one further step in Admin: open **Sites**, edit the site, choose the installed theme in the **Theme** field, and save.

The credential expires 30 minutes after it is issued and is stored only as a hash by Capell. A credential issued for a single package installation is also bound to that installation's instance and domain, so it cannot be reused for another site. Composer may retain the supplied credential in its local authentication configuration, so keep that file out of source control and replace the credential when it expires. Never put the token in deployment output, support requests, queue payloads, or application logs.

## Related guides

- [Install guide](install.md)
- [Production checklist](../operations/production-checklist.md)
- [Development](../development/index.md)
- [Operations](../operations/index.md)
