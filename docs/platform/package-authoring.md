# Package Authoring

Capell treats package authoring as a platform surface, not a side effect of Laravel auto-discovery. A package should declare what it owns in `capell.json`, route runtime work through provider buckets, and keep public output safe for anonymous users and cached HTML.

A finished package appears to site owners on the admin Extensions page, with its declared metadata, health, and lifecycle controls:

![Capell admin Extensions page listing installed packages with health and lifecycle controls](../images/generated/admin/admin-extensions-page.png)

For the complete third-party path from scaffold through a rendering proof and
Marketplace submission, read [Extension and theme development](../../packages/core/docs/extension-development.md).

## Scaffold First

Use the existing `capell:make:extension` command to create new packages:

```bash
php artisan capell:make:extension
php artisan capell:make:extension vendor/example --profile=minimal --path=packages --name="Example"
php artisan capell:make:extension vendor/example-tools --profile=full --path=packages --premium
```

Interactive mode asks for the package name, scaffold profile, target directory, and display name when they are missing. Non-interactive scripts must pass `package`, `--profile`, and `--path`. `capell:make-extension` still works as a deprecated alias and prints the new name.

## Reference packages to copy

Two published Capell packages are small enough to read end to end. Copy their structure, not their code wholesale:

- [`capell-app/extension-cookbook`](https://github.com/capell-app/extension-cookbook) is a learning package. It declares all four lifecycle Actions, a Layout Builder widget, a public route, a health check, a doctor command and admin pages, and its admin coverage list shows which extension points it demonstrates.
- [`capell-app/referer`](https://github.com/capell-app/referer) is a small production package: metadata, install, runtime and admin provider buckets, a migration, an admin report, a dashboard widget, a health check and a scheduled prune command, with no lifecycle Actions.

Both repositories are published from Capell's package monorepo. A pull request opened against either one is forwarded there.

## Profiles

`minimal` creates the smallest useful package:

- Composer metadata and PSR-4 autoloading.
- Manifest v3 with all provider buckets present.
- A Composer-discovered package provider extending `AbstractPackageServiceProvider`, with an empty `runtime` bucket.
- Translations, README, a `phpunit.xml.dist`, a Testbench `TestCase`, a manifest test, and a [companion package contract](../packages/testing-packages.md#companion-package-contract) test.

`full` creates live, harmless examples:

- Metadata, install and admin providers in their manifest buckets, plus the Composer-discovered package provider.
- A package-owned console command, available before enablement from the install bucket.
- A persistent settings class, its settings migration, and an Extensions management form.
- A working Layout Builder content block with typed input and render Data objects, registered only while the package is installed and enabled. It is part of a page's own text: find it with **Edit with blocks**, then **Add content block**, in the page form. **Add a widget** in the visual editor lists widgets saved on the site, so it does not offer this one; the package's README says how to add one there.
- Package-owned widget CSS and JavaScript assets.
- Tests for manifest validity, the companion package contract, settings save and reload, and the widget's disabled and enabled behaviour, including escaped public output.

Neither profile generates render hooks or Actions. See [Standalone package harness](../packages/testing-packages.md#standalone-package-harness) for the generated `TestCase`.

## Safety Rules

Public package output must not expose admin or editor details. Widgets, render hooks, and Blade views should receive hydrated public state from Actions or view models, not query models directly. Cached HTML must remain safe to serve to anonymous visitors, signed-in users, admins, crawlers, and static exports.

Use the generated tests as the baseline, then add package-specific tests for settings, commands, admin surfaces, routes, migrations, and frontend rendering before release.

## Lifecycle Actions

Install, setup, after-install and uninstall work that can run from the web UI or Marketplace must be implemented as Actions, not nested Artisan commands. Add lifecycle classes that implement `Capell\Core\Contracts\PackageLifecycleAction` and declare them in `capell.json`. The scaffold writes all four keys as `null`; set the ones your package needs:

```json
{
    "actions": {
        "install": "Vendor\\Example\\Actions\\InstallExamplePackageAction",
        "setup": "Vendor\\Example\\Actions\\SetupExamplePackageAction",
        "afterInstall": "Vendor\\Example\\Actions\\AfterInstallExamplePackageAction",
        "uninstall": "Vendor\\Example\\Actions\\UninstallExamplePackageAction"
    }
}
```

`uninstall` runs during `capell:extension-uninstall` and the admin uninstall, after Capell has checked that no installed package depends on yours and before it removes the package's published migrations and marks it uninstalled. Use it to remove what your install or setup Action created outside your own tables, such as pages, settings or scheduled work. If it throws, the uninstall stops and the package stays installed. Table data is deleted only when the operator passes `--delete-data` or `--delete-package`, so the Action must not drop tables itself.

Console commands may remain as thin CLI adapters for developers, but they should delegate to the same Action. Web-triggered lifecycle work will prefer these Actions and will not fall back to legacy commands.

## Install In An App

Require published packages normally, then let Capell run the package's declared
install lifecycle. Composer only makes the package discoverable; until
`capell:extension-install` has run, the manifest is read but the package stays
disabled and its install Action has not run:

```bash
composer require vendor/example
php artisan optimize:clear
php artisan capell:package-cache:clear
php artisan capell:extension-install vendor/example --dry-run
php artisan capell:extension-install vendor/example
```

The dry run prints the install plan (lifecycle Actions, migrations and the
install parameters the package declares) without running anything, so review it
before the real run. Pass declared parameters with `--url`, `--sites`,
`--languages`, `--user`, `--assets` or a repeatable `--param=name=value`; omit the
package name to choose from the extensions that are not yet installed, or add
`--include-installed` to re-run the workflow for one that is. Clear both caches
again whenever `capell.json` changes, or a warm app keeps using the previous
manifest.

Installation does not publish assets, select a site's theme or prove that
anything renders. For the asset publish and frontend build steps and for
checking the public output, follow
[Load the package in a development app](../../packages/core/docs/extension-development.md#3-load-the-package-in-a-development-app)
and [Prove it renders](../../packages/core/docs/extension-development.md#5-prove-it-renders).

For local development, point the app at the package directory you are actively
working on. A consuming app can keep local extensions inside its own
`packages/` directory:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "packages/*",
            "options": {
                "symlink": true
            }
        }
    ]
}
```

Then require the package by Composer name:

```bash
composer require vendor/example:@dev
```

Use the wildcard path repository when one app should load several local packages. For one package only, point Composer at that package path:

```bash
composer config repositories.vendor-example path packages/example
composer require vendor/example:@dev
```

## Share On Marketplace

Before sharing a package, tag a release, run package tests, and audit the manifest:

```bash
php artisan capell:extension-audit packages/example
```

Marketplace-ready packages should have aligned `composer.json` and `capell.json` names, clear `marketplace` metadata, screenshots where useful, support notes in the README, and a normal Composer install path through Packagist, private Composer, VCS, or another configured repository.

## Related guides

- [Packages](../packages/README.md)
- [Package anatomy](../packages/package-anatomy.md)
- [Package checklist](../packages/package-checklist.md)
- [Extension point chooser](../packages/extension-point-chooser.md)
- [Build an extension end to end](../packages/build-extension-end-to-end.md)
