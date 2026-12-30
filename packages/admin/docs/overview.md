# Capell Admin

## What This Package Adds

**Available. Foundation package. No schema impact for package tables.**

Capell Admin provides the Filament admin surface for Capell. It turns Core records into editor and operator screens for pages, sites, media, themes, users, permissions, reports, settings, package state, and site operations.

After install, admins and editors can manage content, review site health, configure package settings, manage installed extensions, inspect activity, run reports, and use package-contributed tools from one Filament panel.

Admin extends these Capell surfaces:

- Filament resources for Core records, including pages, sites, languages, layouts, themes, media, URLs, redirects, roles, users, activity, and extensions.
- Filament pages for dashboard, settings, reports, site health, sitemap, upgrade, and extension management.
- Admin header tools, user menu items, dashboard Filament widgets, resource actions, schema hooks, settings schemas, and report pages.
- Admin-facing package settings through the settings schema registry.

## Recovery and setup controls

Pages, Media, Layouts and Sites restore from their own lists. Choose **Only deleted records** in the list's filter, or follow the link in the message that appears after a delete; each deleted record then shows **Restore** in its row. Restoring a layout brings back its containers as they were when it was deleted. The list keeps to the sites and records the person may see, and the restore and permanent-delete policies still apply. An old bookmark to `/recently-deleted` opens the deleted pages.

Settings preserve saved dashboard visibility, including an intentionally empty main dashboard. **Restore recommended main dashboard layout** resets the main layout in the form; Save applies it without resetting Extensions. Explicit install/setup repair remains available for legacy configuration.

The default image source must belong to the allowed image-source preset. Older inconsistent configuration still falls back to an allowed source at runtime, and individual fields can impose narrower restrictions.

The admin language follows the enabled user preference, falling back to `app.locale`; public language follows the resolved site and route. The language setup section links to authorised user and site settings without changing that precedence.

Site Health lists only what fails or needs somebody to act. Passing checks, and notes about parts the site does not use or that could not be measured, are in one closed part. Unused optimiser tool/profile prerequisites are such a note. Optimiser capability registration, pipeline configuration, generated artefacts and outstanding database queue work keep active readiness checks applicable. Failed and in-flight critical-CSS diagnostics remain visible independently. Tools must be available to the worker running generation; a web-host check does not prove worker readiness. Normal stylesheet delivery remains available.

## What Admin gives developers and teams

- **For developers:** Admin is the package boundary for Filament resources, schema extension, policies, settings pages, dashboard Filament widgets, and admin events. Packages extend Admin through documented registries instead of editing core resources.
- **For teams:** Editors get a consistent publishing workflow, media library, settings surface, reports, and operational checks without each package inventing its own admin pattern.

## Screens And Workflow

Select any screenshot to open the full-resolution image.

| Dashboard                                                                                                                                                                                                                                                                                                                                                                                                                                                                    | Pages                                                                                                                                                                                                                                                                                                                                             |
| ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| <picture><source media="(prefers-color-scheme: dark)" srcset="images/screenshots/admin-dashboard-dark.png"><img src="images/screenshots/admin-dashboard.png" alt="Admin dashboard with site context and operational cards"></picture><br>[Light](images/screenshots/admin-dashboard.png) · [Dark](images/screenshots/admin-dashboard-dark.png) · [Mobile](images/screenshots/admin-dashboard-mobile.png) · [Mobile dark](images/screenshots/admin-dashboard-mobile-dark.png) | <picture><source media="(prefers-color-scheme: dark)" srcset="images/screenshots/admin-pages-list-dark.png"><img src="images/screenshots/admin-pages-list.png" alt="Pages list with page hierarchy and publishing state"></picture><br>[Light](images/screenshots/admin-pages-list.png) · [Dark](images/screenshots/admin-pages-list-dark.png)    |
| **Media library**                                                                                                                                                                                                                                                                                                                                                                                                                                                            | **Site Health**                                                                                                                                                                                                                                                                                                                                   |
| <picture><source media="(prefers-color-scheme: dark)" srcset="images/screenshots/admin-media-list-dark.png"><img src="images/screenshots/admin-media-list.png" alt="Media library with file details, owners, and usage links"></picture><br>[Light](images/screenshots/admin-media-list.png) · [Dark](images/screenshots/admin-media-list-dark.png)                                                                                                                          | <picture><source media="(prefers-color-scheme: dark)" srcset="images/screenshots/site-health-page-dark.png"><img src="images/screenshots/site-health-page.png" alt="Site Health page with public delivery and cache checks"></picture><br>[Light](images/screenshots/site-health-page.png) · [Dark](images/screenshots/site-health-page-dark.png) |

### Site metrics

[![Site metrics page showing four compact stat cards with daily sparklines](images/screenshots/site-admin-metrics-page.png)](images/screenshots/site-admin-metrics-page.png)

The Site metrics page keeps registered global metrics compact and comparable. Each card shows the current value, its definition, and a daily trend over the retained window.

### Publishing workflow

