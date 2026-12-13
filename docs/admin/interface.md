# Admin Interface

Capell Admin is the working surface for editors, administrators, and developers who manage structured websites. This guide explains the main screens, what each one is responsible for, and where optional packages extend the workflow.

## Dashboard

The dashboard is the first screen after sign-in. It can show setup health, content activity, cache state, work queues, package state, and diagnostics depending on role and installed packages.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../../packages/admin/docs/images/screenshots/admin-dashboard-dark.png">
  <img src="../../packages/admin/docs/images/screenshots/admin-dashboard.png" alt="Capell Admin dashboard with site context, publishing activity, cache status, and operational cards">
</picture>

[Light](../../packages/admin/docs/images/screenshots/admin-dashboard.png) · [Dark](../../packages/admin/docs/images/screenshots/admin-dashboard-dark.png)

_The dashboard brings editorial work and operational signals together without moving package-specific controls into Core._

Use the site switcher to change the active site context. Many resources, settings, and widgets are site-aware.

Example: an editor responsible for two sites can switch from the primary marketing site to a microsite before creating pages, uploading media, or changing settings. Package widgets can add focused status cards without changing the core dashboard.

## Pages

Pages is the main editorial surface. It lets teams create, edit, reorder, preview, publish, move, duplicate, and delete pages in the selected site.

| Find the page                                                                                                            | Edit its content and settings                                                                                                                                    |
| ------------------------------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| [![Pages list with page hierarchy and publishing state](../images/admin-pages-list.png)](../images/admin-pages-list.png) | [![Page edit form with content and publishing controls](../images/generated/admin/admin-page-edit-form.png)](../images/generated/admin/admin-page-edit-form.png) |

_The list proves the site-scoped hierarchy and state; the edit form is where content, URL, layout, and publishing choices come together._

Core page editing covers the page tree position, type, title, slug, publishing state, content fields, media, and settings. Optional packages can add fields, tabs, actions, and publishing rules.

Moving a parent page carries its descendants with it, even when the tree is deeply nested, and Capell creates redirects for the old URLs. Each save is revisioned: editors can compare changes, undo a page change, and redo it without discarding the history. Drafts can be previewed through the real theme, edit locks prevent concurrent overwrites, and permissions keep each editor's available choices within the boundaries set by administrators and developers.

The page form starts with the content context: site, parent page, internal name, title, slug, and URL preview.

For a normal `/about/team` page, choose the current site, select `About` as the parent page, set the title to `Team`, and keep the generated slug as `team`. Capell uses that tree position to build the public URL and can create redirect records when a published page later moves.

Content stays in the page editor unless a package registers richer fields or section builders. The first-page guide shows the create form and content editor as an ordered workflow rather than repeating them here.

Start with [Create your first page](../getting-started/create-your-first-page.md) when you need the full authoring flow.

### Choose what a page form shows

Each page type decides how much of a page's form editors see, with one setting:

1. Open **Blueprints**, under Design, and edit the page type's blueprint.
2. On the **Frontend** tab, set **Page form shows**:
    - **Title and content**: the title and the content field, with no layout tools. Use it for pages that are just text, such as the error and maintenance pages.
    - **Title, content and layout**: the content field, with the page's layout in its **Layout** tab. This is the default.
    - **Title and layout**: no content field. The page is built from its layout. Content written before the switch is kept, and comes back if you switch again.
3. Save the blueprint.

One page can differ from its page type: open the page, go to its **Layout** tab and set **Page form shows** there. Leave it empty, which names the page type's choice, to follow the page type. Only people who may change the page's layout see this choice. It changes the admin form only; visitors see the same page whichever you choose.

### On a phone

The admin works on a phone for quick edits and checks: correcting text, swapping an image, publishing or unpublishing, and reviewing what is live. In the page editor, Save, Save draft, Preview and More stay in a bar at the bottom of the screen. Tabs that do not fit collapse into a menu. Building or rearranging a layout is a desktop task.

