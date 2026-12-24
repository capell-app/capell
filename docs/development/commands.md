# Capell CLI Command Index

This page is the short command map for the host packages in this repository.

`php artisan list capell` shows the everyday commands:

- set up and maintain: `capell:install`, `capell:upgrade`, `capell:doctor`, `capell:backup:create`, `capell:user`, `capell:package-cache:clear`;
- extend and style: `capell:extension-install`, `capell:extension-uninstall`, `capell:make:extension`, `capell:make:page-type`, `capell:make:theme`, `capell:theme:activate`, `capell:frontend-after-install`.

The host packages' other commands are hidden from the list but run by name, and `php artisan help <command>` still describes them. Optional add-on packages decide what their own commands show.

## Core

| Command                         | Use it for                                                                       |
| ------------------------------- | -------------------------------------------------------------------------------- |
| `capell:install`                | Run the main installer, optional demo setup, package setup, and first user       |
| `capell:upgrade`                | Run Capell upgrade phases, migrations, registered steps, and cache cleanup       |
| `capell:rollback`               | Roll back a recorded upgrade step                                                |
| `capell:doctor`                 | Run installation and environment checks                                          |
| `capell:health`                 | Run bounded operational checks (`--json` for monitoring)                         |
| `capell:repair-page-tree`       | Put every page back under its own parent in the page tree (`--check` only looks) |
| `capell:publish-migrations`     | Publish Capell migrations or selected migration files                            |
| `capell:delete-migrations`      | Delete published migration files for an extension                                |
| `capell:tables:adopt`           | Record the creating migration of a Capell table that lost its row                |
| `capell:publish-components`     | Publish frontend Blade component views                                           |
| `capell:cache-components`       | Cache registered component metadata                                              |
| `capell:clear-components-cache` | Clear cached component metadata                                                  |
| `capell:package-cache`          | Refresh cached installed package metadata                                        |
| `capell:package-cache:clear`    | Build that metadata again; `--only-clear` only removes it                        |

## Extension Lifecycle

| Command                                   | Use it for                                                                      |
| ----------------------------------------- | ------------------------------------------------------------------------------- |
| `capell:extension-install`                | Run install workflows for one or more installed extension packages              |
| `capell:extension-files`                  | Put the public files of every active extension, and the admin's files, in place |
| `capell:extension-uninstall`              | Uninstall extensions, optionally deleting extension data or Composer packages   |
| `capell:extensions:repair-composer-drift` | Repair Composer-actionable drift between `capell_extensions` and Composer state |
| `capell:extension-audit`                  | Validate a package directory or `capell.json` against extension contracts       |
| `capell:extension-playground`             | Inspect an extension from a package name, directory, or manifest path           |
| `capell:package:lint`                     | Lint package manifests, naming, versions, assets, and extension contracts       |
| `capell:make:extension`                   | Scaffold a local package with a minimal or full manifest profile                |
| `capell:make:theme`                       | Scaffold a theme with conditional frontend CSS registration                     |

## Developer Makers

| Command                 | Use it for                                                                                                      |
| ----------------------- | --------------------------------------------------------------------------------------------------------------- |
| `capell:make`           | Preview or run any maker registered in `MakerRegistry`                                                          |
| `capell:make:action`    | Generate an Action class under `App\Actions`                                                                    |
| `capell:make:data`      | Generate a Laravel Data class under `App\Data`                                                                  |
| `capell:make:extender`  | Generate a `PageSchemaExtender`                                                                                 |
| `capell:make:schema`    | Generate a schema class                                                                                         |
| `capell:make:blueprint` | Generate a blueprint subject model and its test (the deprecated `capell:make-type` alias writes the same model) |

The maker hub accepts `--dry-run`, `--force`, `--name=`, `--type=`, `--source=`, `--livewire`, and `--database` where a maker supports them. Use `capell:make --dry-run` before writing files when you are checking a generator.

## Demo And Test Data

| Command             | Use it for                                                            |
| ------------------- | --------------------------------------------------------------------- |
| `capell:faker`      | Create local test content, optionally including package-provided data |
| `capell:core-faker` | Create core-only local test content                                   |

These are development helpers. Do not run them against production data.

## Admin

| Command                                  | Use it for                                                            |
| ---------------------------------------- | --------------------------------------------------------------------- |
| `capell:admin-install`                   | Install admin package requirements and optionally integrate a panel   |
| `capell:admin-setup`                     | Create initial admin data and wire Capell into a Filament panel       |
| `capell:admin-upgrade-summary-email`     | Send the configured upgrade summary notification                      |
| `capell:admin-clear-cache`               | Clear Capell admin cache and package cache                            |
| `capell:admin-cache-widgets`             | Cache discoverable admin widgets                                      |
| `capell:admin-clear-widgets-cache`       | Clear discoverable admin widget cache                                 |
| `capell:admin-cache-configurators`       | Cache registered configurators                                        |
| `capell:admin-clear-configurators-cache` | Clear registered configurator cache                                   |
| `capell:admin-publish-resources`         | Publish selected admin resources for advanced app-level customisation |

Do not use older schema publishing commands unless the installed package version still exposes them. Current admin customisation should prefer configurators, extenders, bridges, and resource contributions.

## Frontend