| Page status                                                                                                                                                 | Bulk publishing                                                                                                                                |
| ----------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------- |
| [![Page publish status panel](images/screenshots/publish-status-panel.png)](images/screenshots/publish-status-panel.png)                                    | [![Bulk publish pages action](images/screenshots/bulk-publish-pages.png)](images/screenshots/bulk-publish-pages.png)                           |
| **Revert selected pages to draft**                                                                                                                          | **Rollback preview**                                                                                                                           |
| [![Bulk revert-to-draft confirmation preserving current content](images/screenshots/bulk-revert-to-draft.png)](images/screenshots/bulk-revert-to-draft.png) | [![Page history rollback preview](images/screenshots/page-history-rollback-preview.png)](images/screenshots/page-history-rollback-preview.png) |

The bulk confirmation proves that reverting hides selected pages from visitors without discarding their content. The rollback preview proves the separate, append-only page-history recovery path.

### Page history and layout choices

The history timeline shows saved changes before an editor opens the rollback preview. The layout selector identifies disabled and unused layouts before selection. In a layout editor, wrapper and body views are searchable choices from their separate `LayoutViewRegistry` registrations. Leave either choice blank to use the default. An unavailable saved view must be cleared, replaced or registered again before saving.

Bulk moves offer parents eligible for at least one selected page. Mixed-site selections can move only the pages belonging to the chosen parent's site. The result names viewable moved and skipped pages, including recursive or permission-related skips; the server rechecks eligibility when the action runs.

| Surface               | Light                                                                           | Dark                                                                                              |
| --------------------- | ------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------- |
| Page history timeline | [Timeline](images/screenshots/page-history-timeline.png)                        | [Timeline in dark mode](images/screenshots/page-history-timeline-dark.png)                        |
| Rollback preview      | [Preview](images/screenshots/page-history-rollback-preview.png)                 | [Preview in dark mode](images/screenshots/page-history-rollback-preview-dark.png)                 |
| Layout selector       | [Layout choices](images/screenshots/admin-page-layout-select-record-states.png) | [Layout choices in dark mode](images/screenshots/admin-page-layout-select-record-states-dark.png) |

### Media workflow

Health filters match every applicable issue, so an image missing both alt text and credit appears in both filters. The primary badge still shows one issue; its tooltip lists them all. Healthy contains only records without issues.

Use **Open file or video** or **Copy public link** to obtain a generated URL for a publicly stored file, or the canonical source of an external video. **Copy file name** remains separate. Private files show that a public link is unavailable and retain their authorised delivery method.

| Replace an upload                                                                                                                                    | Set a focal point                                                                                                                           |
| ---------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------- |
| [![Replace a media upload](images/screenshots/06-media-replace-upload.png)](images/screenshots/06-media-replace-upload.png)                          | [![Set a media focal point](images/screenshots/07-media-edit-focal-point.png)](images/screenshots/07-media-edit-focal-point.png)            |
| **Localized metadata**                                                                                                                               | **Frontend rendering**                                                                                                                      |
| [![Edit localized media metadata](images/screenshots/08-media-edit-localized-metadata.png)](images/screenshots/08-media-edit-localized-metadata.png) | [![Rendered media on the frontend](images/screenshots/10-frontend-media-rendering.png)](images/screenshots/10-frontend-media-rendering.png) |

Screenshots:

- Admin index screen: dashboard, Pages index, Media index, Extensions index, and package reports.
- Create/edit screen: Pages create/edit, Media edit, Sites, Layouts, Themes, Users, Roles, and other resources.
- Settings/configuration screen: package-aware settings pages and settings schema contributors.
- Frontend output: not rendered by Admin. Preview and source-map actions hand off to Frontend or authoring packages.
- Package detail or install intent screen: Admin exposes extension entry points; Marketplace owns marketplace detail and install intent screens.
- Carousel steps: not applicable for Admin.

## Technical Shape

- Service provider: `Capell\Admin\Providers\AdminServiceProvider`.
- Filament panel: `AdminPanelProvider` registers the Capell panel, resources, pages, widgets, middleware, auth, avatars, and plugin integration.
- Config: admin settings, dashboard settings, report visibility, header navigation, and package extension registries.
- Settings migrations: Admin settings, header navigation tree, configurator path hints, and report visibility.
- Filament resources/pages: page, site, language, layout, theme, media, URL, redirect, role, user, activity, extensions, settings, reports, site health, sitemap, upgrade, and dashboard pages.
- Livewire components: command palette, info banner, header navigation tree, and admin tools.
- Routes: signed theme preview, page-tree API, profile language update, SVG avatars, and protected extension asset delivery.
- Policies/permissions: role and permission sync actions, Shield integration, default role permissions, and resource policies.
- Events/listeners: admin lifecycle events, event registry, dynamic event listeners, and activity actions.
- Jobs/queues: upgrade notification and admin operation jobs where required.
- Blade views/components: Filament pages, settings views, reports, widgets, and admin-only assets.
- Extension hooks: tool registry, user menu registry, resource registration, schema hooks, dashboard Filament widgets, settings schema registry, report registration, and resource header actions.

