# Your first session

> **Learn Capell · Stage 3 of 6 · about 10 min** · Previous: [Hello world](hello-world.md) · [All stages](capell-learn.md) · Next: [How Capell works](how-capell-works.md#the-core-model)

You've run `php artisan capell:install` and it finished without errors. This guide covers what to do next — from logging in for the first time to finding your way around Admin. For the guided path, read "Log in", "The dashboard" and "Configure your site settings" now; the rest can wait until after your first page.

If you haven't installed Capell yet, start with the [quickstart](quickstart.md), or the [Install guide](install.md) for an existing application. Before opening Admin, run `php artisan capell:frontend-after-install --apply --no-interaction` unless the installer recorded a successful resource rebuild. This command installs registered frontend dependencies and builds production assets once; then start the application. Frontend preparation and a passed doctor check do not by themselves verify built assets.

---

## Log in

Open `/admin` in your browser. Log in with the account the installer created, or with the existing account you selected during installation. `--user=` selects an existing account as the default content author; it does not set or change that account's login credentials.

If the login screen appears, the Filament panel is registered.

If you can't log in, check that your `APP_URL` in `.env` matches the address you're visiting, and that the account has the super-admin role (`super_admin` by default, configurable with `capell.roles.super_admin`).

---

## The dashboard

After logging in you land on the dashboard. Before clicking anything, take a moment to locate three things:

The **site switcher** sits in the top bar, just before the global search field (on small screens it moves to the top of the sidebar). Capell is multi-site from the start, and everything you edit in the admin is scoped to whichever site is selected here. If you only have one site, it'll show its name. If you installed with `--demo`, there may be two or three demo sites. Pick the right one before you start editing.

The **sidebar** on the left is your main navigation. Its groups are **Website** (Pages), **Media**, **Design** (Layouts, Themes, Blueprints), **Users** (Users, Roles) and **Settings** (Sites, Settings), plus anything your approved packages add. Which groups you see depends on your role.

The **top bar** has a **Tools** button with a wrench icon (shown to global administrators), the site switcher, a global search field and your user account menu. **Tools** opens a menu that includes **Clear all site caches**.

Use **Tools > Clear all site caches** when a saved or published change does not appear on the frontend. If that does not fix it, check [Published pages still show old content](../operations/troubleshooting.md#published-pages-still-show-old-content). If the page never generates, check [Published pages never generate](../operations/troubleshooting.md#published-pages-never-generate) and confirm a queue worker is running.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../../packages/admin/docs/images/screenshots/admin-dashboard-dark.png">
  <img src="../../packages/admin/docs/images/screenshots/admin-dashboard.png" alt="Admin dashboard with site switcher, navigation, search, and operational widgets">
</picture>

[Light](../../packages/admin/docs/images/screenshots/admin-dashboard.png) · [Dark](../../packages/admin/docs/images/screenshots/admin-dashboard-dark.png)

If you installed with `--demo`, the widgets will already show sample content. If not, most widgets will show empty states — that's expected.

---

## Create your first page

Go to **Pages** in the sidebar. You'll see either an empty tree (fresh install) or the demo page hierarchy.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/admin-pages-list-dark.png">
  <img src="../images/admin-pages-list.png" alt="Pages workspace with hierarchy, publishing state, type, and actions">
</picture>

[Light](../images/admin-pages-list.png) · [Dark](../images/admin-pages-list-dark.png)

Before exploring the rest of Admin, publish one useful page:

1. Select the intended site. Open an existing page to edit, or choose **New page** and a page type.
2. Follow [Create your first page](create-your-first-page.md) to add a short piece of useful content and [optionally an image](create-your-first-page.md#add-an-image-optional).
3. [Save a draft, preview and publish](create-your-first-page.md#preview-and-publish), then check the canonical public URL in a private browser window. Your new content should be visible without an Admin login.

The page guide covers the fields and recovery steps. Continue this tour after that public check succeeds. See [Blueprints](types.md) for the rules that determine each page type’s fields.

---

## Set up navigation (after your first page)

A published page is available at its URL before you add a menu link. If the Navigation package is installed, open **Navigation** in the sidebar to build a menu; otherwise return to this step when your site needs one.

Navigation appears in the **Website** group next to Pages.

Create a navigation record (or edit the one the installer created), add items pointing to your pages, and save. How the navigation renders depends on your frontend theme — it's wired up in a Blade view or a navigation widget.

Navigation is multi-language. Each item stores a label per locale, so if you're running a bilingual site, you edit the labels once and translate them rather than maintaining duplicate menus.

---

## Understand the content model (optional)

Before you build more pages, it's worth spending two minutes on how Capell organises everything:

```
Site → Page (page type / blueprint, layout) → body content
```

Your **site** is a public website with its own domains, languages, settings and page tree. All pages belong to a site.

**Pages** live in a tree. A page's URL is built by joining its ancestors' slugs — so a page with slug `team` nested under a page with slug `about` gets the URL `/about/team`. Move a page under a different parent and its URL changes automatically; Capell creates a redirect from the old URL.

A **page type** (its blueprint) decides which fields you see when you edit a page. A **layout** is the theme's template the page renders into, and several pages can share one. Changing a blueprint or a layout affects every page that uses it; editing a page's content affects only that page.

The **body** of a page starts as formatted text. If the page type uses blocks, the body becomes a set of reorderable **body blocks** (block types come from the optional Block Library package).

Two optional packages add more structure when a page needs it:

- **Layout widgets** (optional [Layout Builder](../packages/layout-builder.md)) are reusable rendered units placed in named areas of a layout, composed as `page -> layout -> containers -> widgets -> widget assets`.
- **Content sections** (optional [Content Sections](../packages/content-sections.md), which builds on Layout Builder) are ready-made, reusable sections such as a hero or FAQ.

A draft is simply a page whose publishing state is draft. A **workspace** (optional Publishing Studio) is a separate sandbox for staging many edits together; you do not need one to save a draft.

You don't need any of this immediately. Start with flat pages, get comfortable with the basic editing flow, and add Layout Builder or Content Sections when you need them. [Build a page](building-pages.md) helps you choose.

---

## Configure your site settings

Two screens matter early on:

**System > Sites** holds each site's name, URL and domains, languages and active theme. Open your site and check these first; the site name and default language come from here.

**System > Settings** holds installation-wide options: the HTML editor, dashboard widgets, image sources, frontend caching and minification. The "Host integration locale" field there does not choose the admin or public language.

SEO defaults such as a fallback description or Open Graph image come from the optional SEO Suite package, not from Settings.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/admin-settings-dark.png">
  <img src="../images/admin-settings.png" alt="Capell Settings with site, language, and frontend configuration groups">
</picture>

[Light](../images/admin-settings.png) · [Dark](../images/admin-settings-dark.png)

---

## Next steps

- [How Capell works](how-capell-works.md#the-core-model) (Learn Capell stage 4) explains the Site, Page, URL, Blueprint, Layout and Theme behind what you have just used.

Dive deeper (optional): [Create your first page](create-your-first-page.md) walks through the editor field by field.

From here, the path depends on what you're building.

**Building a simple site?** Create your main pages, link them in Navigation, and work through the SEO fields once the content is settled. The [Admin interface guide](../admin/interface.md) covers every section of the admin in more detail.

**Need reusable layout widgets or ready-made sections?** Install the [Layout Builder](../packages/layout-builder.md) and [Content Sections](../packages/content-sections.md) approved packages from the [catalogue](../packages/catalog.md#capell-foundation). Layout Builder adds the container-and-widget layer to the page editor; Content Sections adds the section library on top.

**Setting up for a team?** Configure roles under **Users > Roles**, then add people under **Users > Users**. Choose **Invite someone** to email them a link to choose their own password, or **New user** to set a password yourself and pass it on securely. **Invite someone** appears only when you can grant at least one role. The [Permissions & approval guide](../../packages/admin/docs/permissions-and-approval.md) covers how site-scoped roles work.

**Running multiple sites or languages?** See [Multi-site & multi-lingual](../../packages/core/docs/multi-site-multi-lingual.md) before creating more content.

**Extending Capell with custom page types or widgets?** See [Extending Capell](../../packages/core/docs/extending-capell.md) for the extension points that let you add functionality without touching core code.

**Something isn't working?** [Troubleshooting](../operations/troubleshooting.md) covers the common first-run problems. For stale public pages, start with [Debugging public output](../frontend/debugging-public-output.md). For deployment and runtime checks, use [Site Health](../operations/site-health.md). For command ownership, use the [Capell CLI command index](../development/commands.md).
