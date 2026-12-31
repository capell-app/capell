# Runtime roles

Capell fixes one runtime role for the lifetime of each PHP process, before Laravel registers application or Composer package providers. The default remains `combined`, so an existing single-process deployment keeps its current behaviour.

| Role        | Provider graph                                                                                   | Typical process                                |
| ----------- | ------------------------------------------------------------------------------------------------ | ---------------------------------------------- |
| `combined`  | Core, Frontend, Admin, Marketplace, Filament, and every enabled extension provider bucket        | Existing all-in-one web and worker deployments |
| `public`    | Core and Frontend plus enabled extension `metadata`, `runtime`, `frontend`, and `auth` providers | Anonymous/public HTTP nodes                    |
| `authoring` | The complete graph, including Frontend so real page previews use the public renderer             | Admin HTTP nodes and authoring workers         |

The public role excludes Admin, Marketplace, Filament, TinyEditor, Shield, and other authoring-only providers before registration. It does not register everything and remove providers later. Anonymous HTML safety remains a separate contract: public Blade, fragments, cached responses, static exports, and crawler output must still contain no authoring controls or metadata.

## Provider ownership contract

Extension providers must be declared in the `capell.json` manifest bucket that owns their work. Runtime roles select those buckets before registration, so an authoring provider is excluded from `public` even when its class name is otherwise unknown. A provider that `composer.json` offers to Laravel's package discovery is left out of `public` too when the manifest lists it only in `admin` or `install`. One that is in no bucket still loads. Keep authoring-only host providers out of Laravel's `ApplicationBuilder::withProviders()` list; place them in an enabled package's `providers.admin` bucket instead. Providers supplied through `withProviders()` are preserved for compatibility and are filtered only by the documented Core authoring-provider compatibility list, so they must be safe for every role in which the host may boot.

## Host bootstrap contract

`capell:install` applies the `runtime-role-bootstrap-patch` to a stock Laravel `bootstrap/app.php`. Its essential shape is:

```php
use Capell\Core\Support\Runtime\RuntimeRoleBootstrap;
use Illuminate\Foundation\Application;

$app = Application::configure(basePath: dirname(__DIR__))
    // Normal Laravel application configuration...
    ->create();

RuntimeRoleBootstrap::configure($app);

return $app;
```

Custom application bootstraps are reported as customised instead of being rewritten. Apply the equivalent call after `create()` and before a kernel bootstraps the application.

The call is what enforces the role. When `CAPELL_RUNTIME_ROLE` is `public` or `authoring` and the call has not run, Capell refuses to boot with a message naming the line to add, instead of carrying on as a combined node with the admin, installer and marketplace providers loaded. `php artisan capell:doctor` still runs on such a node and reports the missing call, so you can inspect it. Setting `CAPELL_RUNTIME_ROLE=combined` needs no bootstrap call.

## Build and deploy

Set `CAPELL_RUNTIME_ROLE` in the real process environment, not per request. Build all selected roles into the same immutable release:

```bash
php artisan capell:package-cache

for role in combined public authoring; do
    CAPELL_RUNTIME_ROLE="$role" php artisan optimize
done
```

`capell:package-cache` generates the filtered Laravel package and service manifests for all three roles. Laravel config, package, service, route, and event caches live below `bootstrap/cache/capell-runtime/<role>/`; they are never shared between public and authoring processes. A `public` or `authoring` process refuses to boot when `APP_CONFIG_CACHE`, `APP_PACKAGES_CACHE`, `APP_SERVICES_CACHE`, `APP_ROUTES_CACHE` or `APP_EVENTS_CACHE` is already set in its real process environment to a different path, because Capell cannot override it and the node would read another role's cache. Unset the variable for that process or set it to the role path the error prints.

