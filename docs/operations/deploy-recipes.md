# Deploy recipes

Use one order for every routine deploy on a server you manage. On Laravel Cloud, use [Deploy Capell on Laravel Cloud](deploy-on-laravel-cloud.md) instead: the Cloud runs the build and deploy steps for you and the release is immutable, so the commands below do not apply there. The Deployer recipe below was run on a new Capell application. The Forge and Ploi scripts use the same commands but were not run on those hosts, so check the result with `capell:doctor` on yours. Back up the database first. The server needs npm and Node.js 20.19+ or 22.12+. A site that uses the [finished styles](../getting-started/install.md#without-nodejs) needs neither: leave out the `npm ci` line.

```bash
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
php artisan capell:upgrade --force --no-interaction
npm ci --no-audit --no-fund
php artisan capell:frontend-after-install --apply --no-interaction
php artisan capell:runtime-refresh --no-interaction
```

Then reload PHP-FPM, and [refresh public HTML](deploy-and-cache-refresh.md#refresh-public-html-in-the-right-order) if HTML Cache is installed.

`capell:upgrade` runs migrations and upgrade steps. `capell:frontend-after-install --apply` generates the Capell frontend stylesheet and runs `npm run build`. Generated CSS is not kept in Git, so a deploy that skips this step fails Capell Doctor. `capell:runtime-refresh` rebuilds caches, warms pages, runs Doctor and restarts queues. Run `capell:upgrade --dry-run` first when you want to review the plan.

Run the recipe in a fresh release directory, as Deployer, Forge and Ploi do. A fresh directory does not hold the live release's asset files, which stored pages still ask for, so [copy them in before the build](deploy-and-cache-refresh.md#keep-the-old-builds-files). Installing with `--no-dev` over a directory that was installed with development packages makes `composer install` stop in `package:discover` with `Class "Laravel\Boost\BoostServiceProvider" not found`, because the generated runtime caches still list the development providers. If you must convert such a directory, delete those caches first, then run the recipe:

```bash
rm -rf bootstrap/cache/capell-runtime bootstrap/cache/capell-*.php bootstrap/cache/filament
```

`capell:runtime-refresh` rebuilds the caches again. Reload PHP-FPM after the install so running workers do not keep serving the old provider list.

## Deployer

The recipe was run with Deployer 8 and its `laravel` recipe. Share `storage` and `.env` between releases, then add these tasks, which run before `deploy:symlink`:

```php
task('capell:upgrade', fn () => run('cd {{release_path}} && {{bin/php}} artisan capell:upgrade --force --no-interaction'));
task('capell:frontend', fn () => run('cd {{release_path}} && npm ci --no-audit --no-fund && {{bin/php}} artisan capell:frontend-after-install --apply --no-interaction'));
task('capell:refresh', fn () => run('cd {{release_path}} && {{bin/php}} artisan capell:runtime-refresh --no-interaction'));
task('artisan:migrate', fn () => null);

before('deploy:symlink', 'capell:upgrade');
after('capell:upgrade', 'capell:frontend');
after('capell:frontend', 'capell:refresh');
```

The `laravel` recipe would run `artisan:migrate` before `capell:upgrade`, so the empty `artisan:migrate` task above leaves migrations to `capell:upgrade`. Reload PHP-FPM after `deploy:symlink`.

## Forge and Ploi

Open the site's deploy script. Keep the lines your host generated to enter the site directory and pull the branch, and keep its PHP-FPM reload line at the end. Replace the host's Composer, migrate and cache lines with these, using the host's PHP and Composer variables if your script has them:

```bash
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
php artisan capell:upgrade --force --no-interaction
npm ci --no-audit --no-fund
php artisan capell:frontend-after-install --apply --no-interaction
php artisan capell:runtime-refresh --no-interaction
```

Do not leave the host's own `php artisan migrate --force` or `php artisan optimize` lines after these.

## Laravel Cloud

Most of the Laravel Cloud guide was run on a real Laravel Cloud project. Its managed queue, storage bucket and `php artisan optimize` build step were not, and the guide marks each step that nobody has run there yet. Its build and deploy commands, managed database, queue, scheduler and storage differ from the recipes above, so follow [Deploy Capell on Laravel Cloud](deploy-on-laravel-cloud.md) from creating the application to the checks after each deploy. Do not paste the Deployer, Forge or Ploi commands into Laravel Cloud.

## Check the deploy

```bash
php artisan capell:doctor
```

## Related guides

- [Deploys and cache refresh](deploy-and-cache-refresh.md)
- [Deploy Capell on Laravel Cloud](deploy-on-laravel-cloud.md)
- [Upgrading Capell](upgrading.md)