## Suggested Redirects

When a page or redirect is deleted, visitors who follow old links reach the not-found page. On the Redirects page, **More > Suggested redirects** lists the old addresses visitors reached most in the last 30 days, busiest first, with a suggested published page for each: one with the same slug, or else the nearest parent page. Create one redirect from a row, or select several and choose **Create selected**. Each becomes a permanent (301) redirect. An address is left out, with the reason, when it would make a loop or a chain or already has an entry. Only addresses the site once published are listed, and counts depend on analytics collection and visitor consent.

## Sites And Languages

Sites define the public web properties managed in the installation. Languages define the locale set used for URLs, labels, and translated content.

[![Capell sites list](../images/generated/admin/admin-sites-list.png)](../images/generated/admin/admin-sites-list.png)

Use these screens when you need to:

- add or change domains
- control which languages exist for a site
- manage default pages and site relationships

Site records expose the operational details that public resolution depends on: domains, language scope, related sites, contact information, branding, and default page choices.

[![Capell site edit form](../images/generated/admin/admin-site-edit-form.png)](../images/generated/admin/admin-site-edit-form.png)

## Layouts And Themes

Layouts connect page records to frontend rendering. Themes hold presentation records used by the frontend surface and by theme-aware packages.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../../packages/admin/docs/images/screenshots/admin-layouts-list-dark.png">
  <img src="../../packages/admin/docs/images/screenshots/admin-layouts-list.png" alt="Layouts list showing enabled, disabled, used, and unused layout records">
</picture>

[Light](../../packages/admin/docs/images/screenshots/admin-layouts-list.png) · [Dark](../../packages/admin/docs/images/screenshots/admin-layouts-list-dark.png)

_Record-state badges make it clear which layouts are active and which can be reviewed before assignment or removal._

