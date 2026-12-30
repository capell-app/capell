# Troubleshooting

![Capell redirects list](../images/generated/admin/redirects-list.png)

Use this page when something breaks during install, first login, publishing, or frontend builds. Each entry starts with the thing you are likely to see, then gives the shortest useful fix.

Deeper runbooks:

| Area              | Runbook                                                                   |
| ----------------- | ------------------------------------------------------------------------- |
| Package discovery | [Debugging package discovery](../packages/debugging-package-discovery.md) |
| Admin extensions  | [Debugging admin extensions](../admin/debugging-admin-extensions.md)      |
| Public output     | [Debugging public output](../frontend/debugging-public-output.md)         |
| Marketplace       | [Debugging Marketplace](debugging-marketplace.md)                         |

Start with the symptom you can see:

| Symptom                                         | Start here                                                                                                                                                                   |
| ----------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| An install or other job remains queued          | [Queue worker](#queue-worker)                                                                                                                                                |
| Scheduled work never runs                       | [Scheduler](#scheduler)                                                                                                                                                      |
| You need the useful error rather than the UI    | [Installation logs](#installation-logs)                                                                                                                                      |
| A page or screen fails with "table not found"   | [Missing migrations](#missing-migrations)                                                                                                                                    |
| Pages lack their inline critical CSS            | [Failed critical CSS job](#failed-critical-css-job)                                                                                                                          |
| Install cannot write a file                     | Correct ownership for the specific path in [Install-time write permissions](production-checklist.md#install-time-write-permissions), then rerun `php artisan capell:install` |
| `/admin` asks you to run `capell:install`       | Capell is not installed yet. Run `php artisan capell:install` from the application directory                                                                                 |
| Admin command or page is missing after Composer | Run `composer dump-autoload && php artisan optimize:clear`                                                                                                                   |
| Frontend CSS is missing                         | [Recover missing frontend CSS](#recover-missing-frontend-css)                                                                                                                |
| Public content is stale                         | Use **Tools > Clear all site caches** in Admin, then see [Published pages still show old content](#published-pages-still-show-old-content)                                   |
| PHP reports `Allowed memory size ... exhausted` | For `capell:install`, see [below](#install-out-of-memory). Otherwise give the command the limit in [PHP memory](marketplace-hosting.md#php-memory) and run it again          |
| Install health remains red                      | Run the printed `Fix:` command and `php artisan capell:doctor`                                                                                                               |

## Install and hosting

### Ask for help with an install

_Not in Capell 1.0.100: it comes with the release after it._

When `php artisan capell:install` or **Set up your site** stops on an error, it ends with a short text and the address of a form on GitHub that is filled in with that text:

```text
- Capell: 1.0.101
- PHP: 8.4.20
- Laravel: 13.49.0
- Filament: v5.12.7
- Database: MySQL
- Step: run-migrations-pre
- Error: SQLSTATE[HY000] [1045] Access denied for […] (using […]
```

The text holds nothing else. From the error only words that are known to be technical are kept, and `[…]` stands for the rest, so paths, names, addresses, keys and passwords stay out. Read it before you open the address, because everything on GitHub is public. Capell sends nothing itself: you see the filled-in form and decide whether to send it. For a security fault, follow the [security policy](https://github.com/capell-app/capell/security/policy) instead.

<a id="install-out-of-memory"></a>

### The install runs out of memory

**Why:** up to Capell 1.0.100, `capell:install` needs more than the 128 MB PHP allows by default. It stops with `Allowed memory size of 134217728 bytes exhausted`, and running it again stops with `The installation database changed`.

**Fix:** in a new application that holds nothing you want to keep, remove the note of the stopped install and start again with more memory. `--force` deletes every table and all data in the application's database:

```bash
rm -r storage/framework/capell-install-origin
php -d memory_limit=256M artisan capell:install --force
```

Where `.env` says `APP_ENV=production`, `--force` is refused. Empty the database yourself there, remove the same folder, and run the second command without `--force`.

### Health summary reports missing sites, languages, theme and admin access

If Composer installed the theme and its dependencies but the health summary says `No sites found; No languages found`, check the detailed install output (`php artisan capell:install -v`) for `Install Capell Admin`, `Set up Capell Admin`, and `Install Capell Frontend`. Composer availability alone does not establish that these lifecycles ran. The installer expands downloaded theme dependencies into the remaining plan, prepares their required host patches, and creates the Filament panel before Admin setup.

To recover an interrupted installation, rerun `php artisan capell:install`, keep Capell Admin and Capell Frontend selected, and reuse the existing administrator. Keep default content setup enabled. Do not use `--force`: it deletes existing data and is unnecessary for this recovery. Then run `php artisan capell:doctor --install-summary --skip-package-doctors` and build the frontend with `npm run build`.

Regression coverage must start with only `capell-app/core` installed and discover Admin and Frontend during the theme download. A consumer that preinstalls every package, or tests using only `vendor/*` dependency fixtures, bypasses this path. The public release smoke workflow covers both starting states.

<a id="queue-worker"></a>

### A queued install or task never starts

**Why:** `QUEUE_CONNECTION=database`, `redis`, or another asynchronous connection stores work for a separate queue worker. A browser request does not process that work itself.

**Check:**

```bash
php artisan config:show queue.default
php artisan queue:failed
php -d memory_limit=640M artisan queue:work --memory=512
```

`queue:work` is a useful immediate check. In production, configure the host's process manager to keep the worker running and restart workers during deployment with `php artisan queue:restart`. If the database queue is selected but its table is missing, run `php artisan queue:table && php artisan migrate` once.

When the Marketplace package is installed, its installs and updates run on their own connection and queue, so a plain `queue:work` never picks them up. Read the values your installation uses, then start a worker for exactly that pair:

```bash
php artisan config:show capell-marketplace.marketplace.operations_queue_connection
php artisan config:show capell-marketplace.marketplace.operations_queue
php -d memory_limit=640M artisan queue:work database --queue=capell-marketplace --memory=512
```

The last line shows the defaults (`database` and `capell-marketplace`). Substitute the two values the first commands print. The Marketplace readiness panel prints the same command with your values filled in. With `QUEUE_CONNECTION=sync` there is no worker to start, because the work runs inside the request.

To have Site Health and `php artisan capell:doctor` watch the Marketplace queue as well, list it with the default queue in `CAPELL_HEALTH_QUEUES`, for example `CAPELL_HEALTH_QUEUES=default,database:capell-marketplace`.

**You should see:** Queued installation, publishing, cache, notification, and package jobs move from pending to completed, and Site Health's Queue worker row is green within five minutes. Retry a known safe failed job with `php artisan queue:retry <job-id>` only after fixing its reported cause.

<a id="scheduler"></a>

### Scheduled Capell tasks never run

**Why:** Laravel's scheduler and its queue workers are separate processes. A queue worker cannot trigger scheduled commands, and the scheduler does not replace a worker for commands that dispatch jobs.

**Check the registered schedule:**

```bash
php artisan schedule:list
```

In production, configure one cron or hosting-panel scheduled task to run Laravel every minute. Replace the example path with the application release path:

```cron
* * * * * cd /path/to/application && php artisan schedule:run >> /dev/null 2>&1
```

**You should see:** `php artisan schedule:list` shows the next run times and the scheduled commands begin running. Within five minutes Site Health's Scheduler row turns green and shows when the scheduler last ran. In production the row is red when no run has been recorded for 15 minutes (amber on a site installed in the last 15 minutes, and amber outside production).

<a id="installation-logs"></a>

### Find the installation error and logs

Start with the `php artisan capell:install` output. A failed step is named, with the command that resumes the install. Rerun with `-v` for the detailed install log and the full handoff.

Laravel exceptions normally appear in `storage/logs/laravel.log`. Capell frontend diagnostics use `storage/logs/capell.log` when the `capell` Monolog channel is configured. A fatal memory error or web timeout can happen before Laravel writes either file, so also inspect the host's PHP-FPM, Apache, Nginx, or platform error log.

Do not publish complete logs without reviewing them for paths, environment values, URLs, email addresses, tokens, or other customer data.

### `php artisan` says permission denied

**When it happens:** You cloned the project, copied files from another machine, or unpacked a deployment artifact.

**Run:**

```bash
chmod +x artisan
chmod -R u+rwX storage bootstrap/cache
```

**You should see:** `php artisan about` prints the Laravel environment summary.

### `composer require capell-app/capell` cannot find the package

**Why:** Composer cannot resolve the package from Packagist. The foundation packages are public and need no credentials, so the usual causes are a stale Composer cache, a custom `repositories` entry shadowing Packagist, or a PHP platform requirement the application does not meet.

**Check:**

```bash
composer config repositories
composer show capell-app/capell --available
```

Confirm the package name is spelled `capell-app/capell`, that no custom repository entry overrides Packagist, and that the application meets the [install requirements](../getting-started/install.md#requirements). Then run:

```bash
composer clear-cache
composer require capell-app/capell
```

**You should see:** Composer resolves `capell-app/capell`, which brings Core, Admin, Frontend and Marketplace.

## Admin access

### `/admin` returns 403 or will not let you log in

**Why:** The user exists, but Filament access or Capell roles were not assigned.

**Before you run anything:** decide whether this person should be a global administrator. `shield:super-admin` assigns the global `super_admin` role, which grants access to every site and every setting. Use it for the person who owns the installation. Do not use it to fix a 403 for an invited editor or a site-scoped role: that would silently promote them. For an editor, check the role and site assignment their invitation gave them in **Users** and **Roles**, and correct that instead. Do not rerun `capell:install` on an installed site to fix access: it offers to delete everything and install again.

**Run (installation owner only):**

```bash
php artisan tinker --execute='echo config("auth.providers.users.model")::query()->where("email", "you@example.com")->value("id"), PHP_EOL;'
php artisan shield:super-admin --user=<id>
php artisan optimize:clear
```

Replace `you@example.com` with the owner's email address and `<id>` with the ID the first command prints. `optimize:clear` is safe here because no install is in progress.

**You should see:** The user can open `/admin` and reach the dashboard.

### Signing in ends in "502 Bad Gateway"

**Why:** The answer after signing in sets several cookies and carries more headers than nginx takes by default. It shows up most with **Remember me** ticked, and other pages work.

**Check:** the nginx error log says `upstream sent too big header while reading response header from upstream`.

**Fix:** add these lines beside `fastcgi_pass` in the site's server block, then test and reload nginx:

```nginx
fastcgi_buffer_size 32k;
fastcgi_buffers 16 16k;
```

```bash
sudo nginx -t && sudo systemctl reload nginx
```

**You should see:** the dashboard opens after signing in, and the log line no longer appears.

### A package is missing after `composer install`, or every page fails after a removal

**Why:** Production boots from the Capell package cache and never rediscovers packages. A cache built before Composer changed the vendor tree (for example `composer install --no-scripts`, or a vendor directory unpacked after `capell:package-cache`) hides new packages and still loads the providers of removed ones. When the automatic rebuild after `composer install` fails, Capell leaves `bootstrap/cache/capell-package-cache.stale` naming the exception. If Composer was stopped before it finished, files are missing as well, and rebuilding the cache cannot help until `composer install` has put them back.

**Run:**

```bash
composer install
php artisan capell:doctor
php artisan capell:package-cache
```

**You should see:** `core.packages.cache-fresh` passes in `capell:doctor`, the Package cache row in Site Health is green and `/up` answers 200. Reload PHP-FPM or restart Octane and the queue workers so every process reads the rebuilt cache.

### The dashboard loads, but Pages or Settings are missing

**Why:** Package resources, permissions, or Filament navigation were not registered.

**Run:**

```bash
php artisan optimize:clear
php artisan capell:admin-install
```

**You should see:** The sidebar includes Capell resources such as Pages, Media, and Settings.

## Frontend and publishing

### Themes and frontend assets

The default install runs the Frontend lifecycle and generates Capell's Tailwind entry assets. If an existing application needs to regenerate them explicitly:

```bash
php artisan capell:frontend-install
```

The Frontend after-install lifecycle prepares registered dependencies in `package.json`, generated CSS, and the Vite input manifest. Preparation does not install Node dependencies or build assets. For an optional prepared CI or host asset pipeline, first ensure that the registered dependency plan has been written to `package.json` and the generated CSS/Vite input manifest is present. Then run the application's package manager install and production build. For npm:

```bash
npm install
npm run build
```

When preparation has not already completed, explicitly run `php artisan capell:frontend-after-install --apply --no-interaction`. This applies registered dependencies and builds assets; without `--apply`, non-interactive use is report-only. A completed setup/doctor handoff alone does not verify built assets.

Without Node.js, `php artisan capell:frontend-after-install --apply` puts the finished styles that come with Capell in `public/build` instead. It never replaces a build the site made itself, and never starts on a site with a package lockfile, which builds its own styles: it then stops and asks you to build where Node.js is installed. It also stops when an extension registers a script that needs a build. The finished styles cover Capell's own packages. CSS classes that only your own templates or another developer's package use are missing until you build.

### Recover missing frontend CSS

Use a writable build environment with Node.js 20.19+ or 22.12+ and the package manager selected by the application. First print the dependency and build plan without changing files:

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

### Published pages still show old content

**Why:** The optional HTML Cache package may still be serving stale public HTML. Clearing it marks URLs stale; it does not regenerate them.

**Run:** Check `php artisan list capell` first. The following commands require `capell-app/html-cache`; bare Foundation does not register them.

<!-- capell-docs-commands: optional-package -->

```bash
php artisan view:clear
php artisan capell:html-cache:clear
php artisan capell:html-cache:process-stale --suppress-inline-edge-purge
```

Check the refresh summary for failures or deferred URLs. Verify the expected content in the origin response at the canonical public URL, without a query string or signed-in session. If a CDN is configured, reach the origin directly while preserving the canonical host; an edge response does not prove the origin is fresh.

Only after the origin serves the new bytes, purge the affected URLs using your configured edge provider, then verify the ordinary canonical public response. Skip this step when there is no edge cache.

Static export is a separate operation. An ordinary `capell:static-site` run can read existing cached HTML; it is not a substitute for processing stale URLs. Refresh and verify the origin before generating an export.

**You should see:** The canonical origin response contains the updated published content, followed by the public edge response if configured.

### Published pages never generate

**Why:** The installed cache/static package dispatches static HTML generation through Laravel queues.

**For local development, set:**

```env
QUEUE_CONNECTION=sync
```

**For database or Redis queues, run a worker on your default connection:**

```bash
php -d memory_limit=640M artisan queue:work --memory=512
```

**You should see:** New or changed pages appear in the cache package's configured static artifact path.

### The frontend shows Laravel's default welcome page

**Why:** The default `/` route is still taking priority.

**Fix:** Remove the default route from `routes/web.php`:

```php
Route::get('/', function () {
    return view('welcome');
});
```

Then run:

```bash
php artisan optimize:clear
```

**You should see:** Capell handles the homepage route.

### `Can't resolve 'swiper/...'` during `npm run build`

**Why:** A symlinked package imports Swiper through an export path that your Tailwind/Vite setup cannot resolve.

**Run:**

```bash
php artisan capell:frontend-tailwind-assets --report
npm install
npm run build
```

`capell:frontend-tailwind-assets` is provided by `capell-app/frontend`; it is hidden from the command list, so run `php artisan help capell:frontend-tailwind-assets` to check it is there.

If it still fails, add Vite aliases as described in [Tailwind vendor CSS](../frontend/tailwind-vendor-css.md).

**You should see:** Vite finishes without unresolved Swiper imports.

### Tailwind misses Capell admin styles

**Why:** Your Filament theme is not scanning Capell's Blade views.

**Fix:** Add the Capell sources from [themes and frontend assets](#themes-and-frontend-assets) to `resources/css/filament/admin/theme.css`, then run:

```bash
npm run build
php artisan optimize:clear
```

**You should see:** Capell admin fields, tables, and widgets render with the expected styling.

## Installation failures

### `Laravel\Prompts\Exceptions\NonInteractiveValidationException: Required.`

**Why:** A Capell command asked for interactive input while running in CI, Docker, or `--no-interaction`.

**Fix:** Pass every prompted decision as a flag. `--admin-email` names the administrator: an account that already exists with that address is used as it is and granted the global administrator role, and otherwise a new account is created with a generated password and the install ends with a one-time sign-in link:

```bash
php artisan capell:install \
  --no-interaction \
  --url=https://example.com \
  --packages=all \
  --theme=default \
  --admin-email=admin@example.com
```

**You should see:** The command either completes or prints the next missing option explicitly.

### Installing developer tooling fails while cloning a Capell GitHub repository

**Why:** Composer cannot access one of the configured Capell repositories while it requires `capell-app/agent-bridge`. It usually means the app is configured with private `vcs` repositories but the current machine does not have valid GitHub credentials, or local path repositories were removed from `composer.json`.

**Check:**

```bash
composer config repositories
composer show capell-app/access-gate
composer show capell-app/agent-bridge --available
```

For local Capell development, prefer path repositories for locally checked-out packages. For production or CI installs from VCS, make sure Composer auth can access the private repositories before running:

```bash
composer require --dev laravel/boost capell-app/agent-bridge
php artisan boost:install
```

**You should see:** Composer installs `capell-app/agent-bridge`, then Boost writes its guidelines and skills.

## Marketplace

### Marketplace connect account fails or returns an invalid session

**Why:** Marketplace account linking creates a short-lived session, sends the admin to Capell App, then validates the returned `state` and code on the admin callback route. Failures usually come from a missing `APP_URL` host, a stale approval URL, expired session, wrong Marketplace API URL, or an admin session that is no longer authenticated.

**Check config:**

```bash
php artisan config:show app.url
php artisan config:show capell-marketplace.marketplace.base_url
php artisan route:list --name=capell-marketplace
```

**Check the latest account session:**

```sql
select connection_session_id, claimed_domain, app_url, callback_url, status, expires_at, completed_at, last_error
from marketplace_account_connection_sessions
order by id desc
limit 5;
```

**Fix:** Set `APP_URL` to a URL with a host, use `https://capell.app/api/v1` unless you are intentionally testing another API, clear config cache, then start a new connection from the Marketplace page. Do not reuse old approval URLs after starting a newer connection.

**You should see:** A `marketplace_instances` row with an `instance_id`, account email, and `last_heartbeat_at`.

### Marketplace catalogue loads but install is blocked

**Why:** Browsing the catalogue only proves `/extensions` is reachable. Install authorisation also needs the connected instance, licence/domain state, local compatibility checks, and any Marketplace policy required for that extension.

**Check:**

```sql
select instance_id, connection_mode, account_email, last_heartbeat_at
from marketplace_instances
order by last_heartbeat_at desc
limit 5;
```

Check the local package platform versions:

```bash
composer show | grep -E '^(capell-app/core|filament/filament|livewire/livewire|laravel/framework) '
```

**Fix:** Connect a Capell account, resolve any diagnostics, activate or purchase the licence when requested, and follow the Marketplace action reason. If the browser looks stale during local debugging, clear local cache:

```bash
php artisan cache:clear
```

**You should see:** The Marketplace primary action changes to the next valid state, such as activate licence, install, installed, or incompatible with a clear reason.

### Marketplace heartbeat or update check fails

**Why:** `PhoneHomeAction` requires a Marketplace API URL, a public callback URL, a known instance ID, and network access to `/instances/heartbeat`.

**Check:**

```bash
php artisan config:show capell-marketplace.marketplace.base_url
php artisan config:show app.url
php artisan config:show capell-marketplace.marketplace.webhook_url
```

Then inspect local state:

```sql
select instance_id, last_heartbeat_at
from marketplace_instances
order by last_heartbeat_at desc
limit 5;

select source, checked_at, capell_version, metadata
from marketplace_update_advisory_snapshots
order by checked_at desc
limit 5;
```

**Fix:** Connect the account if no instance exists. Set `CAPELL_MARKETPLACE_WEBHOOK_URL` when `APP_URL` is local, private, or not the URL Capell App should call. Confirm the server can reach the configured Marketplace API.

**You should see:** `last_heartbeat_at` updates and a new `marketplace_update_advisory_snapshots` row appears.

<a id="missing-migrations"></a>

### A page or package screen fails with "table not found", or Doctor reports pending migrations

**Why:** The code on the server is newer than its database. A new Capell or package version brought migrations that have not run, or the Capell migrations were never published to this application.

**Check:**

```bash
php artisan migrate:status
php artisan capell:doctor
```

`capell:doctor` fails `core.migrations` ("Migrations are up to date") when a migration is pending or a table Capell needs does not exist, and names up to three pending migrations; when none is pending, it lists the required tables that do not exist. It also fails when a package was added or updated and `capell:upgrade` has not run since; a plain `migrate` does not fix that.

**Run:**

```bash
php artisan capell:upgrade --dry-run
php artisan capell:upgrade --force
```

`capell:upgrade` publishes and runs migrations and then runs the pending upgrade steps, so it also covers what plain `migrate` does. If Doctor says tables are missing although no migration is pending, the migrations were never published: run `php artisan capell:install` once, as its message says.

**You should see:** `capell:doctor` passes `core.migrations`, `migrate:status` lists no pending migration, and the failing page loads.

**Prevent it:** keep `capell:upgrade --force --no-interaction` in the deploy sequence before caches are refreshed, as in [Deploys and cache refresh](deploy-and-cache-refresh.md).

<a id="failed-critical-css-job"></a>

### Pages lack their inline critical CSS, or critical CSS jobs sit in the failed jobs list

**Why:** This applies only when the optional Frontend Optimiser package is installed. It generates each page's above-the-fold CSS in a queued job that needs a running queue worker, Node, Playwright and Chromium. A failed job leaves the page on its ordinary stylesheet until the CSS is generated.

**Check:**

<!-- capell-docs-commands: optional-package -->

```bash
php artisan capell:frontend-optimizer:status --json --probe-storage
php artisan queue:failed
```

The report's `status` is `passed`, `failed` or `unverified`; each check names what is wrong, such as storage that cannot be written to. The command exits non-zero unless the status is `passed`. `--probe-storage` writes and removes temporary files to test the storage.

**Fix:**

1. Fix the cause the report names: start the queue worker, make Node, Playwright and Chromium available to it, and end any pause left by a deployment with `php artisan capell:frontend-optimizer:resume-generation --token=<deploy-token>`.
2. Re-enqueue what is due with `php artisan capell:frontend-optimizer:status --repair`, or generate one artifact in the foreground with `php artisan capell:frontend-optimizer:generate-critical-css --artifact=<id-or-hash>`.
3. Run `php artisan capell:frontend-optimizer:generate-critical-css --all --verify`. It generates nothing and fails when an artifact is missing, stale or over the inline size limit, or when no artifact matches.
4. Only when the artifacts are current, remove the old failed rows with `php artisan queue:forget <id>`.

**You should see:** the status report is `passed`, `--verify` exits zero, and the page source contains a `<style data-critical-css>` block.

## Runtime and data errors

### `TypeError: ... __PHP_Incomplete_Class returned` from `SiteLoader::languages()`

**Why:** Older Capell builds could read a cached Eloquent collection before the Language model was loaded.

**Fix:**

```bash
composer update 'capell-app/*' --with-all-dependencies
php artisan optimize:clear
php artisan cache:clear
```

**You should see:** The second request after cache warmup works normally.

<a id="site-domain-missing"></a>

### `UrlMissingSiteDomainException: Site domain not found for page ID ...`

**When it happens:** `/admin` or a Livewire admin update fails while rendering a page table, dashboard Filament widget, relation manager, or URL column. The stack usually ends in `PageUrl::getFullUrlAttribute()` after a table column calls `$pageUrl->full_url`.

Example trace:

```text
Capell\Core\Models\PageUrl::getFullUrlAttribute()
Illuminate\Database\Eloquent\Concerns\HasAttributes
Awobaz\Compoships\Compoships
Capell\Admin\Filament\Components\Tables\Columns\Page\PageNameColumn
Filament\Tables\Columns\TextColumn
Livewire\Mechanisms\HandleRequests\HandleRequests@handleUpdate
```

**Why it occurs:** `PageUrl::siteDomain()` is a composite relation. It matches `page_urls.site_id` and `page_urls.language_id` to `site_domains.site_id` and `site_domains.language_id`.

That relation cannot resolve if either of these is true:

1. The data is incomplete: the `page_urls` row points at a `(site_id, language_id)` pair with no matching `site_domains` row.
2. The model was under-selected: an eager load selected only columns like `id` and `url`, so Eloquent has a `PageUrl` instance but not the `site_id` and `language_id` attributes needed by Compoships to build the relation query.

The second case is easy to spot in query logs. A broken lazy-load often looks like this:

```sql
select *
from site_domains
where site_domains.site_id is null
  and site_domains.site_id is not null
  and site_domains.language_id is not null
limit 1;
```

That contradictory `site_id is null` / `site_id is not null` condition means the relation was evaluated from a `PageUrl` model that did not have its composite key attributes loaded.

**How this incident was traced:** The failing stack pointed from `PageUrl::getFullUrlAttribute()` back to `PageNameColumn::urlDescription()`. That column rendered `$page->pageUrl->full_url` for the dashboard page list. The query log then showed Compoships trying to load `siteDomain` with `site_id = null`, which proved the accessor was not the source of the bad value; the admin rendering path was reaching `full_url` with a missing, incomplete, or non-renderable `pageUrl` relation.

**How it was fixed:** Admin display code now treats visit links as optional. `PageNameColumn::urlDescription()` resolves a renderable URL first:

- no persisted `pageUrl`: do not render a link
- under-selected `PageUrl`: reload it with `siteDomain`
- no matching `siteDomain`: do not render a link
- valid `PageUrl` and `siteDomain`: render the short URL linked to `full_url`

This keeps the admin panel available while preserving the stricter `PageUrl::full_url` behaviour for places where a real public URL must exist.

**Check:**

```sql
select id, pageable_id, site_id, language_id, url
from page_urls
where pageable_id = 195 and pageable_type = 'page';

select id, site_id, language_id, scheme, domain, path
from site_domains
where site_id = 4;
```

**Fix the data if needed:** Add or repair the missing `site_domains` row for the page URL's site and language. A `page_urls` row should not advertise a public URL for a site/language pair that cannot produce a host.

**Fix the query if it was under-selected:** Include every key used by downstream relations:

```php
$query->select(['id', 'site_id', 'language_id', 'pageable_id', 'pageable_type', 'url']);
```

Then eager-load `siteDomain` before rendering `full_url`:

```php
$query->with('siteDomain');
```

For page list surfaces, prefer loading enough relation data up front:

```php
$query->with([
    'pageUrl.siteDomain',
    'pageUrls' => fn ($query) => $query->with('siteDomain')->ordered(),
]);
```

**Regression coverage:** Keep a focused Livewire/Filament test that renders the affected admin surface with a page URL whose `(site_id, language_id)` has no matching `site_domains` row. The expected behaviour is that the table still renders the page and simply omits the broken visit link.

**You should see:** Admin tables and widgets render normally, and public/frontend URL generation still fails loudly if a real page URL has no matching domain.

## Development and tests

### `php artisan test` fails with `plugins table not found` or `RouteNotFoundException`

**Why:** Tests booted routes before Capell migrations had created the expected tables.

**Run:**

```bash
php artisan migrate
php artisan test
```

If this happens in package tests, update to the latest Capell 1.x packages and clear Testbench state:

```bash
composer update 'capell-app/*' --with-all-dependencies
composer clear
composer prepare
composer test
```

**You should see:** Routes register, and tests fail only on real assertions rather than missing install tables.

## Maintaining this page

### Add a new troubleshooting entry

Use this shape:

1. Put the exact error string in the heading.
2. Explain the cause in plain language.
3. Give the command or edit to make.
4. Say what the user should see after the fix.

### A completed install requests `/resources/css/app.css` and receives 404

**Why:** Installer theme metadata stores Vite source entry paths. Those entries must resolve through the build manifest; treating them as public files requests the unbuilt source path even after `npm run build` succeeds.

**Fix:** Use the release containing the theme metadata Vite resolver fix, install the frontend dependencies, and run `npm run build`. Verify that the homepage stylesheet URLs point into `/build/assets/` and return HTTP 200. Public theme assets under `vendor/` remain ordinary public files. The public release smoke test checks linked local stylesheets as well as page responses.
