# Upgrading Capell

Upgrade to the newest version: only that one gets fixes, including security fixes. The [support policy](support-policy.md) also says how long a stable API keeps working.

## From the Upgrade page

When updates are waiting, **Update everything** on the Upgrade page can do the [standard flow](#standard-flow) for you. Only people who may run upgrades see the button.

The first click changes nothing. A queue worker asks Composer what would change, and the page lists it: the new versions, what does not fit, and what cannot be undone. A copy of the database comes first. Capell makes one of a SQLite database, or one with the [backups](backups.md) you have set up. Otherwise you tick that you have one from today.

After **Update now** visitors see a notice, and these steps follow: copy, Composer, a test that the new versions start, `capell:upgrade`, a look at the home page and the admin, and the site opens. You can reload the page or close it.

The button is there only when all of this is true. Otherwise the page shows the command and says what is missing.

- `CAPELL_SERVER_SIDE_TOOLING` is `true`, `CAPELL_RELEASE_ROOT_MODE` is `mutable`, and the site's files may be written. A site whose versions are built elsewhere updates there.
- PHP may start other programs, and Composer is installed.
- A worker for the Marketplace queue has answered in the last minutes, its connection has a `retry_after` that is long enough, and the scheduler runs. See [Marketplace hosting](marketplace-hosting.md).
- The web server, the queue worker and the scheduler run as the same system user. The page cannot see this. If it says that no worker finished, check it first.
- 1 GB of disk space is free, and 512 MB of memory where the server tells how much there is.
- The server can open the home page and the admin of its own site.
- PHP notices changed files. Octane, and OPcache with `opcache.validate_timestamps=0`, keep the old code until somebody restarts them.

A site with two or more paid extensions sees the button, but the first look is refused and nothing changes. Update those extensions one at a time.

### When it does not work

If a step before `capell:upgrade` fails, the old versions come back and the site opens. Nothing else is needed.

If the old versions cannot be put back either, the site stays closed. The page shows the command that puts them back, and **Try again** starts the update once more. Whenever the site stays closed, the reason and the command are in the Laravel log too.

If `capell:upgrade` or the look at the pages fails, the site stays closed, because old code on a changed database can lose content. The page says what the server reported and where the copy is. When the cause is gone, or a release that mends it is out, press **Try again**, or run this on the server:

```bash
php artisan capell:update-everything --continue
```

It fetches the newest versions first, goes on with the upgrade and opens the site at the end. If Composer cannot reach its sources, the upgrade goes on with the versions that are in place. If you have opened the site by hand in the meantime, the command closes it again, so make a new copy of the database first. Your access to the closed site ends after twelve hours; the page shows an address that lets you in again. To go back instead, follow [Going back](#going-back). The copy of a SQLite database is in `storage/app/capell-update/copies`, which keeps the last three. The `composer.json` and `composer.lock` from before are in the folder there whose name begins with `before-`.

If the server stops the process, the scheduler takes the update up within a minute or two. If Composer was stopped in the middle and `php artisan` does not start any more, run `composer install` first and then the command above. Add `--no-dev` if the site was installed without development packages.

## Standard flow

Do this on a copy of the site first. On the live site, run the steps in this order.

**1. Make a backup you can go back to.** Keep the database, `storage/`, `.env`, `composer.json` and `composer.lock` from the same moment. [Going back](#going-back) needs all of them. See [Backups and restore](backups.md).

**2. Put the site in maintenance mode.**

```bash
php artisan down --retry=60
```

Until step 6 visitors see your maintenance page, or a plain "Service Unavailable" page if the site has none, both with status 503. Nobody can use the admin. If your web server serves [stored pages](web-server.md) itself, visitors keep seeing those pages, because such a request does not reach Laravel. Queued jobs and scheduled tasks wait. If you skip this step, a visitor who comes while Composer replaces files can get an error page.

**3. Update every Capell package in one step.** The first line does nothing on a site that does not have the old browser installer.

```bash
composer remove capell-app/installer --no-update
composer update 'capell-app/*' --with-all-dependencies
```

Core, Admin and Marketplace move together. Naming one package alone can leave every package at the version you have, without an error. Name an extension of another maker in the same command: `composer update 'capell-app/*' acme/reports --with-all-dependencies`.

If Composer is stopped before it finishes, files are missing and `php artisan` may not start. Run `composer install` first: it puts in place what `composer.lock` names. Then go on.

**4. Upgrade the database.** The first line only shows what will happen.

```bash
php artisan capell:upgrade --dry-run
php artisan capell:upgrade --force --no-interaction
```

`--force` skips the question Laravel asks on a production site, where the answer already chosen is **No**. Without it, pressing Enter stops the upgrade.

If the upgrade is stopped in the middle, because the server ended it or your connection closed, run the second line again: it starts at once and does what is still missing, and the site stays closed until you open it in step 6. See [Troubleshooting](#troubleshooting) if it says "Another upgrade is running", "Duplicate column" or "already exists".

**5. Build the styles and scripts.** Without this, pages can show without their styles.

```bash
npm ci --no-audit --no-fund
php artisan capell:frontend-after-install --apply --no-interaction
```

**6. Open the site again and refresh it.** The refresh opens your home pages to check them, so it has to come after `up`. It also rebuilds the caches, runs Capell Doctor and restarts the queue workers, so they run the new code.

```bash
php artisan up
php artisan capell:runtime-refresh --no-interaction
```

Then open a few public pages and the admin. If you use HTML Cache, pages that take long to build can say "This page is being prepared" for some minutes after an upgrade; they appear once they are built.

The upgrade walks every installed package, core and approved add-ons alike. You don't need a separate command per package. The Upgrade page in the admin shows the same commands with `--no-clear-cache`; see [CI / automated deploys](#ci--automated-deploys) for a deploy that runs them.

## Going back

Going back means putting the files, the database and Composer's lock file back together. Any one of them alone leaves a site that does not start or loses content. Everything written since the backup is lost.

1. Run `php artisan down`. If `php artisan` no longer starts, stop the site at the web server. Stop the queue worker as well, and start it again at the end: a worker keeps the version it started with, and jobs of the other version fail in it.
2. Put `composer.json`, `composer.lock`, `database/migrations`, `database/settings` and the rest of your application's files back from version control or the backup, and copy `storage/` from the backup over the one that is there. Replacing the whole folder would end maintenance mode too early. The upgrade adds files to the two `database` folders, so remove the ones that were not there before.
3. Delete what Capell cached for the newer version. The older one cannot read it and may not start:

    ```bash
    rm -rf bootstrap/cache/capell-*
    ```

4. Install the versions the old lock file names: `composer install`.
5. Restore the database backup into an **empty** database. Restoring over the upgraded one keeps the newer tables, and the next upgrade stops at them.
6. If you use HTML Cache, empty `public/page-cache`. Its pages were made by the newer version.
7. Finish with steps 5 and 6 of the [standard flow](#standard-flow).

Without a backup, a single migration can be taken back only while the newer files are still in place, and only with the number of its batch, which the `batch` column of the `migrations` table shows: `php artisan migrate:rollback --force --batch=<number> --path=database/migrations/<file>.php`. Without `--batch`, Laravel looks only at the newest batch, says "Migration not found" and changes nothing. What the migration deleted does not come back.

## The page tree is checked, and repaired where that is safe

Two people who created pages at the same moment could give both pages the same place in the page tree. Deleting one page could then also delete pages of another site. This release stops both.

`php artisan capell:upgrade` checks the tree. If pages are in the wrong place and every page has a parent on its own site, it puts them right and says how many. No address, status or date changes. If a page's parent is missing or on another site, only you can say where it belongs, so the upgrade changes nothing and tells you to run `php artisan capell:repair-page-tree`.

Pages that an earlier release deleted by mistake are not brought back by the repair. Open **Pages**, use the **Deleted records** filter and restore the ones you miss.

## A shorter admin menu

Website and Settings in the admin menu show fewer links. Translations, Redirects, Languages, the activity log and other screens people do not need every day are now on the Settings screen, under plain headings. People who may not open Settings see a Settings link to a list of only their own screens.

No address, permission or role changes, and the admin search finds every screen by its old and new name. Dashboard tools is now called **Charts and figures**. Your own screens and menu links keep their place. A package of your own can say where its screen is listed: see [the Settings screen lists the rest](../packages/admin-extensions.md#the-settings-screen-lists-the-rest).

If your site compiles its own admin theme, run `npm run build` after the update.

## Publishing Studio and Password Policy update together with this release

This release does not install beside Publishing Studio 1.0.69 or earlier, or Password Policy 1.1.19 or earlier. Update all Capell packages in one step:

```bash
composer update 'capell-app/*' --with-all-dependencies
```

Composer says nothing when it has to stay on the older versions. If Core is still 1.0.100 afterwards, look in your `composer.json` for an exact version of either and raise it.

## Block Library moves into Layout Builder

Layout Builder 1.0.65 and later include Block Library. A site whose `composer.json` still requires `capell-app/block-library` can stay on Layout Builder 1.0.64.1 and Theme Foundation 1.0.63, even after `composer update`. This happens once the requirements are in alphabetical order, which `composer require` does when `sort-packages` is on. To move on, run this command, leaving out any package your `composer.json` does not already require, because Composer would install it. If your site pins Capell packages to exact versions, raise those pins first.

```bash
composer require "capell-app/layout-builder:^1.0.65" "capell-app/theme-foundation:^1.0.64" "capell-app/marketplace:^1.0" --with-all-dependencies
```

Composer removes the Block Library package, and naming Marketplace keeps the Foundation packages on one release. Then run `php artisan capell:upgrade`. The `capell-app/block-library` line in `composer.json` is no longer needed; `composer remove capell-app/block-library` deletes it.

A site created from the Capell skeleton also reads Block Library views in `resources/css/filament/admin/theme.css`. Change `vendor/capell-app/block-library/resources/views/` to `vendor/capell-app/layout-builder/resources/modules/block-library/views/`, then run `npm run build`.

## Impersonation needs a permission

This applies to a standalone site whose User model does not have Capell's `HasImpersonation` trait and that has its own impersonation button, or its own code that calls `Impersonation::enter()`. An embedded install, and a site that uses only **Act as owner** with the trait, need no change.

From the moment Composer installs this release, staff who use the site's own button to act as a user need the **Impersonate Users** permission (`impersonate_users`). Your own rule, if you have one, still applies as well. Without the permission the button is hidden.

To give it, as a super admin:

1. Open **Roles** and create a role, or edit one of your own. Author, Editor and Administrator cannot be changed this way.
2. Under **Custom Permissions**, tick **Impersonate Users** and save.
3. Open each person from **Users** and choose the role in the **Roles** field.

Use the **Roles** field, not **Manage site permissions**. Your own panel has no selected site, so only a role held for the whole account counts there. In Capell's admin, a role held for the whole account stops applying on a site where the person has a site role, so give them the role on that site too if they also use **Act as owner**.

The other limits of **Act as owner** apply too: see [who can act as whom](../admin/users-and-roles.md#who-can-act-as-whom).

**Staff who sign in with another model**, such as an `Operator` with a guard of its own and no roles, cannot hold the permission, so they can no longer act as a user. Give them an account of your User model with the permission. They can still act as people of another model, such as customers, under your own rule.

**A button for people of another model** needs their guard, for example `Impersonate::make()->guard('customer')`. Without one it signs in to the panel's guard, which loads the user with the same number, so both rules are asked about that user.

**A model with the trait** keeps its own answers. If you replaced `canBeImpersonated()` with a rule that favours some people who ask, it is now given the person who is signed in. It used to be given nobody, so check that it says what you want.

## Extensions and upgrades need a role on every site

From this release the permissions to manage extensions (`Manage:ExtensionsPage`) and to run upgrades (`upgrade.run`) count only for a super admin, or for somebody who has the permission on every site you have. Both change the whole installation. With one site, the person needs their role on that site. A role without a site is not enough.

Somebody who has one of these permissions on some of your sites can open the screens. To add, change or remove extensions, connect the Marketplace account or run upgrades, they need the role on the other sites too. When you add a site, give them the role there as well.

They can still put a theme that is already installed on their own sites.

Sending a rating or a comment about an extension needs the permission to manage extensions too.

## Upgrading to 1.0.92

This release removes options, screens and roles that overlapped, so people have fewer choices to make. Run `php artisan capell:upgrade`. It is the only upgrade command and it carries out the role changes below. Take a backup first.

<!-- prettier-ignore -->
| What changed | What happens on upgrade | What you do |
| --- | --- | --- |
| `capell:admin-upgrade` is removed. | `capell:upgrade` now generates Shield permissions, syncs Capell permissions, and rebuilds Filament's cached components and assets. A failing step fails the upgrade with its output. | Replace `capell:admin-upgrade` in deploy scripts with `capell:upgrade`. |
| The browser installer (`capell-app/installer`) is removed. | Core conflicts with it, so Composer refuses to install this release while it is required. | Run `composer remove capell-app/installer --no-update`, then `composer update 'capell-app/*' --with-all-dependencies`. See [Browser installer removed](#browser-installer-removed). |
| `capell:install` takes ten options: `--site-type`, `--packages`, `--theme`, `--site-name`, `--url`, `--admin-email`, `--demo`, `--force`, `--plan` and `--panel` (install into an existing Filament panel). Every other option is rejected. | Nothing changes on an installed site. Run over one, an interactive install asks first and an unattended one refuses and points at `capell:upgrade`. | Update scripts. The table below maps each removed option to its replacement. |
| Roles: Developer is no longer a role. Every site has three default roles, Author, Editor and Administrator, and `capell.roles` is `super_admin`, `administrator`, `editor` and `author`. | A migration moves people (details below). | Check the roles table below. People who held the developer role get Show developer tools automatically; a super admin can switch it on for anyone else. |
| The classic dashboard and `CAPELL_WORK_FIRST_DASHBOARD` are removed. | Every person starts on widgets chosen by what they may do. A layout saved with Edit dashboard keeps the status strip and headline figures until the person hides them. | Delete `CAPELL_WORK_FIRST_DASHBOARD` from your environment. People add the traffic chart and headline figures from **Add widget**. |
| The admin sidebar has four groups: Website, Design, Grow and Settings, plus a collapsed Developer group. | Packages keep their group choice, which is folded into the four. Reports have no group of their own: page reports open from the Pages list's More menu, site reports from Site health, and traffic reports sit under Grow. | Nothing, unless you documented the old group names. |
| Eleven settings with one sensible value are deleted, with a search box on Settings and an Advanced section on tabs that need one. | The stored values are deleted. Three change behaviour for a site that had switched them off, listed in the [changelog](https://github.com/capell-app/capell/blob/main/CHANGELOG.md). | Check the three changes in the changelog before you upgrade. |
| Redirects show only to people who may delete them, and to the super admin. Dashboard tools needs `View:DashboardToolsPage`. | The upgrade gives `View:DashboardToolsPage` to the Administrator role (the Administrator template on an embedded install). | Grant `View:DashboardToolsPage` to any custom role that should keep Dashboard tools, and `Delete:PageUrl` to one that should keep seeing Redirects in the sidebar. |
| `capell:install --remove-installer` and `capell:upgrade --remove-installer` are removed, as are saved install profiles (`--save-profile`) and the legacy `capell-installer.php_binary`, `composer_binary` and `admin_user` config fallbacks. | A site without Capell installed answers signed-in admins with a 503 page, not a redirect to `/install`. | Use `capell.process.*` (or `CAPELL_PHP_BINARY` and `CAPELL_COMPOSER_BINARY`) and `capell.install.admin_user` instead. |
| Users are added with Invite someone. The `/admin/users/create` page and `/admin/install-guide` are removed. | Their routes return not found. | Update bookmarks and any runbook that links to them. |

### Install options

<!-- prettier-ignore -->
| Removed option | Use instead |
| --- | --- |
| `--email`, `--name`, `--password`, `--user`, `--allow-demo-credentials` | `--admin-email`. A new account gets a generated password and the install ends with a one-time sign-in link. Later, `php artisan capell:user <email>` prints a sign-in link. |
| `--fresh`, `--fresh=force` | `--force`, which deletes all tables and data and is refused when `APP_ENV` is production. |
| `--customise`, `--sites`, `--languages` | The install asks only for the email. Use `--site-type` and `--site-name` for the rest. Sample content is one site and needs `--demo`. |
| `--minimal`, `--profile`, `--recommendation`, `--recommendation-action`, `--package-mode`, `--save-profile` | `--site-type`, or an explicit `--packages` list. |
| `--all-packages` | `--packages=all`. |
| `--spec`, `--publish` | `php artisan capell:site-spec-import <file> --overwrite-shared` after the install. To publish, run `php artisan capell:site-spec-import <file> --site=<id> --publish` again. |
| `--seed` | `php artisan db:seed --force` after the install. |
| `--developer-tooling`, `--no-boost-install` | `composer require --dev laravel/boost capell-app/agent-bridge`, then `php artisan boost:install`. |
| `--no-seed-default-data`, `--handoff-json`, `--update-app-url`, `--build-assets`, `--no-frontend-build`, `--clear-cache`, `--generate-sitemap`, `--install-welcome-route`, `--no-side-effects` | Gone. The install now does these by default, or `--url` and the environment decide them. The handoff is written to `storage/app/capell/install-handoff.json`. |
| `--role-users`, `--role-user-password` | Removed. The install no longer creates example role users. Add people with Invite someone, or run `php artisan capell:user <email> --create` for an administrator. |
| `--production` | An install with `APP_ENV=production` runs unattended. |
| `--table-prefix`, `--table-alias` | The `capell.database` configuration. |

### Roles

The migration runs as part of `capell:upgrade`. Custom roles are not touched, and rolling back and migrating again moves nobody twice.

In earlier releases, opening **Users** between the Composer update and `capell:upgrade` made the Author and Administrator roles at that moment. The upgrade removes such a role when nobody holds it, no page is restricted to it and its permissions are as Capell set them, and makes a missing default role again at the end. One that people already hold stays, with its people, and an Author role among them stays without **Publish**. A role of one of these names that you made yourself before this release is never removed. Until `capell:upgrade` has finished, **Invite user** offers only the default roles the site has.

<!-- prettier-ignore -->
| Before | After |
| --- | --- |
| Standalone: the role named by `capell.roles.admin` (default `admin`) | Administrator, with the permissions you left it. If an Administrator role is already there and somebody holds it, a page is restricted to it or its permissions were changed, the two are merged and the role keeps what both held. |
| Standalone: `editor` | Editor, unchanged. |
| Standalone: the role named by `capell.roles.developer` | Stays as a custom role with everything it held, and each person holding it gets the Show developer tools switch. |
| Embedded: `editor` | Author. |
| Embedded: `publisher` | Editor. |
| Embedded: `site_admin` | Administrator. |
| Embedded: `developer` | The Show developer tools switch, and Administrator on every site. |

Only a super admin can see and change **Show developer tools** on an account. On an embedded install the owner switches it on under **People**, or the host application sets `users.show_developer_tools` itself. An install that sets `CAPELL_ADMIN_ROLE` or `CAPELL_DEVELOPER_ROLE` is mapped only when its published `config/capell.php` still reads them under `capell.roles.admin` and `capell.roles.developer`, so update the published `roles` keys only after `capell:upgrade` has run. Authors and Editors no longer see the Sites screen, and an Administrator sees only the sites they run. A default role created by the upgrade, such as Author, receives once each package permission whose defaults name that role, and never gets back a permission an owner removed.

## Browser installer removed

The browser installer (`capell-app/installer`, the `/install` pages) has been removed. `php artisan capell:install` is the only install route. If your `composer.json` still requires `capell-app/installer`, remove the line and update in one go:

```bash
composer remove capell-app/installer --no-update
composer update 'capell-app/*' --with-all-dependencies
```

`--no-update` matters: without it Composer tries to update for the removal alone, with every other package held at its old version.

## Admin route ownership, export downloads and Livewire snapshots

This Admin update decides who serves a route, an export or an import from one fact recorded when each
is created, and refuses anything it cannot prove.

- **Routes.** As each route is added to the router it records its ownership: the panel whose route
  group registered it (Filament's panel groups, or Core's `AdminRouteProvenance::panel()` for Capell's
  own admin routes) with the domain it was registered on, public admin code (Livewire's endpoints, signed
  previews, Filament's global downloads), the host application's own route, or refused. `route:cache`
  stores the record, so serving reads it and never re-derives ownership. Refused with 503: admin code
  no panel registered; a route registered for a panel that is not installed, or for a panel served on
  its own domains without one of those domains; and a route given a panel's name, middleware or another
  domain after it was registered.
- **Package admin routes.** Register a package's panel routes inside the panel's route group
  (`$panel->routes()` or `$panel->authenticatedRoutes()`), not by naming them afterwards.
  `$panel->routes()` is Filament's unauthenticated group: OAuth callbacks, SSO redirects and custom
  sign-in controllers outside admin code keep serving guests unless they declare authentication.
  Panel-owned admin pages and controllers require the panel's authentication even in this group,
  including application and plugin subclasses of `Filament\Pages\SimplePage` or other Filament pages.
  The application's Volt pages registered in this group require it too.
  Filament's `Login`, `RequestPasswordReset`, `ResetPassword` and `Register` pages (and their subclasses)
  keep serving guests. Public framework endpoints keep their exemption only outside authenticated groups.
  Custom magic-link or OTP sign-in, invitation acceptance and SSO provider picker pages must explicitly
  declare guests. The boot log warns once per route-table signature and `capell:doctor`
  (`admin.routes.ownership`) lists pages that gain authentication and the remedy.
  Wrap only the guest pages in `AdminRouteProvenance::panel($id, ..., guests: true)` inside `->routes()`:

    ```php
    use Capell\Admin\Support\AdminRouteProvenance;
    use Illuminate\Support\Facades\Route;

    $panel->routes(static function (\Filament\Panel $panel): void {
        AdminRouteProvenance::panel($panel->getId(), static function (): void {
            Route::get('magic-link', \App\Filament\Pages\MagicLink::class);
        }, guests: true);
    });
    ```

    Guest declarations retain package middleware and skip the panel's sign-in.
    Routes that already authenticate retain that requirement even when middleware is excluded;
    exclusions that remove required security refuse the route with 503.
    A package route that the Capell admin serves outside Filament's pages registers through
    `AdminRouteProvenance::entrypoint()`, which places it under the admin path and on the admin domain
    and runs the admin panel's stack and sign-in. In an embedded install that is the panel Capell was
    added to, whatever its id is. Call it from a route file or a provider's `boot()`, not `register()`.
    `AdminRouteProvenance::panel($id, ...)` declares a different panel. Both declarations refuse requests until Capell has synchronised that panel;
    registering it with Filament alone is insufficient. `guests: true` skips sign-in for routes
    credentialed by a URL signature, while retaining package middleware.

- **Application routes.** Undeclared application or package routes under a non-root panel path are
  unclassified and refused with 503. Wrap application routes that deliberately share that path in
  `AdminRouteProvenance::host(static function (): void { ... })`. These declared host routes run their
  own middleware and are reported as collisions in the boot log and by `capell:doctor`
  (`admin.routes.ownership`). A `Route::livewire()` page is classified by its resolved component,
  rather than Livewire's page controller, and a `Volt::route()` page by its Volt component (class-based,
  functional or anonymous). A Volt page whose component cannot be found is refused. Application
  components keep serving as ordinary application
  routes, subject to the same panel-path rule. Pages, controllers and components in admin code still
  require panel ownership, including inside a host declaration; recorded ownership, panel names and
  panel middleware continue to protect panel routes.
- **Route cache.** A route cache built by an earlier release carries no ownership record. Ordinary
  application controllers and Livewire page routes serving application components keep serving outside
  panel paths. Filament sign-in pages require a verified page class and a synchronised panel; a sign-in
  route name alone grants no exemption. Livewire asset routes stored as closures in a route cache built by an earlier release are unclassified
  and refused until the cache is rebuilt. Livewire assets served from the live route table or a rebuilt
  cache are recognised normally. Other closures and unattributable admin
  actions are refused until the cache is rebuilt, and the application logs a critical error with the
  commands. An unverifiable cached action must be resolved by rebuilding the cache, rather than adding
  a name or URI exemption. `capell:upgrade` fails at the `capell-admin.route-cache-ownership` step and
  `capell:doctor` reports `admin.routes.ownership` while the cache is stale. Rebuild the route cache on
  every node with `php artisan route:clear && php artisan route:cache` (or `capell:runtime-refresh`) as
  part of the deploy, before the release takes traffic.
- **Export and import downloads.** Each export and import records the panel, host and port it was
  started on in `admin_transfer_origins`. Run the normal upgrade flow to migrate the table before
  serving requests. A download is served only by that panel, on that host and port. Exports and imports
  created before the upgrade, or in a panel that no longer exists or that Capell does not extend, are
  refused with a message asking the user to run the export or import again.
- **Livewire snapshots.** A Livewire update must carry the signed record of the route that rendered
  the component, so components rendered before the upgrade answer "page expired" and reload. Open
  admin tabs need one reload. `capell:upgrade` runs the
  `capell-admin.livewire-snapshot-rendering-routes` step, which, when the HTML cache package is
  installed, checks the edge purge configuration (`capell:html-cache:edge-purge:verify`) and then
  regenerates every stored page in the upgrade process (`capell:html-cache:clear --process`), purging
  each page from the edge as it is written. If either command fails, the step fails the upgrade with the
  command output and the commands that finish the refresh: run
  `php artisan capell:html-cache:process-stale` until it reports no failures, then
  `php artisan capell:html-cache:edge-purge:verify`, and run the upgrade again. Run `capell:upgrade`
  against the new release before switching traffic to it, as described in
  [Deploys and cache refresh](deploy-and-cache-refresh.md#refresh-public-html-in-the-right-order).
  Static export manifests record their Livewire version. If the configured export
  directory contains an older or unstamped export, `capell:frontend-upgrade` clears
  the version stamp and withdraws its HTML under the export lock, warns and continues.
  This prevents the web server from serving old snapshots while allowing the upgrade
  to run before the release switch. After switching, run `capell:generate-html`
  without site or URL filters from the new current release. Only a successful
  complete export records the installed version and clears the publication gate;
  a page that fails to render leaves the export stale, without failing the upgrade.
  Complete regeneration of a stale export removes every obsolete `.html` file under
  the export root, including foreign HTML Capell did not generate. Use a dedicated
  export directory; non-HTML assets are kept.
  Gate external export publication with `capell:generate-html --check` and replace
  the complete externally hosted copy; Capell cannot withdraw previously uploaded
  exports. Filtered generation and `--check` still fail while the export is stale.
  The generator refuses to write from a release other than `current` when a
  deployment symlink exists.

## Admin upload ownership registry

This Admin update adds `admin_upload_grants`; it does not alter existing content
or media tables. Apply the additive migration **before enabling upload edits on
any node running the new code**, and before enabling its scheduled prune command.
All application nodes must share the registry's default database connection. The
registry honours the configured database table prefix and works with transient
cache stores, including `array`.

Use the normal Capell upgrade flow to publish and run package migrations.
Direct `capell:admin-install` also publishes and runs the
Admin schema. Vendor publication with `--tag=capell-admin-migrations` keeps the
same canonical migration filename as the package publisher; migrate it before
serving requests if publishing manually. For a
staged deployment, run `php artisan capell:upgrade --force` against the new release
while upload editing is paused, then switch application nodes to the new release and resume editing. Existing cache-backed
retry grants are not migrated: complete or re-upload pending unsaved uploads
before the switch. Persisted content paths remain valid.

Keep Laravel's scheduler running: `capell:admin-prune-upload-grants` removes a
bounded batch of abandoned expired grants hourly, with additional bounded pruning
when grants are issued. See [upload ownership](../../packages/admin/docs/upload-ownership.md)
for isolation, expiry and cleanup behaviour. Rolling code back can leave this
additive table in place; dropping it discards all pending retry grants.

## Admin authorisation and domain claims

Review custom roles when deploying the authorisation update. Inline creation of
Blueprints, Themes and Languages now requires the corresponding `Create:Blueprint`,
`Create:Theme` or `Create:Language` permission; page editing alone does not grant it.
Inline edits require their resource's update permission. Site and Layout bulk
restoration and permanent deletion require `RestoreAny:Site`, `ForceDeleteAny:Site`,
`RestoreAny:Layout` and `ForceDeleteAny:Layout` respectively. Site replication also
requires `Replicate:Site`, site access and permission to create sites. Individual
record checks continue to apply to bulk actions. Preserve deliberate restrictions
when updating custom roles; do not grant every permission to restore old UI access.
Explicit host policies for a model or its ancestors take precedence over Capell's
default policies.

Dashboard tools now needs `View:DashboardToolsPage`. The upgrade gives it to the
Administrator role (and the Administrator template on an embedded install; see
[Upgrading to 1.0.92](#upgrading-to-1092)); grant it to any custom role that should keep the page.

Menus are site structure and now start at Site admin. On an embedded install the
Editor and Publisher templates lose Menus on upgrade, because templates are not
stored per install. To give it back, assign those people the Site admin template,
or on a standalone install grant `ViewAny:Navigation` and `View:Navigation` to the
role. Standalone installs keep any menus permission their editor role already has.

Every site now has three default roles: Author, Editor and Administrator. The upgrade
moves people onto them. On a standalone install the `admin` role becomes
`administrator`, `editor` stays, and anyone holding `developer` keeps that role as a
custom role and gets "Show developer tools" switched on. On an embedded install
the Editor, Publisher and Site admin templates become Author, Editor and
Administrator, and Developer becomes Administrator on every site with the developer
tools switched on. A published `config/capell.php` that still lists the old `roles`
keys should be updated to `super_admin`, `administrator`, `editor` and `author`.

Administrator also receives, once, each permission the upgrade gives Author or Editor,
such as those for page addresses, and each one an installed package ships for them.
With Blog that is viewing, creating and updating articles; with Layout Builder, viewing
layouts and editing their content. The upgrade output lists what was added. If you later
take one away from Administrator, upgrades do not give it back. One you took away before
this upgrade may be given back this once, so check the list. A package permission you had
already taken from both Author and Editor is not added.

Run the Core migrations before accepting domain writes or site restorations. The
`site_domain_claim_locks` table contains a seeded mutex row used by domain saves,
individual restores and site cascade restores in the same database transaction.
Do not delete that row. All origins share this lock because a wildcard scheme or
host can overlap a more specific claim. An inaccessible site's origin cannot be
claimed by choosing another path; refused cascade restores leave the entire
batch deleted. Trusted integrations that write domains must use model saves or
the restore action, rather than bulk SQL updates that bypass model guards.

Marketplace install, update and licence mutations now enforce the extension
management permission at their web entry points. These guards do **not** cancel
operations already queued before deployment or before a role was revoked. Review
and explicitly cancel pending operations through the owning queue/operation
workflow if they must not run, and restart workers onto the deployed code.

## Installer account collisions and Marketplace update safety

Creating a primary installer account now rejects an email address that already
belongs to an account. To use that account, select the existing user by ID instead
of submitting it as a new user. Starter users whose email addresses already exist
are skipped; installation does not change those accounts' passwords, email
verification or roles. Failed creation and initial email verification roll back
together on the configured user model's database connection, so creation can be
retried without leaving an unfinished account that collides with the retry.

Marketplace updates must use constraints that allow only versions newer than the
installed version. This is checked again under the Composer operation lock before
execution or deployment publication, including for attempts persisted before this
upgrade and retries. An attempt that was safe when acquired can therefore fail if
another operation has since advanced the installed version. Request a fresh update
authorisation for the current installation; retrying the same unsafe constraint
does not bypass the check. These changes require no schema or stored payload
migration.

### Install verification

Marketplace acquisition runs Composer without plugins or scripts, then checks the requested package and new or version-changed dependencies before lifecycle work, migrations and provider activation. This does not isolate Composer's own execution or prevent other processes observing the changed vendor tree before verification.
A failed check stops the operation and restores Composer state. See [install verification](../packages/extension-lifecycle.md#install-verification) for policy and recovery guidance.

## Theme and application views

Public pages now read the live theme's own views. Before, a theme could be live while its views were ignored. For every `capell::` view, the first match in this order is shown:

1. views your application adds with `View::prependNamespace('capell', …)`, `View::addNamespace('capell', …)` or `resources/views/vendor/capell`
2. `resources/themes/<theme key>` in your application
3. the live theme's `resources/views`, then its parent themes'
4. views from other packages, then Capell's own

View files that were ignored can therefore start to show. Before you upgrade, list the ones your application holds:

```bash
find resources/themes resources/views/vendor/capell -name '*.blade.php' 2>/dev/null
```

Files under `resources/themes/<theme key>` count only for sites whose live theme has that key. If you maintain a theme package, also list its `resources/views`. Each file whose path matches a `capell::` view replaces that view: `resources/themes/acme/components/footer/index.blade.php` replaces the footer. Move or delete the ones you do not want. After the upgrade, open the pages that use the rest and check them.

A view inside a Composer package counts as that package's, even when the package lives in your repository, so it comes below the theme. To override a theme's view, keep the file in your application or in a [child theme](../packages/creating-custom-themes.md#public-theme-views).

## Descriptions and summaries are plain text

`summary` and `meta_description` of a page's translation used to hold coded characters when Capell made them from the text of the page, such as `&amp;` for `&`. They now hold the characters themselves. So does `ExtractTextContentAction` when it is called with `decode: true`.

**If your theme or application prints either of them raw, with `{!! !!}`, change that to `{{ }}` before you upgrade.** Words that a writer typed as text can spell out a tag, and a raw print would hand that tag to the browser. Look in your theme, your application and your published views:

```bash
grep -rnE '\{!!.*(summary|meta_description|metaDescription)' resources
```

If you maintain a theme package, search its `resources/views` as well. In JavaScript or a JSON block, use `@json` or `Js::from()`. Remove an extra `html_entity_decode()` around either value. The themes and extensions that come from Capell already print them with `{{ }}`.

## The footer line follows the name of the site

The installer used to write the name itself into the line at the bottom of every page. The upgrade puts `:name` in its place, and only in a line that is exactly the one the installer wrote. Visitors then read the business name from the Site screen, or the title of the site when there is no business name. A line that somebody wrote stays as it is. To use other words, change **Footer copy** on the Site screen.

Update every Capell package in one step, as in the [standard flow](#standard-flow), so that the theme knows which name to print. This release does not install beside Theme Foundation 1.0.65 or earlier, which would print `:name` itself. A theme that has its own footer view must fill in `:name` and `:year` itself, and escape the name.

If the site keeps [stored pages](web-server.md), clear them after the upgrade, because they still hold the old line:

<!-- capell-docs-commands: optional-package -->

```bash
php artisan capell:html-cache:clear --process
```

## Admin view escaping fixes

If your application overrides Capell Admin Blade views under
`resources/views/vendor/capell-admin`, port the escaping changes from these
package views into your overrides when upgrading:

- `components/forms/site/site_domain_item_label.blade.php`
- `components/forms/slug-input.blade.php`
- `components/tables/columns/language-flags.blade.php`
- `components/tables/columns/locale-flags.blade.php`

Use escaped Blade attributes for the slug input's `placeholder` and `autocomplete`.
For flag tooltips, pass `e($language->name)` (or the equivalent related language
name) to `x-tooltip.raw` and retain the flag renderer's attribute escaping. Both
layers are required: the browser decodes the attribute before the tooltip renders
its value as HTML. Keep names unchanged in storage and escape them at rendering
boundaries. Package updates do not replace application view overrides; compare
each override with the updated package view rather than overwriting customisations.
The upgrade dry run lists published Admin views that differ from the installed
package and views whose upstream file cannot be compared. Differences may be
intentional; review them for upstream security and behaviour changes. An
unavailable package view directory is reported as unknown.

## Frontend resource graph breaking change

The legacy asset manifest, Mix adapter, build-asset/npm vendor subtypes, loose resource builders, contributor contract, and renderer contract have been removed. Follow the [Frontend Resources upgrade guide](../../packages/frontend/docs/frontend-resources.md), add `capellViteInputs()` to the application Vite input array, run `php artisan capell:frontend-after-install`, and apply the reviewed plan explicitly.

After upgrading Frontend, republish `capell-frontend-assets` (or the conventional `laravel-assets` tag) so `/vendor/capell-frontend/stylesheet-recovery.js` exists. The runtime is inlined by default; an enforced `script-src` must include `StylesheetRecoveryRenderer::cspHashSource()`, and an upgrade that changes the runtime changes that hash, so rebuild cached or exported HTML and update the hash together. Hosts that cache HTML across deployments must also adopt the [release-safe Vite asset contract](../../packages/frontend/docs/server-config.md#release-safe-vite-assets) before enabling long stale-serving windows.

![Capell upgrade page](../images/generated/admin/upgrade-page.png)

Capell ships with a single upgrade entry point: `php artisan capell:upgrade`. Every operation is idempotent — re-running it is always safe.

Capell 1.x treats upgrades as durable operations. The CLI command remains the stable contract, but admin-triggered upgrades are tracked in the database, run through the queue when safe, and fall back to exact manual server commands when background work is not available.

## Stored public view selectors

Register existing custom layout masters and shells through `LayoutViewRegistry`, and theme headers, footers and logo views through `ThemeChromeRegistry`, before deploying this upgrade. Model saves reject unregistered selectors, and the Blade renderer and Livewire page entry point return a generic 404 for invalid stored layout or theme selectors.

Site `logo_blade_view` metadata also requires `ThemeChromeRegistry::registerLogo()`, including values inherited from Blueprint metadata. Public headers omit unregistered logo views; they do not render arbitrary existing views. The built-in `brand.capell-logo` remains registered and `false` still disables the logo view. Stored metadata is not rewritten. Load registrations in HTTP, CLI, job and import runtimes; see [trusted view registration](../getting-started/building-pages.md).

## Admin Upgrades

In the Capell admin, open the account menu at the top right and choose **Tools → Upgrade Capell**. The page shows the installed Capell version, links to these docs, explains the upgrade safety rails, and exposes three actions:

- **Check now** reads the newest version of each installed Capell package from Packagist, the public list Composer uses, and stores the answer locally. It asks first when the weekly check is off. With `CAPELL_UPDATE_API_ENABLED=false` the button is not there and nothing is sent.
- **Preview changes** creates a dry-run upgrade operation. If the server can run queue jobs safely, Capell queues it. If not, Capell records a manual-required operation and shows the exact command.
- **Run safe update** creates a production upgrade operation. It follows the same queue-first/manual-fallback path.

Manual commands stay visible at all times:

```bash
php artisan capell:upgrade --force --no-clear-cache --dry-run
php artisan capell:upgrade --force --no-clear-cache
```

When there are updates, the dashboard also shows **Review upgrades**, which opens this page.

## An Author role that can only change page addresses

An earlier upgrade could create the Author role with nothing but the permissions for page addresses, so Authors could not open pages or media. A site without an Author role now gets the full one. The upgrade never changes an Author role that is already there, because it cannot tell whether someone chose those permissions. When yours holds only page addresses, the upgrade output says so. If you did not set it up that way, open **Roles**, edit **Author** and choose **Reset permissions**.

## Recently deleted is gone

Pages, Media, Layouts and Sites now restore from their own lists: choose **Only deleted records** in the list's filter, or follow the link in the message after a delete. There is nothing to do. A bookmark to `/recently-deleted` in the standalone admin opens the deleted pages. Who may restore is still decided by the restore permission of each kind of record, such as `Restore:Page`. The old `View:RecentlyDeletedPage` permission no longer does anything, and a role that still holds it needs no change.

Pages whose type says they may not be deleted, such as **Page not found** and **Maintenance**, can no longer be deleted in the admin. The setting was stored in the type's `meta` but never read there, so this applies to existing sites as well, without a migration. To allow it for a type of your own, set `deletable` to `true` in its `admin` data. A copy of such a page can be deleted as long as an older, published page of the same type serves the site in the same languages; `deletable` set to `false` in `admin` protects copies too. One that was deleted earlier, or together with its site, is in the list of deleted pages: it can be restored, or permanently deleted by somebody who may do that. This also holds for `deletable` set to `false` in `admin`, which used to stop a permanent deletion as well.

Code of your own that uses `RecentlyDeletedPage`, `PageEnum::RecentlyDeleted` or `ListRecentlyDeletedRecordsAction` must stop doing so.

## An Author role that can publish

Authors write, and an editor publishes. An Author role that already has **Publish** ticked for pages keeps it when you upgrade, because someone may have chosen that. Changes made with it to live pages, and to the pictures on them, reach visitors at once. The upgrade output names the role when this is so.

To have an Author's changes wait for an editor, open **Roles**, edit **Author** and choose **Reset permissions**. It also puts the rest of the role back to Capell's defaults. What the three default roles can do is fixed on that screen. In a role of your own, untick **Publish** for pages.

## Package permissions for Authors and Editors

A package can add a permission to the Author or Editor role. `php artisan capell:upgrade` gives the same permission to Administrator, so run it whenever you install or update a package. Until it has run, an Administrator may do less than an Editor, and so cannot change an Editor's account. **Reset permissions** on the Roles screen keeps a permission the role holds from a package, and never adds one. Administrator also keeps any package permission that Editor or Author still holds. A permission an owner added by hand goes, unless a package lists it without saying which roles it is for.

An upgrade gives each of these permissions once. A permission somebody took from a default role on the Roles screen of an earlier release stays away: the upgrade reads the changes to the role in the activity log, also for a site made before Capell noted what it gave. Some rights had no tick box on that screen, for example going back to earlier versions of a page, and saving a role there dropped them. The upgrade gives those back. Where your site had published Capell's settings for Shield, or listed such a right there itself, the screen had a tick box for more of them, for example which roles may see a page, and what was taken away there stays away. Where that log is switched off, or was cleared and no longer goes back to the time of the role, the role gets only permissions that are new to the site. If the site no longer has a permission of Capell's own that an upgrade gives to Editor or Administrator, the upgrade makes it again and gives it to that role by the same rules. **Reset permissions** gives it Capell's own defaults again. A permission from a package that was left away can be given in a role of your own.

An Administrator also needs permission to edit people. On a site first installed with 1.0.91 or earlier the role may not hold it, and the upgrade does not add it. A super admin can add it with **Reset permissions**, which gives the role its current defaults and removes anything else added by hand.

The upgrade does not change a role your site made itself. Someone whose own role is a site-made administrator role cannot change an Editor's account until a super admin adds the new permission to that role, or gives them the Administrator role as well. If the Roles screen does not list the permission, use the second way. See [who can change whom](../admin/users-and-roles.md#who-can-change-whom).

Publishing Studio adds roles of its own, such as Workspace editor (`workspace_editor`) and Page reviewer (`page_reviewer`). An Administrator who does not hold those permissions cannot change the account of someone with one of these roles. A super admin can change it, or can give the Administrator the same role on that site with **Give site access**, and then the Administrator can.

If your site has no super admin, someone with command-line access can make one. For a new account, run `php artisan capell:user you@example.com --create`. It needs sign-in links to be on (`CAPELL_ADMIN_LOGIN_LINKS_ENABLED`). For an existing account, follow [Admin access](troubleshooting.md#admin-access), which uses `php artisan shield:super-admin`. A super admin can open every site and every setting, so choose the person who owns the installation.

## Durable Operation Tracking

Upgrade state is split between two responsibilities:

| Table                       | Purpose                                                                                                                                                                                                    |
| --------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `capell_upgrade_runs`       | One row per upgrade operation: queued, running, succeeded, failed, or manual-required. Stores user, options, stage, failure reason, manual commands, readiness warnings/errors, and a safe output excerpt. |
| `capell_upgrade_run_events` | Append-only timeline for readiness checks, queue decisions, phase changes, warnings, errors, success events, and safe output excerpts.                                                                     |
| `capell_upgrade_log`        | Step/version ledger only. Keeps `UpgradeStepContract` outcomes and package version snapshots.                                                                                                              |
| `capell_upgrade_locks`      | Database-backed mutual exclusion for upgrades and rollbacks. Names the process that holds it, so the next upgrade on the same server replaces the row of a killed one at once.                             |

Do not use `capell_upgrade_log` for queue state or admin operation status. A run can fail before a step writes to the ledger, and an admin needs to see that failure even when no upgrade step reached the log.

CLI/manual runs also write durable runs when the run tables exist. That gives operators a consistent history whether an upgrade was started from the admin panel, a queue worker, a deployment script, or an SSH session.

## Readiness Checks

Admin upgrades never execute inline in a web request. Before queueing, Capell checks:

- queue driver is not `sync`;
- upgrade operation tables exist;
- database queue table exists when the database queue driver is active;
- the upgrade coordination lock is available;
- migration lock path is writable;
- database connection is available;
- installed packages that still declare a legacy `commands.upgrade` command whose command is registered (a warning: move it to an upgrade step). A declared command that is not registered is skipped by the run and not reported.

If any blocking check fails, Capell creates a `manual_required` run. The admin page shows the warnings/errors, keeps the manual commands visible, and does not try to run the upgrade through the web process.

If the new operation tables are not installed yet, the admin cannot record a durable run. In that bootstrap case it shows manual fallback and the CLI remains the source of truth:

```bash
php artisan capell:upgrade --force --no-clear-cache
```

## Update And Security Notices

See [Security weakness scans](security-weaknesses.md) for scheduled posture checks, findings and approved automatic remediation.

Capell shows WordPress-style notices without letting the browser run Composer. The site stores the latest answer in `marketplace_update_advisory_snapshots`, and renders that local snapshot on the Upgrade page.

An answer comes from one of two places. Neither is asked until you have agreed:

- **Packagist**, the public list Composer uses, once a week when **Look for new versions of Capell** is on in **Settings**. It is off on a new site. Packagist sees the names of your Capell packages and your server's IP address, not your site's address. It knows versions, not advisories.
- **The Capell Marketplace**, once a day, on a site you have connected to a Capell account.

[What a site sends by itself](outgoing-requests.md) lists every such request.

The Marketplace heartbeat sends:

- the verified marketplace `instance_id`;
- the local `webhook_url` and `app_url`;
- the installed Capell version;
- official `capell-app/*` Composer package names, slugs, and versions.

The marketplace returns:

- normal update notices for latest safe releases;
- bug advisories that match installed package constraints;
- security advisories that match installed package constraints;
- release notes and upgrade guide links where available.

Security advisories appear before bug advisories and normal updates. High and critical security advisories also surface as a persistent dashboard notice until the next successful check shows the affected package is no longer vulnerable.

Normal update notices may be dismissed temporarily. High and critical security notices cannot be permanently dismissed while the installed version remains affected.

Composer remains manual in Capell 1.x on purpose. Capell tells owners what needs upgrading and gives the suggested Composer command, but package updates still happen through your normal deploy workflow:

```bash
composer update 'capell-app/*' --with-all-dependencies
php artisan capell:upgrade --force
```

For an extension of another maker, the command names that extension beside `'capell-app/*'`, because the newer extension can need a newer Capell.

## Version-specific steps

The dry run reads the last successful Core version snapshot and the installed
Composer Core version, then prints the steps for releases after the snapshot up
to and including the installed version. If either version is unavailable or is
a development version, the range is unknown and needs manual review. Keep these
sections aligned with the packaged `packages/core/resources/upgrade-guide.md`;
the packaged copy is used by installed split packages.

### v1.0.0

- Back up the database, environment and storage, and test the restore before deployment.
- Update the foundation packages together, then run `php artisan capell:upgrade --dry-run` and `php artisan capell:upgrade`.

## Upgrading an embedded install

This applies when Capell runs inside your own Filament panel (`CAPELL_PANEL_MODE=embedded`). Capell does not copy or run Core's and Admin's migrations that change your roles and permission tables, or that rebuild your users table, link it to Capell's tables or rewrite its rows. It still adds its own columns to users, such as `bio`, `dismissed_hints` and `last_signed_in_at`. An upgrade from before this rule may have copied some of them into `database/migrations` and then stopped. Capell leaves those files where they are and does not run them, but a plain `php artisan migrate` would.

Before you run `php artisan migrate` yourself, run `php artisan capell:doctor`. It names any of these files that are present and have not run. Delete the ones it names from `database/migrations`:

- `2026_05_10_190832_19_add_team_id_to_permission_tables.php`
- `2026_05_10_190832_20_create_page_role_restrictions_table.php`
- `2026_05_10_190832_22_add_preferred_admin_language_to_users_table.php`
- `2026_07_23_000002_enforce_global_permission_team_uniqueness.php`
- `2026_10_29_000002_repair_ancillary_user_columns.php`
- `2026_11_13_000002_clear_unused_default_roles.php`
- `2026_11_14_000001_grant_publish_page_where_update_page_is_granted.php`
- `2026_11_14_000002_keep_a_new_author_role_without_publish.php`
- `2026_12_02_000010_add_first_sign_in_columns_to_users_table.php`
- `2026_12_10_000001_grant_recently_deleted_where_restore_page_is_granted.php`
- `2026_12_10_000030_move_standalone_roles_to_the_three_default_roles.php`
- `2026_12_21_000010_drop_stale_permission_pivot_primary_keys.php`
- `2026_12_30_000020_index_the_columns_the_permission_library_looks_up.php`

Keep these files on a standalone install, where Capell needs them.

### Your own Users and Roles screens

If your panel has a Users or Roles screen of its own, your policy for its model decides who may use it. Earlier releases put Capell's policy there instead, which let in only Capell's Administrators. While your application has no policy for the model, an upgraded install keeps that rule, so nobody gains access by upgrading. `php artisan capell:upgrade` and `php artisan capell:doctor` name the models this applies to.

- To decide for yourself, add a policy, for example with `php artisan make:policy UserPolicy --model=User`. Capell then steps aside.
- To have no policy, set `CAPELL_REFUSE_ACCOUNTS_WITHOUT_POLICY=false` in every environment. Filament then opens the screen to everybody who may enter the panel. If you published `config/capell-admin.php` before this setting existed, also add `'refuse_accounts_without_policy' => env('CAPELL_REFUSE_ACCOUNTS_WITHOUT_POLICY', true)` to its `embedded` section.

HTML Cache, Layout Builder, Payments and Publishing Studio have migrations of their own that used to grant permissions in your tables. In an embedded install their current releases leave your tables alone. If a migration of this kind has already run, upgrading does not undo it.

### Records your application stored as "User"

Your application stores its people under the name of their model, such as `App\Models\User`, in columns like `model_has_roles.model_type`. Capell 1.0.92 to 1.0.99 changed that name to `User` while they were in your panel. Capell now leaves the name alone, so the roles your application gave before are found again.

`php artisan capell:upgrade` changes the name in Capell's own tables and in those of its extensions, so what they stored about somebody is found again: portal accounts, notes, approvals, comments and access tokens, for example. Run it before people sign in again, because until then extensions do not find those records. It can run again safely, and `php artisan capell:upgrade --dry-run` names the columns and counts the rows first. If something is there twice, once under each name, the older one is kept with its content, everything that belonged to the newer one is moved to it, and the output says so. A block, a suspension or an opt-out on either of them is kept. If an extension was off during the upgrade, `php artisan capell:doctor` names what it stored under the earlier name once it is on again, and `php artisan capell:upgrade` brings that back. To go back to the earlier release afterwards, restore the database backup you made before the upgrade.

Your application's own tables are yours, and Capell does not change them. Roles, notifications, tokens, files or activity your application stored while one of those releases was installed have the name `User`, and your application no longer finds them. Somebody your application made an administrator in that time, for example, does not have that role after the upgrade until you run the statement below. `php artisan capell:upgrade` and `php artisan capell:doctor` name the columns and count the rows in Laravel's, Spatie's and Sanctum's tables: roles and permissions, notifications, tokens, `media.model_type`, `activity_log.causer_type`, `activity_log.subject_type` and tags. If you have tables of your own that point to people with a type and an id, look in those as well. If a person got the same role again in the meantime, delete the double first. Then, after the upgrade and with a backup, run this for each column. Use the name your application uses for its people, which the doctor gives: the short name if your application has one in `Relation::morphMap()`, otherwise the class of the model.

```sql
UPDATE model_has_roles SET model_type = 'App\\Models\\User' WHERE CAST(model_type AS BINARY) = 'User';
```

That is for MySQL and MariaDB. The cast matters there: without it they take `user`, which can be a correct short name, for `User`. PostgreSQL and SQLite tell the two apart and take single backslashes:

```sql
UPDATE model_has_roles SET model_type = 'App\Models\User' WHERE model_type = 'User';
```

### Capell's owner

Somebody with the Administrator role on every site and developer tools switched on is Capell's owner. They now open every Capell screen, add sites, and give roles under **People**. Before you upgrade, check who has both. To keep somebody from this, switch their developer tools off or give them the role on single sites. Somebody who has developer tools on and no role left is listed at the foot of **People**.

## Why this future-proofs installs

Capell treats upgrades as part of the product, not a pile of release-note errands. Composer remains the source of truth for installed versions, while `capell:upgrade` provides one repeatable operation that packages can plug into.

- **One visible entry point.** Admins can use the Upgrade page; deploy scripts can use the same command.
- **Package-aware by default.** Core and approved packages publish their migrations, run their upgrade commands, and record their versions through the same pipeline.
- **Safe to retry.** Upgrade steps are idempotent, logged, and only considered applied after their data changes and success row commit together.
- **Auditable later.** The ledger records step outcomes and version snapshots, so future maintainers can see what happened without reverse-engineering deploy logs.

## What `capell:upgrade` does

`capell:upgrade` takes the database-backed `capell:upgrade` coordination lock for its
entire duration, so concurrent runs against the same database fail fast even when
application nodes do not share a cache. During the first upgrade from a version that
predates `capell_upgrade_locks`, it falls back to the configured cache lock until the
new table has been migrated. It then executes these phases:

1. **Version audit.** Compares Composer's installed versions against the last-known values in the `capell_upgrade_log` table. Flags new packages, removed packages, and downgrades. Downgrades abort unless `--force-downgrade` is passed.
2. **Migrations.** Publishes pending schema migrations into `database/migrations/` and settings migrations into `database/settings/`, then runs `migrate --force` and `settings:migrate --force`. Already-applied migrations are skipped by Laravel's and Spatie's own tracking.
3. **Package requirements.** Rechecks the current `capell.json` requirements of every enabled package, including transitive requirements added since installation. The entire requirement closure is validated before migrations or lifecycle writes; installation and enabling happen after migrations so lifecycle hooks can use the updated schema. A non-interactive run installs or enables available first-party Capell requirements in dependency order. Missing source, third-party requirements, interactive runs and failed, quarantined or entitlement-blocked requirements fail with the dependent package and requirement named. An already installed, disabled requirement is enabled without rerunning its install lifecycle. This check also applies to partial upgrades; skipping the migration phase does not suppress a new requirement's own install migrations. The CLI dry run reports unmet requirements without changing their state and returns exit 0 when the report is generated successfully; its warnings still describe upgrade readiness.
4. **Upgrade steps.** Each registered `UpgradeStepContract` is evaluated against the current `UpgradeContext`. Pending steps (not yet successfully applied, `shouldRun()` true, dependencies satisfied) run in priority order. Step body + log write happen atomically in one DB transaction.
5. **Upgrade tasks.** Each `UpgradeTaskContract` tagged `capell.upgrade-tasks` runs on every complete upgrade, after the steps. Admin uses one to regenerate Shield permissions, add new Capell permissions to existing roles without removing custom ones, and rebuild Filament's cached components and assets. Use a task for work that must repeat on each upgrade and a step for a change applied once. A failed task fails the upgrade before the version ledger advances. Dry runs and partial runs (`--only-migrations`, `--only-steps`) skip tasks.
6. **Per-package commands.** Each `$package->getUpgradeCommand()` (e.g. asset publishing) is invoked for backward compatibility. These legacy manifest commands still run, but Capell records warnings and operation events so packages can migrate to tagged upgrade steps.

Finally, the current Composer versions are recorded as `type=version_snapshot` rows in the log for audit.

Deployment scripts should pass `--no-interaction` explicitly when automatic requirement reconciliation is needed; `--force` alone only skips confirmations. Core does not download missing requirement source during an upgrade. Before enabling an installed, disabled requirement, Capell publishes and runs its declared pending migrations, which are excluded from the normal enabled-package pass, without rerunning its install command. `capell:doctor` reports enabled packages whose runtime is blocked by unmet requirements, and installed-runtime activation logs the skipped package and requirement.

## Ledger table

Upgrade step and version ledger state lives in `capell_upgrade_log`. Each row has:

- `type` = `step` or `version_snapshot`
- `key` = step id, or composer package name
- `status` = `success` | `failed` | `skipped` | `rolled_back` | `superseded` | `recorded`
- `meta` (JSON) = duration, output, versions, dependencies, etc.

You can audit upgrades with plain SQL — no joins required.

## Flags

| Flag                           | Purpose                                                                                                     |
| ------------------------------ | ----------------------------------------------------------------------------------------------------------- |
| `--dry-run`                    | Print the plan; make no changes                                                                             |
| `--strict`                     | With `--dry-run`, fail on unmet requirements, invalid manifest declarations or version-ledger discrepancies |
| `--force`                      | Skip interactive confirmations                                                                              |
| `--force-downgrade`            | Proceed even if Composer is older than the log says                                                         |
| `--force-step=ID` (repeatable) | Re-run a specific step                                                                                      |
| `--skip-migrations`            | Don't publish/run migrations                                                                                |
| `--skip-steps`                 | Don't run upgrade steps                                                                                     |
| `--only-migrations`            | Run only the migrations phase                                                                               |
| `--only-steps`                 | Run only the upgrade-steps phase                                                                            |
| `--no-clear-cache`             | Skip the cache-clear menu                                                                                   |
| `--caches=`                    | Caches to clear after upgrade: `all`, `page`, `config`, `views`                                             |

## Rollback

Steps that implement `rollback()` can be reverted. Replace `<step-id>` with the recorded step ID:

```bash
php artisan capell:rollback --step='<step-id>'
```

Writes a `rolled_back` row, then marks the original `success` row as `superseded`. Re-running `capell:upgrade` will re-apply the step.

## Source of truth

- **Composer** is authoritative for "what version is installed right now" (`Composer\InstalledVersions::getPrettyVersion()`).
- **`capell_upgrade_runs`** answers "what happened to this operation?"
- **`capell_upgrade_run_events`** answers "what did Capell report while the operation moved through readiness, queue, migration, step, legacy-command, version-ledger, and cache-clear stages?"
- **`capell_upgrade_log`** (type `version_snapshot`, status `recorded`) is an audit trail — written at the end of each successful upgrade. Use it to answer "what version did we upgrade from?"
- **`capell_upgrade_log`** (type `step`, status `success` and not `superseded`) answers "which steps are currently applied?"

## Retention

`capell_upgrade_runs` and `capell_upgrade_run_events` are append-only operational records. Capell v1 does not prune them automatically. Keep successful dry-run records for at least 30 days, successful production records for at least 180 days, and failed/manual-required records until an operator has reviewed or exported them.

A normal dry run returns success when the report is generated. Add `--strict` to return a failure for actionable findings; a migration table or version history that cannot be read is reported as a warning and does not itself fail strict mode. Two kinds of missing version are notes, not findings: a new site has no version history until its first upgrade, and a package added since the last upgrade is recorded by the next one. When the last full upgrade failed or never finished, the missing versions are findings, and the report says to run the upgrade. The report lists the version changes and the migrations that will run. It does not check that a backup exists or that a migration can be reversed, and it does not list upgrade steps, because only running their code can say which are needed.

## CI / automated deploys

```bash
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
php artisan capell:upgrade --force --no-interaction
npm ci --no-audit --no-fund
php artisan capell:frontend-after-install --apply --no-interaction
php artisan capell:runtime-refresh --no-interaction
```

This is the same order as [Deploy recipes](deploy-recipes.md), which explain each step and give the Deployer, Forge and Ploi versions. Generated frontend CSS is not kept in Git, so a deploy that skips the `npm ci` and `capell:frontend-after-install` lines fails Capell Doctor.

Keep downgrade protection enabled for ordinary deploys. Pass `--force-downgrade` only when deliberately applying an older Composer version. `--force` skips confirmations; `--no-interaction` also enables automatic reconciliation of available first-party requirements.

Use `--no-clear-cache` only when the deployment pipeline clears and rebuilds its runtime caches afterwards. With optional HTML Cache installed, follow the [stale public HTML refresh procedure](troubleshooting.md#published-pages-still-show-old-content) before purging an edge cache. `php artisan optimize` alone does not refresh public HTML.

Exit code is `0` on success, `75` when another upgrade holds the lock, and `1` on any other failure (including a downgrade without `--force-downgrade`).

## Pre-upgrade checklist

- Steps 1 and 2 of the [standard flow](#standard-flow): a backup you can go back to, and maintenance mode.
- Run in staging first.
- Use `--dry-run` in CI before applying.

## Troubleshooting

**"Another upgrade is running"** or **"Another upgrade holds the lock"**: the message names the process, its server and since when, and what to do.

- An upgrade that was killed on the same server does not stop the next one, which starts at once.
- If the upgrade still works, or a program it started does, wait until it has ended. It keeps the lock however long it takes.
- If the database still works on the last change of a killed upgrade, try again a few minutes later.
- If the upgrade ran on another server or in another container, nobody can see from here whether it still runs. The lock then ends 25 minutes after it was taken. If you know that the upgrade is gone, run the command from the message, `php artisan capell:upgrade --free-lock=<id>`, and then the upgrade. Two upgrades at once can damage the database, so look at the other server first.

On a server where PHP cannot read which start of the system it runs in, such as Windows, the same 25 minutes count. During the one-time upgrade from a version without the lock table, the lock is in the configured cache and ends by itself as well.

**Admin shows manual required** — check the readiness timeline on the Upgrade page. Common causes are `QUEUE_CONNECTION=sync`, a missing `jobs` table for the database queue driver, or an unwritable `storage/framework/cache` directory.

**A step failed mid-run** — find it with `SELECT * FROM capell_upgrade_log WHERE type='step' AND status='failed';`. Re-running `capell:upgrade` retries it — failures are not considered "applied".

**"Duplicate column" or "already exists" after an upgrade that was stopped** — MySQL, MariaDB and SQLite keep what a migration had made before it was stopped, so running it again meets its own work. Do not delete the column or table by hand. If you updated on the Upgrade page and a release that mends the migration is out, press **Try again** there. Otherwise restore the database backup you made before the upgrade into an empty database and run `capell:upgrade` again.

**"Downgrade detected"** — Composer has an older version than the log. Usually a deployment mistake. Restore the newer version, or pass `--force-downgrade` if truly intentional.

**MySQL refuses `2026_12_21_000010_drop_stale_permission_pivot_primary_keys`** — a MySQL server with `sql_require_primary_key` switched on does not let the upgrade drop the old primary key on the permission tables (error 3750); switch the setting off, run `capell:upgrade` again, then switch it back on.

## Private SiteSpec imports and static route manifests

Before reopening an upgraded installation, drain workers from the previous release
and keep the application and exported site behind maintenance while auditing private
imports. Retain each original private SiteSpec outside the web root. Its canonical
hash identifies the existing import; a different spec cannot repair that import.

```bash
php artisan capell:site-spec-import /private/original-spec.json --audit-private
php artisan capell:site-spec-import /private/original-spec.json --repair-private --keep-published=deliberately-published-slug
```

The audit lists current page IDs, slugs and publication dates without changing
anything. Review null dates against publication history: the old importer used null
for private secondary pages, but an author may also have deliberately chosen null.
Repeat `--keep-published` for those deliberate publications, including an edited
homepage that should remain public. Omit it when none should remain public. Repair
drafts the remaining null-dated secondary pages, preserves explicit publication and
schedule dates, and replaces the unchanged Coming soon placeholder's metadata with
safe values. An edited homepage must be reviewed and explicitly kept. Unknown or
ambiguous original page identities stop the repair; do not substitute another spec
or blindly draft every imported page. An identical ordinary reimport refuses an
unaudited legacy private import instead of reporting success.

Repair saves through normal cache invalidation, purges the site's frontend caches
and configured CDN surrogate keys, and deletes its locally managed static exports.
It also rotates and verifies the shared fragment-cache namespace, invalidating all
sites' fragments so retained values and late pre-repair writes cannot be reused.
Repair waits for the configured CDN's purge acknowledgement without depending on
a queue worker; Fastly repairs use a hard purge so stale responses cannot remain
available. The completion marker is recorded only after remediation succeeds;
retry the same repair after a filesystem or CDN failure. Remove any separately
deployed exports and purge external caches before reopening, then regenerate authorised output with
`php artisan capell:generate-html --site=SITE_ID`. New private imports keep authored
source metadata in `storage/app/capell-private/site-spec` with private permissions;
never expose this directory through a web alias or include it in public exports.

If HTML Cache is installed, a Core release carrying `SiteSpecPrivacyRepaired` must
ship alongside the matching HTML Cache package release. Deploy both before running
repair. HTML Cache must clear response files through its publication guard
and await its own configured edge purge before returning. Queued model invalidation
(including `instant` mode) is insufficient while workers are stopped; a Core repair
completion marker alone does not establish that an older HTML Cache release has
removed its confidential responses. Keep maintenance in place until that companion
release and its failure/retry integration checks are verified.

The public event is `Capell\Core\Events\SiteSpecPrivacyRepaired`. Its readonly
`data` property is a `Capell\Core\Data\SiteSpec\SiteSpecPrivacyRepairData` DTO
with `siteIds` (`list<int>`) and `domains` (`list<string>` hostnames, without scheme,
port or mount path). Use site IDs to cover every cached route and variant for the
affected sites; domains also identify their configured hosts. No authored spec
content or mutable models are included. Core dispatches it synchronously from
`RemediatePrivateSiteSpecOutput` after frontend model caches, managed exports,
fragment namespace rotation and the configured frontend CDN purge have succeeded,
and before writing `site_spec_privacy_version`.

Register an ordinary synchronous listener: do not implement `ShouldQueue`, defer
work until after the response, or merely schedule invalidation. Each listener must
complete its local invalidation and await configured edge-purge acknowledgement
before returning. Throw on any failure; exceptions propagate to the repair caller,
leaving the completion marker absent. Listeners must be idempotent because retrying
the same repair repeats Core cleanup and all listeners, including those that
previously succeeded. The internal `SiteSpecPrivacyRepairing` event starts Core's
cleanup and is not the companion-package completion hook.

Active legacy maintenance manifests are converted to version 2 using current site
domains and regenerated HTML before route matching. Database, render or write
failure returns a generic 503, without legacy branding or application fall-through.
Every request validates the version and routing fields, so a previous worker's
legacy rewrite triggers conversion again. Stop those workers rather than relying
on a once-only deployment marker. Version 2 manifests keep normal request matching
free of content-table queries.

Legacy error fallback `hosts` and `default` fields are ignored, even when a previous
worker preserves a version 1 or 2 marker while rewriting them. Explicit overrides
written through the current store API live under `explicit_overrides`; only that
namespace establishes override provenance. Generated version 2 branding is scoped
by scheme, host, port and mount, and route transfers remove previous ownership.
Host-only fallback calls use the matching current request's routing context.
Static error entries without a recorded port or mount cannot establish ownership
and return the generic fallback until regeneration. Run
`php artisan capell:generate-error-pages` to rebuild both route-scoped manifests on
deployment, and stop previous workers to prevent further legacy rewrites.

Security scans and approved remediation are described in [Security weakness scans](../operations/security-weaknesses.md). A security scan dry run still records findings.
