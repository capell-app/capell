# Marketplace Hosting

Capell evaluates the host before a Marketplace package operation starts. The result is shown in the install review and by `php artisan capell:doctor`.

## Capability Tiers

| Tier                          | Meaning                                                                                                                                               |
| ----------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------- |
| `Automated`                   | This node can run Composer and package lifecycle work locally.                                                                                        |
| `AutomatedViaDeployPublisher` | The release is immutable by design and a registered deployment publisher can apply the Composer change in the build pipeline.                         |
| `ManualOnly`                  | The catalogue and review remain available, but an operator must apply the documented Composer and lifecycle commands.                                 |
| `Blocked`                     | A host declared capable of automation is misconfigured, or a required multi-node/queue invariant is unsafe. Fix the reported check before installing. |

## Hosting Matrix

| Host shape             | Expected tier                                                                                      | Required setup                                                                            | Remediation                                                                                                                                                            |
| ---------------------- | -------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Writable VPS           | `Automated`                                                                                        | PHP and Composer binaries, `proc_open`, writable release root, Marketplace queue worker   | Run Doctor, then fix the failed check below.                                                                                                                           |
| Shared hosting         | `Automated` or `ManualOnly`                                                                        | Writable release plus process execution for automation; otherwise use the manual commands | Do not try to bypass a disabled process API. Use SSH/host tooling or deploy a built release.                                                                           |
| Docker                 | `Automated`                                                                                        | PHP and Composer in the application image, writable mounted release, persistent worker    | Keep web and worker containers on the same release and shared cache. Rebuild the image for immutable containers.                                                       |
| Laravel Octane         | `Automated`                                                                                        | Normal automated requirements plus runtime refresh and worker restart                     | Run `php artisan capell:runtime-refresh`, then restart Octane after package changes.                                                                                   |
| Atomic symlink release | `AutomatedViaDeployPublisher` or `ManualOnly`                                                      | Immutable current release, deployment publisher or build-pipeline Composer change         | Publish the change into a new release. Never mutate the live symlink target.                                                                                           |
| Read-only serverless   | `AutomatedViaDeployPublisher` or `ManualOnly`                                                      | Deployment publisher/build pipeline and external queue/cache services                     | Install packages during build and deploy the resulting artifact.                                                                                                       |
| Windows (WSL 2)        | `Automated` where checks pass                                                                      | Resolvable PHP/Composer executables, process execution, writable paths, worker            | Capell runs on Windows through the [Windows Subsystem for Linux](../getting-started/local-development.md#windows) (WSL 2). Running it on Windows itself is not tested. |
| No worker              | `Automated` with a warning until work proves active, or `Blocked` when the timeout chain is unsafe | A worker for the configured connection and `capell-marketplace` queue                     | Start the exact command shown by readiness and keep it supervised.                                                                                                     |

`capell.multi_node` is declared through `CAPELL_MULTI_NODE`; Capell does not detect topology. Set it to `true` on every node in a multi-node installation.

## Readiness Remediation

### Process execution

<a id="process-execution"></a>

`proc_open` must be available for local automated package operations. Remove it from `disable_functions`, or deliberately use a deployment publisher/manual install path. Readiness reports this limitation before the operator confirms an install.

### PHP binary

<a id="php-binary"></a>

Make the PHP CLI executable available to the web and worker users. Set the configured Capell PHP binary to an absolute executable path when PATH differs between services.

### open_basedir

<a id="open-basedir"></a>

Capell supports hosts that limit PHP with `open_basedir`. Under PHP-FPM that limit usually covers only the site's own directories, so the PHP-FPM binary, the PHP CLI, Composer, system directories and the directories above the site are all outside it. The Marketplace browser, readiness checks and the release-root check therefore treat a path PHP may not inspect as missing, and fall back as they would for a path that does not exist. They do not fail the request.

So on such a host the readiness check may report the PHP or Composer binary as not found even though it is installed. Set `CAPELL_PHP_BINARY` and `CAPELL_COMPOSER_BINARY` to absolute paths inside `open_basedir`, add the binary's directory to `open_basedir`, or use a deployment publisher or the manual commands.

For contributors: any check of a path that may lie outside the site (binaries, `PHP_BINARY`, system directories, the home or temp directory, the ancestors of the release root) goes through `Capell\Core\Support\Filesystem\HostPathProbe`, never a raw `is_file()`, `is_executable()`, `realpath()`, `stat()` or similar call. PHP raises a warning for a raw check outside `open_basedir`, and Laravel turns the warning into an exception. `packages/core/tests/Arch/HostPathProbeBoundaryTest.php` enforces this in the code that probes host paths; add a new such file or directory to its guarded list.

### Composer binary

<a id="composer-binary"></a>

Install Composer for the web/worker runtime or configure its absolute path. A missing Composer binary keeps manual instructions available but prevents local automation.

### Release root writable

<a id="release-root-writable"></a>

Local automation needs write access to `composer.json`, `composer.lock`, and `vendor/`. On immutable or atomic-symlink deployments, register a deployment publisher or apply the recorded Composer command during the build. Do not grant write access to a live release merely to silence the check.

With `CAPELL_SERVER_SIDE_TOOLING` unset or false, deleting an extension package from the admin panel fails with the server-side tooling message. This is deliberate: package removal changes the release and must happen in the deployment pipeline or on a host explicitly declared capable of server-side tooling.

### PHP memory

<a id="php-memory"></a>

Every extension you install is loaded by each Artisan command and each admin page, so the memory PHP needs grows with their number. Capell itself, without extensions, installs and runs with 128 MB. These limits are enough with every extension installed:

| What runs                                  | PHP `memory_limit` |
| ------------------------------------------ | ------------------ |
| The website and the admin, with OPcache    | 128 MB             |
| The website and the admin, without OPcache | 256 MB             |
| Everyday commands, with OPcache            | 128 MB             |
| Everyday commands, without OPcache         | 256 MB             |
| Installing, upgrading and warming up       | 384 MB             |
| A queue worker started with `--memory=512` | 640 MB             |

Your own code, large pages and pictures come on top. Warming up was measured on a site of about 50 pages; a much larger site can need more. The web server and the command line often read different `php.ini` files; `php --ini` names the one for the command line. Leave a higher limit, or `-1` for no limit, as it is. A process that runs out of memory stops with `Allowed memory size of … bytes exhausted`.

PHP runs commands without OPcache unless you turn it on in the `php.ini` of the command line:

```ini
opcache.enable_cli=1
opcache.file_cache=/var/cache/php-opcache
```

`opcache.enable_cli` brings the memory down. On its own it makes each command start a little slower, because every command compiles the code again and forgets it at the end. `opcache.file_cache` keeps the compiled code for the next command and makes up for that. The directory must exist and belong to the user that runs the commands, and to nobody else, because PHP runs the code stored in it. Leave `opcache.file_cache_only` off: with it, commands need more than 128 MB again. Leave `opcache.validate_timestamps` on for commands: with it off, they keep running the old code from that directory after files change in place, and a restart does not help.

To give one command more memory, pass the limit with it:

```bash
php -d memory_limit=384M artisan capell:upgrade
```

The limit holds for that process only. Other PHP processes that it starts read `php.ini` again, so keep the limit for everyday commands there.

`php artisan capell:doctor` warns when commands may use less than 256 MB without OPcache, or less than 128 MB with it. It reads the limit it runs with, so run it without `-d memory_limit`. With every extension installed it can itself run out of memory at 128 MB before it lists anything; the remedy is the same.

A command makes the admin panel only when something in it asks for the panel, such as the address of an admin page. If code of yours needs the panel from the start of every command, set `CAPELL_ADMIN_PANEL_IN_EVERY_COMMAND=true`; each command then takes more memory, about 35 MB with all extensions.

In the release after Capell 1.0.100, the same holds for the pages of your site where routes are cached, as `php artisan optimize` does: a queue worker that draws a page, and a visitor who opens one, leave the panel unmade. Without cached routes the panel is made to find out which page an address belongs to, so cache routes on a live site. The setting above also has the panel made for visitors.

### Queue worker

<a id="queue-worker"></a>

Marketplace operations use their configured connection and named queue. Run the exact supervised command shown by readiness; the default is equivalent to:

```bash
php -d memory_limit=640M artisan queue:work --queue=capell-marketplace --memory=512
```

Keep `--memory=512`, and give PHP itself more than that, with `-d memory_limit=640M` as here or with no limit at all. With a lower PHP limit, PHP stops the worker in the middle of a job, before `--memory` can stop it between two jobs.

A fresh recorded heartbeat is evidence that a worker has processed Marketplace work. A missing heartbeat is a warning rather than proof that no worker exists.

### Shared cache

<a id="shared-cache"></a>

When `CAPELL_MULTI_NODE=true`, use a shared cache such as Redis. File, array, and other node-local stores cannot safely coordinate operation locks or runtime state across nodes.

### Timeout chain

<a id="timeout-chain"></a>

The queue connection's `retry_after` must exceed the Marketplace job timeout, and the supervising worker timeout must leave enough time for the job to fail cleanly. Do not fix request timeouts by making browser requests wait longer; package work belongs on the queue.

### Deployment publisher

<a id="deploy-publisher"></a>

A deployment publisher converts the Composer change into a deployment-system commit or pull request. Confirm the publisher is registered, returns a durable reference, and builds a new release. Publisher failure remains visible in Package Operations and never counts as a successful deployment.

## After A Package Change

Run `php artisan capell:runtime-refresh`. Restart PHP-FPM or Octane so every process boots the new package registry. On a declared multi-node installation, repeat the refresh and restart on every node; Capell cannot infer or reach the other nodes for you.

Continue with [Debugging Marketplace](debugging-marketplace.md) when an operation is queued, partial, cancelled, or failed.
