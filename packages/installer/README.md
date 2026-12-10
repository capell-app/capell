# Capell Installer

![Capell Installer package selection and guided setup handoff](docs/assets/readme/hero.jpg)

[![Latest Release](https://img.shields.io/github/v/release/capell-app/installer?style=flat-square&label=release)](https://github.com/capell-app/installer/releases/latest)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/capell-app/installer.svg?style=flat-square)](https://packagist.org/packages/capell-app/installer)
[![Tests](https://github.com/capell-app/capell/actions/workflows/test-full.yml/badge.svg?branch=main)](https://github.com/capell-app/capell/actions/workflows/test-full.yml)
[![PHP Quality](https://github.com/capell-app/capell/actions/workflows/code-quality-and-styling.yml/badge.svg?branch=main)](https://github.com/capell-app/capell/actions/workflows/code-quality-and-styling.yml)
[![PHP](https://img.shields.io/badge/PHP-8.4-777BB4?style=flat-square&logo=php&logoColor=white)](#requirements-and-support-policy)
[![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel&logoColor=white)](#requirements-and-support-policy)
[![Documentation](https://img.shields.io/badge/docs-docs.capell.app-blue?style=flat-square)](https://docs.capell.app)

`capell-app/installer` provides the browser installation workflow for fresh Capell CMS applications. It owns the install routes, progress screens, install guide patches, not-installed dashboard warning, and post-install setup package removal.

Use this package while bootstrapping a new Capell app. It is designed to be removable after setup.

## Package Boundary

Installer owns:

- `/install` browser setup routes and progress/report routes
- Filament install pages and the not-installed dashboard Filament widget
- install guide patch discovery, redacted edit review, stale-input checks, and patch application with recovery paths
- first-admin defaults, default package selection, environment preflight checks, and setup package removal

Installer does not own:

- Core install primitives, package manifests, or migration orchestration
- Admin resources beyond installer-specific pages/widgets
- runtime package management or marketplace install authorisation
- long-term public or admin runtime behaviour after the app is installed

The browser installer works without the Admin panel, but the Filament installer pages and dashboard Filament widget only register when `capell-app/admin` and Filament are present.

## Install

This is the recommended entrypoint for installing Capell. Requiring it pulls in `capell-app/core`; the guided flow then composer-requires the admin and frontend packages you choose. Remove the installer afterwards with `composer remove capell-app/installer`. Prefer to pick packages by hand? Skip this and require `capell-app/core` (plus `admin` or `frontend` as needed) directly. The complete install guide is published at [docs.capell.app](https://docs.capell.app).

```bash
composer require capell-app/installer
```

Open `/install` in the host app to run the browser flow. The route is guarded by `EnsureNotInstalled` unless reinstall is explicitly allowed. The installer package does not require `capell-app/admin`; selecting the admin package in the installer causes Capell to verify Composer can resolve it, require it during setup, scaffold the Filament panel, and then run the admin integration.

The package config supports these setup env values:

| Env var                         | Purpose                                                                                                               |
| ------------------------------- | --------------------------------------------------------------------------------------------------------------------- |
| `CAPELL_SETUP_ALLOW_REINSTALL`  | Allow reinstall only with `APP_DEBUG=true`. Defaults to `APP_DEBUG`; this switch cannot override disabled debug mode. |
| `CAPELL_SETUP_COMPOSER_BINARY`  | Composer binary used by installer checks and commands.                                                                |
| `CAPELL_SETUP_PHP_BINARY`       | PHP CLI binary used by installer checks and commands.                                                                 |
| `CAPELL_SETUP_DEFAULT_PACKAGES` | Comma-separated package list selected by default.                                                                     |
| `CAPELL_SETUP_ADMIN_NAME`       | Prefill the first admin name.                                                                                         |
| `CAPELL_SETUP_ADMIN_EMAIL`      | Prefill the first admin email.                                                                                        |
| `CAPELL_SETUP_ADMIN_PASSWORD`   | Prefill the first admin password as plaintext input; Capell hashes it when the user is created.                       |

Treat `CAPELL_SETUP_ADMIN_PASSWORD`, installer progress URLs, and installer reports as bootstrap secrets. Do not commit real setup credentials, and remove or restrict installer access once the app is installed.

Example local demo defaults:

```dotenv
CAPELL_SETUP_ADMIN_NAME="Demo Admin"
CAPELL_SETUP_ADMIN_EMAIL=admin@example.test
CAPELL_SETUP_ADMIN_PASSWORD=password123
```

Do not pass an encrypted or already-hashed value to `CAPELL_SETUP_ADMIN_PASSWORD`. Use the password you want to type on the login form; Laravel stores the hashed password in the `users.password` column during setup.

Before using the browser installer, generate an operator secret on the server:

```bash
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL; echo time() + 1800, PHP_EOL;'
```

Set the first line as `CAPELL_INSTALLER_BOOTSTRAP_SECRET` and the second line as `CAPELL_INSTALLER_BOOTSTRAP_EXPIRES_AT` in the host environment or `.env`, and rebuild any cached configuration. Open `/install` over HTTPS and enter the secret in the operator bootstrap field. Each state-changing request requires the proof; the browser session retains its hash, and the server checks expiry and rotation on every request. A missing grant, a secret shorter than 32 characters, an expired grant, or an expiry more than 30 minutes away is refused. Renew both values to resume after expiry, and clear them after setup. Removing the installer from the browser is also a state-changing request, so renew the grant first if it has expired. Keep the secret out of URLs, logs, reports and source control.

Browser setup preserves existing database data. A destructive refresh is available only through `php artisan capell:install`, which asks before deleting anything (or `--force` for a deliberate disposable CLI install).

## Runtime Surfaces

- Provider: `Capell\Installer\Providers\InstallerServiceProvider`
- Config: `config/capell-installer.php`
- Routes: `routes/web.php`
- Controller: `Capell\Installer\Http\Controllers\InstallController`
- Form requests: `StoreInstallRequest` validates and normalises the initial install input; `RunInstallStepRequest` validates browser step requests and returns JSON validation errors.
- Middleware: `Capell\Installer\Http\Middleware\EnsureNotInstalled`
- Pages: `InstallCapellPage`, `InstallGuidePage`, `InstallProgressPage`
- Actions: `GetActiveInstallAction`, `RemoveSetupPackageAction`, `ApplyInstallGuidePatchesAction`
- Patch registry: `Capell\Installer\Support\InstallGuide\PatchRegistry`

The delete-installer route delegates to `RemoveSetupPackageAction`, which removes the setup package from the host app after installation. CLI installs remove it with `composer remove capell-app/installer`. Package removal is a final success-only action; failed Composer requirements, Filament scaffolding, package setup, admin integration, or health checks leave `capell-app/installer` installed for retry and debugging.

## Install Guide Patches

Install guide patches are explicit, reviewable changes for common host-app setup tasks. They are the Installer package's main extension point and should be small, idempotent, and safe to re-run.

Patch classes implement the Core-owned `Capell\Core\Support\Patching\Patch` contract, live under `Capell\Installer\Support\InstallGuide\Patches`, and are registered through `PatchRegistry`. Patches that should also run during `capell:install` are contributed to Core's `Capell\Core\Support\Install\InstallPatchRegistry` from the installer service provider. Keep patch behaviour covered by focused tests so a failed patch explains what went wrong instead of leaving a half-edited host file.

The browser installer discovers package and theme choices from Capell package metadata. A package that should appear during setup must be installable by the web PHP process, present in Composer repositories, and described by `capell.json` metadata that the package registry can read. Install-time package selections are checked with Composer before the installer starts mutating the application.

## Verification

From the split repository root, with development dependencies installed, run installer tests after changing installer routes, setup validation, preflight checks, patching, or package removal:

```bash
vendor/bin/pest tests
```

## Requirements And Support Policy

| Surface | Supported versions               |
| ------- | -------------------------------- |
| PHP     | `^8.4`                           |
| Laravel | Host Laravel `^13.0` via Core    |
| Core    | The same release as this package |

Each Capell 1.x minor receives security fixes for at least 24 months from its release date. The latest 1.x minor remains supported while 1.x is current and for at least 12 months after the next major release. Upgrade all installed Capell foundation packages together to the same supported release before requesting a fix. See the [Capell security policy](https://github.com/capell-app/capell/security/policy) for vulnerability reporting.

Support covers the dependency ranges above. When an upstream release reaches its own end of life earlier, upgrading that dependency may be required to receive a safe fix.

## Troubleshooting

| Symptom                                             | Check                                                                                                                | Fix                                                                                                                          |
| --------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------- |
| `/install` is unavailable on a fresh app            | `php artisan route:list --name=capell-installer`                                                                     | Confirm the provider was discovered and run `php artisan optimize:clear`.                                                    |
| `/install` says Capell is already installed         | `InstallerInstallationState::capellIsInstalled()`                                                                    | Use the admin panel, or use `APP_DEBUG=true` with `CAPELL_SETUP_ALLOW_REINSTALL=true` only for a controlled local reinstall. |
| Preflight reports the wrong PHP or Composer binary  | `php artisan config:show capell-installer.php_binary` and `php artisan config:show capell-installer.composer_binary` | Set `CAPELL_SETUP_PHP_BINARY` or `CAPELL_SETUP_COMPOSER_BINARY`, then clear config cache.                                    |
| Optional packages do not appear                     | `composer show vendor/package --available` from the same app                                                         | Fix Composer repositories/auth so the web process can resolve the package.                                                   |
| Default admin fields are blank                      | `php artisan config:show capell-installer.admin_user`                                                                | Set the `CAPELL_SETUP_ADMIN_*` env values or override the config.                                                            |
| Progress says the session expired                   | Check the cache driver and `capell.install.{installId}.*` keys                                                       | Restart the installer with a persistent cache store or use the CLI installer.                                                |
| A guide patch fails                                 | Read the patch `reason()` and matching patch test                                                                    | Fix the host file or update the patch probe/apply logic with regression coverage.                                            |
| Reports/progress pages remain reachable after setup | `composer show capell-app/installer`                                                                                 | Remove the package or restrict access immediately.                                                                           |

## Development

Package development and coordinated verification happen in the [capell-app/capell monorepo](https://github.com/capell-app/capell). Split package repositories are release mirrors; use [docs.capell.app](https://docs.capell.app) for cross-package guidance. See the [contribution guide](https://github.com/capell-app/capell/blob/main/CONTRIBUTING.md), [security policy](https://github.com/capell-app/capell/security/policy), and [licence](https://github.com/capell-app/capell/blob/main/LICENSE.md).

## Related guides

| Page                                   | Covers                                           |
| -------------------------------------- | ------------------------------------------------ |
| [Installer overview](docs/overview.md) | Installer responsibilities and setup boundaries. |

The complete installation and package-selection guides are published at [docs.capell.app](https://docs.capell.app).