The normal Admin package provides the core management screens. The optional [Layout Builder package](https://docs.capell.app/packages/layout-builder) owns its richer layout editor, fixtures, and screenshot evidence.

[![Theme Library admin workflow](../images/generated/admin/theme-library-admin-flow.png)](../images/generated/admin/theme-library-admin-flow.png)

Example: a site owner can review installed themes, inspect diagnostics, customise brand settings, preview against a real page, then apply the theme globally or to selected sites. The [Theme Library](theme-library.md) page covers that flow end to end.

## Media

Media manages uploaded files and their metadata.

[![Capell media library](../images/admin-media-library.png)](../images/admin-media-library.png)

[![Capell media edit form](../images/generated/admin/admin-media-edit-form.png)](../images/generated/admin/admin-media-edit-form.png)

The default backend uses Spatie MediaLibrary through Capell media contracts. If the Media Library package is installed, the editor workflow stays similar while the [backend changes](../development/configuration.md#core-config).

## Settings

Settings is the core Capell settings surface. Admin, Frontend, Marketplace, and optional packages expose their own settings or control pages from the Extensions area.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/admin-settings-dark.png">
  <img src="../images/admin-settings.png" alt="Capell Settings with first-party configuration groups">
</picture>

[Light](../images/admin-settings.png) · [Dark](../images/admin-settings-dark.png)

_First-party groups share the Settings surface; optional packages keep their controls on package-owned extension pages._

Use the [settings registry](../../packages/admin/docs/settings-schema-registry.md) and a package-owned extension page instead of adding package fields to the core Settings screen.

Example: site-wide branding belongs on the Site record, while package-specific controls belong to the package settings page registered through the settings registry. That keeps the core Settings surface readable as more packages are installed.

## Extensions And Marketplace

Extensions is the admin surface for installed package state, package settings/control pages, and optional Marketplace connection alerts. Local enable, disable, uninstall, and bulk package lifecycle actions stay on the installed Extensions surface.

[![Capell extensions page](../images/generated/admin/admin-extensions-page.png)](../images/generated/admin/admin-extensions-page.png)

The list opens on **Added**, the extensions installed on this site, one per row. **Available** lists what you could add. Counts appear only when something needs acting on: an **Update available** tab and tile when an extension has an update, and a **Needs attention** tile when one has a problem. The address keeps the chosen tab, so it can be bookmarked.

[Marketplace](../../packages/marketplace/docs/overview.md) browsing, account connection, licence activation, diagnostics, heartbeat checks, and install authorisation are available only when `capell-app/marketplace` is installed and enabled.

When the Marketplace package is missing, people who can manage extensions see **Get more extensions** at the top of the Extensions page. It lists the one-off server steps in order: require `capell-app/marketplace` with Composer, run `php artisan capell:upgrade` to create its tables and settings, set `CAPELL_SERVER_SIDE_TOOLING=true` so the server may install extensions itself, clear the config cache, then start or restart a worker on the `capell-marketplace` queue, which reads its settings when it starts. Sites deployed from Git or a build pipeline make the change there instead and leave out the `.env` setting. Once the package is installed, the button becomes **Extensions Marketplace**, where editors choose an extension and Capell runs the install for them. Free extensions need no Capell account. Host requirements are in [Marketplace hosting](../operations/marketplace-hosting.md).

## Reports

Reports collect admin-only diagnostics that help teams find publishing, content, URL, cache, navigation, permission, and install issues before they affect public delivery. Report visibility can be changed per role from Settings, but that only controls navigation; page access still depends on permissions.

Publishing Readiness shows launch-focused page checks such as missing required translations, missing or disabled URLs, missing blueprint or layout dependencies, and publish-window warnings. It links editors back to the affected page when Capell can safely provide an edit URL.

[![Capell publishing readiness report](../images/generated/admin/publishing-readiness-report.png)](../images/generated/admin/publishing-readiness-report.png)

## Site Health

Site Health is the operations view for public delivery. It checks cache status, public-output safety, static generation state, optimiser readiness, queues, failed jobs, server config, and writable paths.

[![Site Health page](../images/generated/admin/site-health-page.png)](../images/generated/admin/site-health-page.png)

Use it before a production launch, after deployments that change frontend output, and after enabling packages that affect cache, themes, queues, or generated assets. Red checks are release blockers unless the team has made an explicit operational exception.

## Recovery Center

The [Recovery Center](recovery.md) is the shell for import-session and recovery workflows. Admin owns the UI surface, while the `capell-app/migration-assistant` package owns the real export, import, and rollback implementation.

[![Capell recovery imports](../images/generated/admin/recovery-imports.png)](../images/generated/admin/recovery-imports.png)

## Users And Permissions

Users, roles, and permissions are managed through Admin. Permissions are tied to the registered resources, pages, and package features available in the installation.

[![Capell users list](../images/generated/admin/admin-users-list.png)](../images/generated/admin/admin-users-list.png)

## Activity And Sitemap

Activity gives administrators a readable audit trail for record changes, including nested before-and-after details where supported.

[![Capell activity log details](../images/generated/admin/admin-activity-log-details.png)](../images/generated/admin/admin-activity-log-details.png)

The Sitemap page gives editors and developers a site-level view of the public page structure before handing the result to a dedicated sitemap package or frontend route.

[![Capell sitemap page](../images/generated/admin/sitemap-page.png)](../images/generated/admin/sitemap-page.png)

## Quick Reference

| Need                                | Screen              |
| ----------------------------------- | ------------------- |
| Create or edit structured content   | Pages               |
| Change domain or locale structure   | Sites and Languages |
| Manage files                        | Media               |
| Adjust core configuration           | Settings            |
| Adjust package-backed configuration | Extensions          |
| Review package install intent       | Marketplace         |
| Review publishing and site health   | Reports             |
| Review import or recovery work      | Recovery Center     |

## Related guides

- [Users and roles](users-and-roles.md)
- [Media management](media-management.md)
