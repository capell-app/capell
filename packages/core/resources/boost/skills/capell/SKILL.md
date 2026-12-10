---
name: capell
description: Capell CMS architecture, public-output safety, extension points, SiteSpec import, demo installs and Marketplace operations for a Capell application. Use when writing or reviewing code in a Capell application that touches page types, schemas, rendering, caching, settings or extension points.
---

# Capell CMS

Use this skill for Capell-specific architecture in your application. Keep context small: read only the reference file that matches the task. To build or restyle a site from Capell's themes, layouts, widgets and packages, start with `capell-site-building`.

## Defaults

- `declare(strict_types=1);` in PHP files.
- PHP 8.4 compatible code: typed class constants are allowed; avoid PHP 8.5+ syntax.
- Explicit parameter and return types, including closures.
- Descriptive names; no single-letter or cryptic variables.
- User-facing strings use translations. Filament labels use method overrides.

## Architecture

- Domain behaviour belongs in Actions (for example `app/Actions`, or `src/Actions` in a package you write).
- UI, resources, controllers, commands, and Livewire delegate to Actions.
- Use Data objects for request, form, wire, API, and JSON-cast boundaries.
- Extend Capell through the registries below. Never edit `vendor/capell-app/*` or publish Core schemas to change them.

## Public Output Safety

- Anonymous and non-admin output must never reveal authoring HTML, scripts, markers, model IDs, field paths, labels, selectors, permissions, package names, or signed editor URLs.
- Public Blade must not query the database or lazy-load relationships. Pass hydrated render data in.
- Rendering, cache, theme, or beacon changes need tests proving anonymous and non-admin safety.

## Extension Points

- Page types: `CapellCore::registerPageType(new PageTypeData(...))`.
- Component aliases: `CapellCore::registerComponent()` / `registerComponents()`.
- Model morph aliases: `CapellCore::registerModels([...])`.
- Model behavior: `CapellCore::registerModelInterceptor()`.
- Form fields: `PageSchemaExtender::TAG`.
- Table queries: `PageTableExtender::TAG`.
- Lifecycle/subscribers: `CapellCore::subscriberManager()->subscribe(...)`.
- Admin events: `AdminEventRegistry::register(...)`.
- Blade hooks: `RenderHookRegistry::register(RenderHookLocation::X, ...)`.
- Settings: `SettingsSchemaRegistry::register()` and `registerSettingsClass()`.
- Cache dependencies: `CacheInvalidationRegistry::registerDependency()`.
- Package-owned SiteSpec blocks: implement `SiteSpecApplier` and register it with `SiteSpecApplier::TAG`.
- Never use `php artisan capell:admin-publish-schemas`.

## SiteSpec Import

- Core owns deterministic SiteSpec validation and import; commercial packages own AI generation and provider calls.
- Import a local JSON contract with `php artisan capell:site-spec-import path/to/site-spec.json`.
- Export a site with `php artisan capell:site-spec-export <site-id> --output=site-spec.json`; the file is byte-identical while the site is unchanged, so it can live in Git. `capell:site-spec-import --diff --site=<id>` shows each change line by line without writing.
- Navigation is applied by an installed package through the `navigation` SiteSpec applier.
- Remote logo and page images must use the declared HTTPS origin and pass public-DNS, size, and image-type checks.
- Full contract, registration, and security details live in `references/site-spec.md`.

## Voyager Migration

- Migrate a Voyager site with `voyager-importer:inventory`, then `voyager-importer:import` (preview first, `--execute` to write). Read `references/voyager-migration.md` before running either.

## Fresh Demo Install

- To verify a fresh demo setup, run `php artisan capell:install --force --demo`. `--force` deletes all tables and data without asking and is refused when `APP_ENV` is `production`.
- Without `--force`, an unattended install where Capell is already installed stops without changing anything.
- For prompt-free agent runs, include required prompt options: `--url=<url>`, `--packages=all` or `--packages=...`, `--theme=default` and `--admin-email=...`. Sign in with `php artisan capell:admin-login-link <email>`.
- Full details and option mapping live in `references/commands.md`.

## Marketplace Operations

- Browse and review extensions before changing Composer state. The review is authoritative for dependencies, maturity, entitlement, and host readiness.
- Install one package with `php artisan capell:extension-install vendor/package` after Composer has made it available. Use the queued install when the host reports `Automated`; follow the deployment or manual instructions for other capability tiers.
- Run one-click or bulk updates from the admin. Updates use the same preflight, queue, health-check, and Package Operations timeline as installs.
- Uninstall through the admin flow so the extension-owned lifecycle runs before package removal. Data deletion is a separate explicit choice. Check dependants first.
- Diagnose the host with `php artisan capell:doctor`. Do not bypass process-execution, release-writeability, shared-cache, or timeout-chain failures.
- Marketplace jobs use their configured named queue. Keep the displayed `queue:work --queue=...` command supervised and confirm Package Operations advances beyond `queued`.
- Use Package Operations to cancel, retry, resolve, or copy redacted diagnostics. A retry creates a linked attempt and preserves the earlier evidence.

## References

- `references/architecture.md`: schema, models, routing, morph map, bootstrap order.
- `references/extending.md`: full extension point examples.
- `references/commands.md`: Capell commands and cache operations.
- `references/site-spec.md`: deterministic import contract and package-owned appliers.
- `references/voyager-migration.md`: Voyager Importer commands, order of work, rules and what is not imported.
- `references/testing.md`: Pest patterns and integration coverage.

## Verification

- Test Actions directly where possible.
- Start with the narrowest Pest file/package, then broaden for shared contracts or public rendering.
- Common checks: `php artisan test --compact`, `vendor/bin/pint --dirty` and `php artisan capell:doctor`.