| Command                           | Use it for                                     |
| --------------------------------- | ---------------------------------------------- |
| `capell:frontend-install`         | Run frontend install work                      |
| `capell:frontend-after-install`   | Build frontend assets after package install    |
| `capell:frontend-upgrade`         | Run frontend package upgrade work              |
| `capell:frontend-tailwind-assets` | Aggregate package Tailwind sources and plugins |

Static-site generation, sitemap generation, and demo commands are supplied by optional packages in a consuming app. `capell:frontend-tailwind-assets` (Tailwind aggregation) ships in `capell-app/frontend`. `php artisan list capell` shows only the everyday commands. Hidden commands still run; confirm one with `php artisan help <command>`.

Common optional owners:

| Command                     | Package                     |
| --------------------------- | --------------------------- |
| `capell:static-site`        | `capell-app/html-cache`     |
| `capell:xml-sitemap`        | `capell-app/site-discovery` |
| `capell:admin-demo`         | `capell-app/demo-kit`       |
| `capell:demo-kit-full-demo` | `capell-app/demo-kit`       |

## Repository Scripts

These commands are defined in the root `composer.json` or `package.json`:

| Script                             | Use it for                                                                    |
| ---------------------------------- | ----------------------------------------------------------------------------- |
| `composer prepare`                 | Discover Testbench packages                                                   |
| `composer test:fast`               | Run the sharded fast Pest command while developing                            |
| `composer test`                    | Run the full Pest test suite                                                  |
| `composer lint`                    | Apply Pint formatting across the repository (alias of `cs:fix`)               |
| `composer lint:changed`            | Run Pint, Prettier, and ESLint over changed files only                        |
| `composer analyze`                 | Run the full PHPStan configuration (alias of `analyze:full`)                  |
| `composer analyze:source`          | Analyse package source only — the fast iteration loop, not a gate             |
| `composer analyze:tests`           | Analyse test suites only — the fast iteration loop, not a gate                |
| `composer preflight`               | Run all standard gates and report every independent failure                   |
| `composer preflight:all`           | Apply Rector and Pint, then report all repository-wide gate failures          |
| `composer preflight:fix`           | Apply Rector, Pint, and Prettier changes, then run `preflight:all`            |
| `composer check:root-docs`         | Ensure no unexpected Markdown files are added to the repository root          |
| `composer check:docs-links`        | Ensure all relative documentation links resolve                               |
| `composer check:docs-orphans`      | Ensure every docs page is reachable from the docs entry points                |
| `composer check:docs-requirements` | Ensure requirement tables agree with `composer.json` constraints              |
| `composer check:docs-commands`     | Validate fenced Foundation Artisan examples against the live command registry |
| `composer check:docs-env`          | Ensure documented env vars are read by code or explicitly allowlisted         |
| `composer serve`                   | Build and serve the Testbench workbench                                       |
| `npm run screenshots`              | Capture docs screenshots through the configured screenshot runner             |
| `npm run screenshots:check`        | Validate docs screenshot manifests through the configured screenshot runner   |
| `npm run docs:publish`             | Sync the local core docs into the external docs app and build it              |

### Script vocabulary and tooling traps

The formatting, Rector and analysis script names mean the same thing in capell-4 and capell-packages-4. `cs:fix` and `cs:check` are the real Pint definitions; `lint` and `lint:check` are aliases of them. `rector` (alias of `rector:all`) is a full write, `rector:changed` a changed-file write, `rector:check` a changed-file dry run and `rector:all:check` a full dry run. In capell-4 the full runs (`rector`, `rector:all`, `rector:all:check`) go through `scripts/rector-all.sh`, which refuses to start over the whole repository outside a `heavy run` or CI and prints the heavy command to use; a run given paths starts anywhere. Rector and Pint start as many workers as the `heavy run` holds slots (two outside heavy); `CAPELL_RECTOR_WORKERS` overrides Rector. `analyze` is `analyze:full`; `analyze:source` is the fast iteration loop.

- Host and container share the bind-mounted repo, and `phpstan.neon` pins `tmpDir` to `var/phpstan/full`. A cache holding paths from the other context raises internal errors such as `phar:///home/capell/current/... is not a file`; it is a cache collision, not a code error. Docker masks `var/` with the `capell-var` named volume to keep the two apart, so do not delete the volume to share a cache. A worktree has its own `var/`, so the same branch can pass there and fail in the primary checkout; compare the cached path provenance before reading code.
- `scripts/` run straight from the PHP binary and mostly do not load the Composer autoloader, so Rector rules that assume a booted application (facade, `throw_if`, `sleep()` and `time()` rewrites) produce code that fatals; `rector.php` skips those rules for `scripts/`. `rector:changed` only visits changed files (the committed diff against the base branch, or staged files with `--staged`), so run `rector:all` after any Rector or rector-laravel bump.

## Naming Rules

- Host commands use `capell:<name>` or `capell:<package>-<verb>`.
- Optional add-ons may add their own `capell:<package>-<verb>` commands.
- Do not copy command names from old planning notes; check the source or run `php artisan help <command>` so command documentation reflects shipped behaviour.

The docs command gate discovers fenced `php artisan capell:*` examples across the Markdown tree. Put `<!-- capell-docs-commands: optional-package -->` immediately before a fence only when its command is registered by a separately installed companion package; the gate rejects that marker for commands already registered by Foundation.

See [Artisan commands](artisan-commands.md) for the longer command reference with common options.