You do not need to run it after editing `bootstrap/providers.php`. Capell reads the file at each boot, applies the role filter and skips a listed class that does not exist. Conditions in the list are followed at each boot. As with any Laravel application, run `php artisan config:clear` if the configuration is cached, and restart Octane and queue workers so they boot with the new list. `php artisan capell:doctor` warns when the list was edited after the configuration was cached.

Where `bootstrap/cache` is read-only, run `php artisan optimize` for each role with its runtime environment before making the files read-only, because an edited list, or a condition that differs between build and runtime, cannot be recompiled there.

To rebuild a split role's configuration and route caches without serving an incomplete cache, stage them first. Set `CAPELL_RUNTIME_CACHE_STAGING` to a build name made of 1 to 64 letters, digits and hyphens. Then point `APP_CONFIG_CACHE` and `APP_ROUTES_CACHE` at that build's files inside the role directory, `bootstrap/cache/capell-runtime/<role>/.staging-<build>/config.php` and `routes-v7.php`. Create that directory, run `config:cache` and `route:cache` under the node's role, and rename both files over the role's own caches. Only those two commands accept the staged paths; any other process with them set, such as a queue worker or a web request, refuses to boot, and so does a staging directory that is a symlink. `RuntimeRoleCachePaths::stagedConfig()` and `stagedRoutes()` return these paths. The role still refuses any other value, including another role's or another build's staging files. The package, service and event caches cannot be staged.

Deploy the same code and locked dependencies to each node, then set only that process group’s role:

```env
CAPELL_RUNTIME_ROLE=public
```

Run `php artisan capell:doctor` in each role. Restart PHP-FPM, queue workers, schedulers, and Octane after changing the environment or release. An already-running process never changes role.

Use an authoring or combined scheduler and worker pool for jobs that need Admin or Marketplace services. A public worker may run only jobs whose dependencies are in the public provider graph.

## Run migrations with the admin

Run `php artisan migrate` and `php artisan capell:upgrade` once per release, in the `authoring` or `combined` role. On a server set to `public`, name the role for that command:

```bash
CAPELL_RUNTIME_ROLE=combined php artisan capell:upgrade --force --no-interaction
```

Three migrations that carry role permissions over need the admin. In the public role they would do nothing and still be recorded as run, so `migrate` stops before them, with this command in the message. A new site, where no role holds a permission yet, is not stopped.

A release before this check may already have recorded them on a public server. Then a role from before that release can change pages but no longer publish them. Capell cannot tell this from a role that somebody took **Publish** from on purpose, so it changes nothing. Open **Roles** and look at the roles whose people should publish:

- In a role of your own, and in the older Client editor role, tick **Publish** for pages.
- For Editor and Administrator, choose **Reset permissions**. It also puts the rest of the role back to Capell's defaults.

## Shared state

Runtime roles are composition boundaries, not separate installations. They use the same database, application key, package lifecycle state, queue backend, shared cache store, sessions where applicable, media, and other persistent storage. Keep those resources consistent across roles and use the existing multi-node shared-cache checks. Only generated framework cache files are role-local.

The authoring role deliberately keeps Frontend registered. Preview requests therefore exercise the same resolver and renderer as public traffic; Admin state must still arrive through authenticated post-load authoring surfaces rather than public HTML.

## Rollback

Build the combined cache alongside the split roles. To roll back the composition boundary, set every process group to:

```env
CAPELL_RUNTIME_ROLE=combined
```

Restart the processes and run `php artisan capell:doctor`. No database, content, package-state, or code rollback is required. An invalid value also falls back to `combined` for availability, but Doctor fails so the configuration error cannot pass deployment admission.

## Boot benchmark

Before admitting a split-role release, run the paired same-host benchmark from the exact revision and dependency lock used for deployment:

```bash
composer benchmark:runtime-roles -- \
    --cache=optimized \
    --iterations=25 \
    --warmups=5 \
    --format=json
```

The report records both roles’ actual p50 and p75 and exits non-zero when public p75 exceeds combined p75. Retain the JSON with the release evidence; compare only runs with matching runtime and dependency fingerprints.
