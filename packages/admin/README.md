# Capell Admin

![Capell Admin expanded navigation, page table, editing form, and dashboard workspace](docs/assets/readme/hero.jpg)

[![Latest Release](https://img.shields.io/github/v/release/capell-app/admin?style=flat-square&label=release)](https://github.com/capell-app/admin/releases/latest)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/capell-app/admin.svg?style=flat-square)](https://packagist.org/packages/capell-app/admin)
[![Tests](https://github.com/capell-app/capell/actions/workflows/merge-queue-test-all.yml/badge.svg?event=merge_group)](https://github.com/capell-app/capell/actions/workflows/merge-queue-test-all.yml?query=event%3Amerge_group)
[![PHP Quality](https://github.com/capell-app/capell/actions/workflows/code-quality-and-styling.yml/badge.svg?branch=main)](https://github.com/capell-app/capell/actions/workflows/code-quality-and-styling.yml)
[![PHP](https://img.shields.io/badge/PHP-8.4-777BB4?style=flat-square&logo=php&logoColor=white)](#requirements-and-support-policy)
[![Laravel Compatibility](https://badge.laravel.cloud/badge/capell-app/admin?style=flat)](https://packagist.org/packages/capell-app/admin)
[![Filament](https://img.shields.io/badge/Filament-5.12.1-FDAE4B?style=flat-square&logo=filament&logoColor=000)](#requirements-and-support-policy)
[![Documentation](https://img.shields.io/badge/docs-docs.capell.app-blue?style=flat-square)](https://docs.capell.app)

`capell-app/admin` is the Filament panel package for Capell CMS. It adds the authenticated editor and operator surface for managing Core records, settings, package state, dashboards, permissions, and admin extension points.

Use this package when a Capell install needs a back-office UI. It depends on `capell-app/core` and should not be used to render public frontend output.

## Package Boundary

Admin owns:

- the Filament panel plugin, resources, pages, dashboard Filament widgets, actions, form/table components, policies, and admin routes
- editor workflows for pages, sites, languages, layouts, themes, blueprints, media, redirects, users, roles, settings, package state, and upgrades
- admin extension points for contributed resources, pages, widgets, header tools, form schemas, table queries, relation managers, and validation hooks
- admin settings migrations and admin-specific cache commands

Admin does not own:

- shared content records and migrations; those are Core records
- public request handling or public HTML safety; that is Frontend and frontend add-ons
- marketplace account linking and catalogue install authorisation; that is Marketplace
- migration/import execution; Admin can expose a recovery shell, but the recovery implementation is package-owned
- heavy import handlers; packages register visible import menu entries through `ImportEntryRegistry` and own the execution behind those entries

## Install

Admin is part of `capell-app/capell` and is installed with it. The recommended path is `composer require capell-app/capell` → `php artisan capell:install`, which asks only for your email. To add Admin to an application that has `capell-app/core` alone:

```bash
composer require capell-app/admin
php artisan capell:admin-install
php artisan capell:admin-setup
```

The full foundation installer may call Admin setup for you. On existing apps, use:

```bash
php artisan capell:upgrade
php artisan capell:admin-clear-cache
```

The admin entrypoint is controlled by `CAPELL_ADMIN_PATH`; `CAPELL_ADMIN_DOMAIN` can move the panel to a dedicated host. Clear config cache after changing either value.

## Runtime Surfaces

- Provider: `Capell\Admin\Providers\AdminServiceProvider`
- Config: `config/capell-admin.php`
- Entrypoint helper: `Capell\Admin\Support\AdminPanelEntrypoint`
- Routes: `routes/web.php`
- Main resources: `ActivityResource`, `BlueprintResource`, `LanguageResource`, `LayoutResource`, `MediaResource`, `PageResource`, `PageUrlResource`, `RedirectResource`, `SiteResource`, `ThemeResource`, `UserResource`
- Main pages: `ExtensionsPage`, `SettingsPage`, `SiteHealthPage`, `SitemapPage`, `UpgradePage`
- Main commands: `capell:admin-install`, `capell:admin-setup`, `capell:admin-clear-cache`, `capell:admin-cache-widgets`, `capell:admin-cache-configurators`

`ActivityResource` includes a detail view that expands nested JSON changes into readable before-and-after rows for audit review.

Admin routes include a signed theme preview route and authenticated internal API routes under the configured admin path. Theme preview URLs are temporary admin URLs with `signed` middleware, site access checks, and `no-store` response headers; do not embed them into public output, cached HTML, or long-lived editor content.

## Extension Points

Use the documented extension points instead of extending Filament resources directly:

| Need                                                     | Extension point                                              |
| -------------------------------------------------------- | ------------------------------------------------------------ |
| Contribute a resource or page                            | `CapellAdmin::contributeToAdminSurface(...)`                 |
| Register a dashboard Filament widget                     | `CapellAdmin::registerDashboardFilamentWidget(...)`          |
| Add page form fields                                     | `PageSchemaExtender::TAG`                                    |
| Add site form fields                                     | `SiteSchemaExtender::TAG`                                    |
| Add admin toolbar actions                                | `AdminToolItem::TAG`                                         |
| Adjust tables, edit pages, exports, or relation managers | the matching tagged extender interface                       |
| Add settings UI                                          | `SettingsSchemaRegistry::register()` from the owning package |

### Read-only save consequences

Implement `Capell\Admin\Contracts\EditorImpact\EditorImpactConsequencePlanner`
and tag the implementation with its `TAG` to contribute typed
`EditorImpactConsequenceData` to the existing Media and Layout impact previews
and the confirmation the Page editor shows on **Save** when other content
depends on the page.
Core does not import optional cache or search packages. The host or package
adapter resolves the real work and supplies translated labels, exact scoped
counts, bounded URL examples and, when measurable, an approximate duration and
its basis. The adapter must restrict affected surfaces to the current actor's
accessible sites, perform no writes and dispatch no work.

Consequences are informational and excluded from existing save-validation
fingerprints and reconciliation surface keys. Opening the Page preview is the
only action needed to compute its consequences; typing and autosave do not
compute them. Media and Layout retain their existing render cadence.

Normal extension work should use the extenders and registries above. The advanced `php artisan capell:admin-publish-resources [--type=<group>] [--resource=<label-or-class>] [--force]` command publishes registered admin resources into the host application for direct customisation. Published copies become host-maintained and can drift from package updates.

## Data And Permissions

Admin operates mostly on Core models. Admin-owned persistence is limited to settings migrations and admin-specific operational state.

Policy and permission behaviour must be registered globally, not only through a Filament resource. Marketplace contributes additional permission-aware surfaces when it is installed.

All editor-facing labels, notifications, and validation messages should use package translation files. Prefer Filament label method overrides over static label properties.

## Verification

From the split repository root, with development dependencies installed, run Admin package tests after changing resources, policies, settings schemas, or panel registration:

```bash
vendor/bin/pest tests
```

For resource or schema changes, include the matching focused test file first. For UI behaviour, verify the real Filament panel with a disposable admin account rather than stopping at the login screen.

## Requirements And Support Policy

| Surface  | Supported versions               |
| -------- | -------------------------------- |
| PHP      | `^8.4`                           |
| Laravel  | `^13.0`                          |
| Filament | `^5.12.1`                        |
| Core     | The same release as this package |

Each Capell 1.x minor receives security fixes for at least 24 months from its release date. The latest 1.x minor remains supported while 1.x is current and for at least 12 months after the next major release. Upgrade all installed Capell foundation packages together to the same supported release before requesting a fix. See the [Capell security policy](https://github.com/capell-app/capell/security/policy) for vulnerability reporting.

Support covers the dependency ranges above. When an upstream release reaches its own end of life earlier, upgrading that dependency may be required to receive a safe fix.

## Troubleshooting

- Missing navigation usually means the resource/page contribution was not registered, a permission blocks it, or the package cache is stale.
- Missing fields in an editor form should be checked at the tagged extender and settings schema level before editing first-party resources.
- If Admin appears on the wrong host or path, check `CAPELL_ADMIN_PATH`, `CAPELL_ADMIN_DOMAIN`, and cached config.
- If theme preview stops working after an entrypoint change, regenerate preview links against the current admin host/path; signed URLs are host/path-sensitive.
- If cache commands do not affect newly added blocks or configurators, confirm the package registered its block/configurator classes and rerun the matching admin cache command.

## Development

Package development and coordinated verification happen in the [capell-app/capell monorepo](https://github.com/capell-app/capell). Split package repositories are release mirrors; use [docs.capell.app](https://docs.capell.app) for cross-package guidance. See the [contribution guide](https://github.com/capell-app/capell/blob/main/CONTRIBUTING.md), [security policy](https://github.com/capell-app/capell/security/policy), and [licence](https://github.com/capell-app/capell/blob/main/LICENSE.md).

## Related guides

| Page                                                                              | Covers                                                      |
| --------------------------------------------------------------------------------- | ----------------------------------------------------------- |
| [Admin overview](docs/overview.md)                                                | Admin responsibilities and the package docs index.          |
| [Admin multi-language](docs/admin-multi-language.md)                              | Admin language records, translations, and user preferences. |
| [Admin tool registry](docs/admin-tool-registry.md)                                | Header tools and admin utility actions.                     |
| [Dashboard Filament widget customisation](docs/dashboard-widget-customization.md) | Registering and overriding dashboard Filament widgets.      |
| [Marketing dashboard contributions](docs/dashboard-marketing.md)                  | Contributing editor-focused marketing actions and widgets.  |
| [Event registry](docs/event-registry.md)                                          | Admin lifecycle event subscriptions.                        |
| [Permissions and approval](docs/permissions-and-approval.md)                      | Role and approval rules around publishing.                  |
| [Resource registration](docs/resource-registration.md)                            | Contributed resources and admin surface lookup.             |
| [Replacing a page's view](docs/resource-page-views.md)                            | A host Blade view for a page, keeping its logic.            |
| [Schema hooks](docs/schemas/hooks.md)                                             | Extending admin form schemas.                               |
| [Settings schema registry](docs/settings-schema-registry.md)                      | Package settings in the admin settings surface.             |
| [User menu registry](docs/user-menu-registry.md)                                  | User menu item registration.                                |
| [User resource customisation](docs/user-resource-customization.md)                | User form fields, panels, relation managers, and bridges.   |

The complete admin, extension, and troubleshooting guides are published at [docs.capell.app](https://docs.capell.app).
