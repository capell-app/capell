# Capell CMS

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/capell-readme-hero.jpg">
  <img alt="The Capell wordmark on a faint drafting grid, above the lines “Extensible Laravel CMS” and “Strict coding standards. Extend it, never fork it.”" src="docs/images/capell-readme-hero-light.jpg">
</picture>

[![Foundation 1.x](https://img.shields.io/badge/Foundation-1.x-2F855A?style=flat-square)](docs/operations/support-policy.md)
[![Test Matrix](https://img.shields.io/github/actions/workflow/status/capell-app/capell/merge-queue-test-all.yml?event=merge_group&style=flat-square&label=test%20matrix&logo=githubactions&logoColor=white)](https://github.com/capell-app/capell/actions/workflows/merge-queue-test-all.yml?query=event%3Amerge_group)
[![First-party packages](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2Fcapell-app%2Fcapell%2Fmain%2Fdocs%2Freference%2Freadme-engineering-metrics.json&query=%24.package_count&label=first-party%20packages&style=flat-square&color=2F855A)](docs/packages/catalog.md)
[![Core Pest tests](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2Fcapell-app%2Fcapell%2Fmain%2Fdocs%2Freference%2Freadme-engineering-metrics.json&query=%24.test_count&label=Core%20Pest%20tests&style=flat-square&color=2F855A)](docs/standards/coding-standards.md)
[![Coverage](https://img.shields.io/codecov/c/github/capell-app/capell?style=flat-square&logo=codecov&logoColor=white)](https://app.codecov.io/gh/capell-app/capell)
[![PHP](https://img.shields.io/badge/PHP-8.4-777BB4?style=flat-square&logo=php&logoColor=white)](https://www.php.net/releases/8.4/en.php)
[![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel&logoColor=white)](#requirements)

**A Laravel CMS you extend, never fork.**

Capell is an open-source Laravel CMS, built from the ground up on Filament. It covers what you expect from a CMS, and adds the structure that keeps a long-lived site maintainable:

- **Separate layers, each with one job.** Core holds the content model. Admin is the Filament workspace for editors. Frontend handles public routing, themes and delivery. Editing state never reaches public pages, and you render them with Blade, Livewire, Inertia or your own stack.
- **Extension points instead of patches.** Packages add fields, widgets, themes, workflows and integrations through typed registries and stable contracts. You never edit Core to add a feature.
- **Verified extensions you can trust.** Each verified extension shows its migrations, data access and removal path before you install it.
- **A planned upgrade process.** Upgrades run through Capell's own commands, with logged steps, health checks and declared rollback rules. Public API baselines are tracked between releases, and `php artisan capell:upgrade --dry-run` shows what an upgrade will do before you run it.

### Included with the free Capell CMS packages

- **Page history and recovery.** Compare revisions, then roll back or forward with the audit trail intact.
- **Preview on your real theme.** Unsaved edits render through a private, expiring link.
- **Structured pages.** Page types, approved layouts and reusable blocks. Editors compose pages, and your templates decide how they look.
- **Multi-site and multilingual.** Run separate sites and languages from one Laravel application.
- **Admin and permissions.** Filament resources with explicit, granular permissions.
- **Artisan operations.** Commands to install, inspect, diagnose and maintain the site.

Search, SEO, forms, publishing workflow, themes and more are available as [extensions in the Marketplace](https://capell.app/extensions).

### Edit on the page itself

Click a headline, a picture or a section on the page and change it in the panel beside it. The visual editor shows your real theme, on desktop, tablet and phone widths. It comes with the free Layout Builder package, which a standard install adds.

![A home page in the visual editor, with the headline selected and its settings beside the page](docs/images/capell-visual-editor.jpg)

[Change your home page in the visual editor](docs/getting-started/create-your-first-page.md#change-your-home-page-in-the-visual-editor)

## What Capell replaces in a custom Filament build

Custom Filament resources are a good fit for a few stable records. Capell earns
its place when Pages, URLs, previews, history, upgrades and extensions need one
maintained contract.

| Recurring CMS work | Custom Laravel and Filament build                                                               | With Capell CMS                                                                                             |
| ------------------ | ----------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------- |
| Page families      | Design fields, forms, URLs, redirects and templates again for every new family.                 | Define one blueprint and URL contract, then let the application render every page of that type.             |
| Preview            | Build and maintain a second rendering path that can drift from the public site.                 | Preview unsaved content through the application's real theme and templates.                                 |
| Recovery           | Decide how revisions, comparison, conflicts and restore should work after an editor needs them. | Compare any saved Page version, validate the target, then roll backward or forward without erasing history. |
| Upgrades           | Maintain project-specific migration notes, health checks and recovery steps.                    | Run repeatable install and upgrade commands with durable logs, diagnostics and declared rollback rules.     |
| Extension          | Accumulate application glue or patch the CMS whenever the project grows.                        | Add Composer packages through typed extension points instead of changing core.                              |

## Install

Add Capell to a Laravel 13 application:

```bash
composer require capell-app/capell
php artisan capell:install
```

The install asks only for your email, then sets up everything else. It ends with the site link and a sign-in link, which opens **Set up your site**: there you name the site and say what it is for. It needs PHP 8.4+, Composer and a database Laravel can reach; SQLite is enough. Node.js 20.19+ or 22.12+ is needed only to build styles and scripts of your own. On an application you already run, back up the database first and see [Existing Laravel applications](docs/getting-started/install-matrix.md#existing-laravel-applications).

[Open the guided demo](https://capell.app/demo) · [Try a disposable demo locally](docs/getting-started/install-matrix.md#try-the-demo) · [Create your first page](docs/getting-started/create-your-first-page.md) · [Add a custom page field](docs/getting-started/add-a-custom-page-field.md) · [Documentation](docs/README.md)

Paid extensions install from Marketplace in Admin, or by hand with a short-lived credential. See [Paid package access](docs/getting-started/install-matrix.md#paid-package-access). Need JSON for a separate frontend? See the [API package](https://docs.capell.app/packages/api/).

## Screenshots from capell.app

These captures show Capell administering [capell.app](https://capell.app) — the Capell website is itself a Capell site, so what you see below is the product managing real production pages.

![Capell Pages list showing real published pages with publish states, layouts, and SEO overview](docs/images/capell-app-pages-list.png)

| Editing a page                                                                                                           | What visitors see                                                                                             |
| ------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------- |
| ![Capell page editor with real page content, publishing state, and AI assistant](docs/images/capell-app-page-editor.png) | ![The capell.app public homepage rendered by the Capell frontend](docs/images/capell-app-public-homepage.jpg) |

See [how a page edit reaches the public site](docs/architecture/page-edit-to-public-site.md) and the [site metrics page](docs/admin/site-metrics-page.md).

## Optional features ship as Composer packages

Capell keeps Foundation lean and grows through packages, so the CMS can expand
with the application instead of arriving as a monolith. The free core stands
on its own; optional packages add focused capabilities when the project earns
the need for them. [Browse the current feature catalogue](https://capell.app/features).

Optional capabilities arrive as Laravel packages you add when the work needs them. Before installing one, verify its distribution channel, maturity, supported Capell/Laravel/Filament versions, data access, migrations, support terms, and removal path — the [package catalogue](docs/packages/catalog.md) distinguishes foundation contracts from optional package documentation, and the live [extensions directory](https://capell.app/extensions) is the authority for what is currently installable.

Package authors should start with the [extension-point chooser](docs/packages/extension-point-chooser.md) and [package authoring guide](docs/packages/README.md). Capell packages extend registries and lifecycle contracts instead of patching host classes. See [extension points for package authors](docs/packages/extension-points-for-package-authors.md) for the contribution map.

## How Capell is built on Laravel

There is no separate runtime and no parallel framework to learn. Capell is plain Laravel — Eloquent models, Actions, events, queues, and Filament resources — developed in this open monorepo and published to Packagist as ordinary Composer packages.

Page schemas are defined by **blueprints**: define a page type's fields once, then extend the schema per project instead of writing another bespoke resource. Underneath is a slim, strictly typed and well-tested core. Filament editing and public rendering stay completely separate, while new capabilities plug in through normal Laravel packages instead of core patches.

![Page-centred domain map connecting Site, Blueprint, Layout, Theme, Translation, PageUrl, Language, and SiteDomain](docs/images/capell-page-identity-graph.svg)

_The Page holds identity and hierarchy. Its blueprint defines structure, its translations hold localised content, its URLs locate it, and its layout connects content to presentation._

[Canonical Mermaid source](docs/images/capell-page-identity-graph.mmd) · [Detailed Core relationship map](docs/reference/core-erd.md)

The free Capell CMS packages are MIT-licensed and install from public Packagist repositories without a Capell account. Paid marketplace packages remain commercially licensed and use separate commercial terms and entitlement-scoped Composer access; the [licensing page](https://capell.app/licensing) explains the split.

The free Capell CMS consists of four packages:

| Package     | Composer name            | Responsibility                                                                                                                             |
| ----------- | ------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------ |
| Core        | `capell-app/core`        | Sites, languages, pages, URLs, layouts, themes, media, translations, settings, revision history, upgrade foundations, and registries       |
| Admin       | `capell-app/admin`       | Filament resources, editor workflows, page recovery UI, settings, users, diagnostics, and admin extension points                           |
| Frontend    | `capell-app/frontend`    | Public routing, site context, themes, [typed resources](packages/frontend/docs/frontend-resources.md), render hooks, and response delivery |
| Marketplace | `capell-app/marketplace` | Extension discovery, install authorisation, and package acquisition contracts                                                              |

## Customise and apply themes

Themes use one Admin screen, **Themes**: change the colours and fonts of the theme in use, **Preview** another one with your own pages, then **Use this theme**. Only you see the preview. Look at a change with real content before making it active, and keep theme presentation in the Laravel application rather than in page records.

Read [Choose your frontend](docs/frontend/choose-your-frontend.md) to compare a Capell theme with your own Blade, Livewire, Inertia or a separate frontend. Read [Theme Library](docs/admin/theme-library.md) to operate installed themes or [Creating custom themes](docs/packages/creating-custom-themes.md) to own the Blade, assets, settings, and compatibility contract yourself. Marketplace themes are only installable when their listing states a released distribution path and compatible Capell line; the [theme gallery](https://capell.app/extensions/themes) shows what each ships on the public web.

## Upgrades, rollback and backups

Preview upgrades before applying them:

```bash
php artisan capell:upgrade --dry-run
php artisan capell:upgrade
php artisan capell:doctor
```

Rollback is available only for recorded upgrade steps that implement a safe rollback:

```bash
php artisan capell:rollback --step=<step-id> --dry-run
php artisan capell:rollback --step=<step-id> --force
```

Backups are a separate operational contract. Configure database and media backups, offsite retention, monitoring, and scratch restores in the host application; then use Capell's backup health and restore tooling to verify that configuration. Page history does not recover a lost database or media store.

Read these before production:

- [Upgrading and rollback](docs/operations/upgrading.md)
- [Database and media backups](docs/operations/backups.md)
- [Site health](docs/operations/site-health.md)
- [Lockdown and break-glass access](docs/operations/lockdown.md)
- [Export and exit](docs/operations/export-and-exit.md)

## Requirements

| Tool     | Supported versions                                            |
| -------- | ------------------------------------------------------------- |
| PHP      | 8.4+                                                          |
| Laravel  | 13.x                                                          |
| Filament | 5.12.1+ (`^5.12.1`)                                           |
| Database | MySQL 8+, MariaDB 10.5+, PostgreSQL 16+, or SQLite            |
| Node.js  | Optional, for your own styles and scripts: 20.19+ or 22.12+   |
| Composer | 2.7+                                                          |
| Runtime  | PHP-FPM or Laravel Octane (Swoole, RoadRunner, or FrankenPHP) |

Required PHP extensions and writable paths are listed in the [Install guide](docs/getting-started/install.md). The shipped product line is 1.x; use the latest compatible tag rather than a branch name in customer applications. The `capell-app/capell` package is the version-aligned aggregate of Core, Admin, Frontend and Marketplace, and the one package to require.

For the shipped 1.x line, each minor receives security fixes for at least 24 months from its release date. The latest 1.x minor remains supported while 1.x is current and for at least 12 months after the next major release; the 24-month minimum still applies. See the [support window and LTS policy](docs/operations/support-policy.md) and [security policy](SECURITY.md) for the exact contract.

## Pricing, support, security, and licence

- [Current pricing and commercial availability](https://capell.app/pricing)
- [Licensing and package access](https://capell.app/licensing)
- [Support boundaries](https://capell.app/support)
- [Security policy](SECURITY.md)
- [MIT licence](LICENSE.md)

Commercial facts live on the Capell website so this README does not preserve stale prices, package counts, discounts, or checkout claims. The free Capell CMS packages are MIT-licensed. Paid marketplace packages remain commercially licensed under their separate terms; public visibility never grants protected package access. See [LICENSE.md](LICENSE.md) for the free packages’ terms.

## Contributing to this repository

[![Quality Gates](https://img.shields.io/github/actions/workflow/status/capell-app/capell/code-quality-and-styling.yml?branch=main&style=flat-square&label=quality%20gates&logo=githubactions&logoColor=white)](https://github.com/capell-app/capell/actions/workflows/code-quality-and-styling.yml)
[![PHPStan Level 8](https://img.shields.io/badge/PHPStan-level%208-777BB4?style=flat-square&logo=php&logoColor=white)](https://github.com/capell-app/capell/actions/workflows/code-quality-and-styling.yml)
[![Parameters Typed](https://img.shields.io/badge/parameters%20typed-99.2%25-2F855A?style=flat-square)](https://github.com/capell-app/capell/actions/workflows/code-quality-and-styling.yml)
[![Dependencies Audited](https://img.shields.io/badge/dependencies-audited-885630?style=flat-square&logo=composer&logoColor=white)](https://github.com/capell-app/capell/actions/workflows/code-quality-and-styling.yml)

This source monorepo contains the four foundation packages and their release-contract tests. Applications install it as `capell-app/capell`, as [Install](#install) shows.

```bash
composer test
composer lint
composer analyze
composer preflight
```

See [CONTRIBUTING.md](CONTRIBUTING.md) for repository setup, Docker harness use, path repositories, release checks, and pull-request expectations.

## Getting help

Ask a question or share what you are building in [GitHub Discussions](https://github.com/capell-app/capell/discussions).