## Data Model

Admin does not own the main CMS schema.

Admin connects to Core records and package records through Filament resources:

- Core content records: pages, sites, languages, media, layouts, themes, URLs, redirects, translations, extensions, and permissions.
- Admin notification subscriptions and failed job inspection models.
- Settings records installed from Admin settings migrations.

Migration impact:

- Admin has settings migrations and an upload ownership registry schema migration.
- Core creates shared tables used by Admin, including admin notification subscriptions.

Deletion and retention:

- Admin delegates destructive content operations to Core Actions and package Actions.
- Activity, audit, failed-job, and notification data are retained by their owning tables and policies.

## Install Impact

- Admin navigation: adds the Capell Filament panel, resource navigation, dashboard Filament widgets, system pages, reports, settings, and extension management.
- Permissions: syncs Capell permissions and default role permissions.
- Public routes: none. Admin routes are authenticated or signed as appropriate.
- Database changes: installs Admin settings records; Core owns the data tables.
- Config keys: admin panel path, settings, report visibility, dashboard Filament widgets, header navigation, and package extension registries.
- Queues or scheduled tasks: upgrade notifications and package-contributed admin jobs may run through the queue.
- Cache tags or invalidation paths: admin widgets, configurators, settings schemas, resources, permissions, and package caches can be cleared by Admin commands.

## Common Pitfalls

- Skipping `php artisan capell:admin-sync-permissions` can hide resources or actions for non-super-admin users.
- Adding user-facing strings directly to Filament classes bypasses translation conventions.
- Adding package UI by editing Admin resources directly makes upgrades harder; use schema hooks, resource registration, or tagged extenders.
- Rendering admin identifiers, field paths, signed editor URLs, or package internals in public output violates frontend authoring safety.
- Testing Admin only at the login screen misses permission, navigation, and policy regressions.
- Dashboard Filament widgets and reports should use Actions for domain work rather than embedding queries in the widget class.

### Filament CSS layer order

Applications with a non-trivial admin design should use Filament's custom Vite theme flow: import Filament's theme stylesheet in the application's `resources/css/filament/{panel}/theme.css`, add `@source` entries for the application's and package-provided Blade/PHP class producers, register it with the panel's `viteTheme()` call, and build it with Vite. That file owns normal admin tokens, components, utilities, and custom styles.

The application theme cannot, however, repair the order of a separately registered Filament stylesheet. Filament renders registered extension stylesheets before the panel's Vite theme, and CSS layer order is fixed by the first layer declaration encountered. An extension stylesheet that starts with `@layer components` can therefore make the later theme's base reset override component utilities. Admin registers `resources/css/filament/admin/layer-order.css` as a request-loaded `Css` asset and emits it at `PanelsRenderHook::STYLES_BEFORE`, establishing Tailwind's order before any registered package styles load.

Admin's own styles follow it at the same hook, as published assets: `capell-admin.css` for Capell's elements and `capell-panel.css` for Filament's elements in Capell's panel. An application's theme does not import them and loads after them. Neither file uses a CSS layer, so only theme rules outside every `@layer` can override them; a rule inside a layer, such as `@layer components`, cannot. An application that adds Capell to its own panel gets only `capell-admin.css`, on Capell's screens.

Keep this prelude in the Filament asset pipeline. Do not copy it into an application's Vite theme or replace it with an inline style: both are too late when another registered stylesheet declared a layer first. The Admin install and upgrade commands run `filament:assets`, which publishes the asset; the application Vite build produces the hashed custom theme separately. After installing or upgrading Admin, verify both the published prelude and the Vite theme independently, then inspect their order in the rendered authenticated admin HTML if styling is missing.

## Quick Start

1. Install with `composer require capell-app/capell`, which brings Admin with Core.
2. Run `php artisan capell:install` on a new application, or `php artisan capell:upgrade` on one that already has Capell.
3. Open the Capell admin panel and verify the dashboard, Pages resource, Media resource, Settings, and Site Health page.

## Next Steps

- [Admin multi-language](admin-multi-language.md)
- [Admin tool registry](admin-tool-registry.md)
- [Dashboard Filament widget customisation](dashboard-widget-customization.md)
- [Event registry](event-registry.md)
- [Header navigation tree](header-navigation-tree.md)
- [Marketing dashboard contributions](dashboard-marketing.md)
- [User resource customisation](user-resource-customization.md)
- [Resource registration](resource-registration.md)
- [Replacing a page's view](resource-page-views.md)
- [Settings schema registry](settings-schema-registry.md)
- [Presentation and interactions](presentation-and-interactions.md)
- [User menu registry](user-menu-registry.md)
- [Schema hooks](schemas/hooks.md)
- [Permissions and approval](permissions-and-approval.md)
- [Reports](reports.md)

See [Keyboard shortcuts](keyboard-shortcuts.md) for the default keyboard map.
