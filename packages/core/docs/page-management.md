# Page Management

Pages are the core building block of a Capell site. This document explains how the page hierarchy works, how URLs are built and maintained, the publishing workflow, and how to use page blueprints.

---

## The Page Hierarchy

Capell stores pages in a tree structure with unlimited depth. A typical site might look like this:

```
Home
├── About
│   ├── Our Team
│   └── Our Story
├── Services
│   ├── Consulting
│   └── Development
└── Contact
```

Every page can have a parent, and every parent can have any number of children. Each page stores its parent, and that is what decides where it belongs. Capell also numbers the pages in a nested set, which keeps lists in order. If the two ever disagree, the parent is right: deleting, restoring, moving and changing addresses follow the parents, and never reach a page of another site.

### When several people change pages at once

Creating, moving, deleting and restoring a page take turns, so two pages never get the same place. The wait is normally a fraction of a second. If another change takes more than ten seconds, the page is not saved, the form keeps what was typed, and a message asks the person to try again. Saving a page without moving it waits for nobody.

### Checking and repairing the page tree

Before changes took turns, pages created at the same moment could end up in the wrong place. **Site health** and `php artisan capell:doctor` say when that has happened. This puts them right:

```bash
php artisan capell:repair-page-tree --check
php artisan capell:repair-page-tree
```

The first command only reports. The second works out every place again from the parents, keeps pages with the same parent in the order they are in, and changes no address, status or date. A page whose parent is missing or on another site goes to the top level, and the command lists it so that you can choose a parent.

[![Pages list showing the hierarchy backed by Core page records](images/screenshots/core-page-structure.png)](images/screenshots/core-page-structure.png)

_The nested page structure is the behaviour this section explains: parents establish public paths and children can be queried and reordered as a subtree._

### Creating child pages

In the admin panel, when editing or creating a page, set the **Parent** field to place the page within the hierarchy. Pages can be reordered and reparented via drag-and-drop in the page list.

---

## URL Management

### How URLs are built

Each page has a **slug** — a URL-friendly version of its name. Capell builds the full URL path by combining slugs from the page's ancestry:

```
/services/consulting
 ↑         ↑
 slug of   slug of child
 parent    page
```

When using multiple languages, each page stores a separate slug per locale, and the URL is built from the localized slugs of all ancestors.

### Automatic URL updates

When you change a parent page's slug, Capell automatically rebuilds the URLs of all descendant pages. You do not need to update child pages manually.

### URL history and redirects

When a page's URL changes (because its own slug or a parent's slug changed), Capell records the old URL and sets up an automatic 301 redirect. This prevents broken links and preserves search engine rankings.

Page URLs can also be created with the **Redirect** type. Use this when a new page replaces an existing public URL: create the page at its new canonical location, then add a redirect Page URL for the old path. The old URL stays in the Page URL table as a redirect record instead of requiring a hidden duplicate page or a one-off route.

This is the preferred workflow for migrations and content consolidation:

1. Create the replacement page with the correct site, language, parent, slug, blueprint, and layout.
2. Confirm the page's current URL is the canonical destination.
3. Add a Page URL with type **Redirect** for the old path, such as `/old-services`.
4. Set the redirect target to the new page URL, such as `/services`.
5. Use a permanent redirect when the old URL should be retired for search engines and inbound links.

Redirect Page URLs are site and language scoped, so add one per language or site variant that had a public legacy URL. The source path must be a path such as `/old-services`; absolute external URLs belong in the redirect target when you are sending traffic to another domain.

Manual redirects are stored as page URL records too. To redirect every request on a site/language to another domain while keeping normal domain resolution, create a manual redirect with source `/*` and an absolute target URL such as `https://example.com`. Capell appends the requested path and query string, so `/products/widget?ref=old` redirects to `https://example.com/products/widget?ref=old`.

---

## Publishing Workflow

### Draft and published states

Every page exists in one of two states:

- **Draft** — visible only in the admin preview; not served on the frontend; not included in the static HTML cache or sitemaps.
- **Published** — live on the frontend, included in the cache and sitemaps.

**Save** on a published page puts the changes live at once and purges the cache for that page. **Save as draft**, behind the arrow, keeps them in the page's one draft, which everybody who may edit the page shares. Visitors see the draft once somebody publishes it.

### Scheduled publishing

Choose **Schedule** behind the arrow, and set **Goes live on** and, if you want, **Comes down on**. The times are in the site's time zone. The page then says when it goes live, with **Change** and **Cancel**. On a live page this schedules the draft. Laravel's scheduler has to run for that.

### Putting a page back on the site

A page that was unpublished, or whose end date has passed, says "Not live" beside its name. **Publish** clears the end date and puts the page back. **Save draft** keeps your changes and leaves the page off the site.

### Draft previews

While a page has a [Publishing Studio](../../admin/docs/permissions-and-approval.md) draft, that persisted workflow draft can be previewed through its own signed draft URL. This is separate from Peek previews: Peek creates a private, signed, short-lived snapshot of the current unsaved admin form state and does not create or imply a draft. The page edit header can expose both saved public output as `Live page` and temporary unsaved output as `Changes` when the Peek package is installed.

### Editor locks

When an editor opens a page in the admin panel, Capell creates a timed content lock for that page. If another editor opens the same page while the lock is active, they see a warning naming the current editor. Saves from another editor are blocked until the lock expires, preventing stale admin forms from overwriting newer changes.

If an editor's connection drops, the page stays open for the first missed check and pauses on the second. It tells them their text is kept, and editing carries on once the connection is back.

Another editor can choose **Take over editing**. Their editor reloads, so it starts from the latest saved version. The first editor sees "Not saved" with the new editor's name. Their text stays on screen, and **Copy my text** copies it.

A save or publish is also refused when somebody else has saved the page since the form was opened, even if they have left. The editor's changes are kept, and reloading the page asks which version to use. Someone who closes the tab before their last words were saved is offered them when they open the page again in the same browser.

Locks are stored in the `content_locks` table with the owning user, model identity, and `expires_at` timestamp. Opening or saving the page as the owning editor renews the lock; expired locks are automatically replaced by the next editor who opens the page.

---

## Page Blueprints

Blueprints shape how content is edited, rendered, and reused. For pages, a blueprint can change the admin fields, frontend component, cache behaviour, URL accessibility, listing behaviour, sitemap inclusion, and layout-editing options available to that page.

Capell ships with a standard page blueprint, and you can add custom blueprints for specialised content. A case-study page could include a Client name field and use its own public presentation. A team member page could require a photo and bio. A campaign page could use a landing-page component, opt out of archive listings, and keep its layout locked.

Application and package code uses `Blueprint` records and `blueprint` relationships.

### Choosing a page blueprint

When creating a page, select its blueprint from the dropdown. The blueprint determines which editing rules and frontend behaviour apply to that page.

### Registering custom page blueprints

For an ordinary Page, create a blueprint and add fields through its editor contracts: [add Client name end to end](../../../docs/getting-started/add-a-custom-page-field.md), then [compare all custom-field approaches](../../../docs/packages/custom-page-fields.md). [Blueprints](../../../docs/getting-started/types.md) explains configuration. [Subject registration](extending-capell.md#page-types-and-component-registration) is a separate operation for a new model subject; it does not create editor fields or a blueprint record.

---

## SEO Settings

SEO authoring and audit UI is provided by SEO Suite. When that package is installed, page editors get SEO metadata fields, canonical controls, robots directives, preview/report panels, and audit widgets through package-owned admin extenders.

Core page rendering still supports multilingual URL and canonical relationships, but the user-facing SEO workflow lives in the SEO Suite package.

---

## 404 Error Pages

You can define a custom 404 page for each site. When Capell cannot resolve a URL to a page, it resolves the configured `error` system page through the frontend system-page resolver. The default resolver uses the site's System Page layout: minimal chrome, a logo or site-name link back to the home page, and only the page title/content.

Packages can replace or extend system page resolution by tagging an implementation of `Capell\Frontend\Contracts\SystemPageResolver` with `SystemPageResolver::TAG`. This keeps 404 handling out of controller logic and lets other system pages, such as maintenance pages, share the same extension point.

The frontend package owns maintenance rendering, static maintenance middleware, and the manifest. Optional packages can register a `StaticMaintenancePageStore`; the HTML Cache package contributes one backed by its `page_cache` disk. If no static store is registered, maintenance falls back to Laravel's plain 503.

### Broken links

If the URL Manager package is installed, **Website > Broken links** lists addresses visitors tried that do not exist, most-visited first. Choose **Convert to redirect** on a row to send that address to the right page.

---

## Insights and Visitor Data

Capell collects basic visitor page view data. The dashboard shows it, and the free Insights extension adds **Reports > Insights** with single pages, journeys and sources.

> **Note:** This is lightweight built-in tracking. For advanced insights, integrate a third-party service (e.g. Plausible, Fathom, GA4 Reports) via your site's layout or a custom widget.

---

## Linked Pages

A page can be **linked** to another page across sites. This is useful when you have multiple sites that share common pages (e.g. a shared legal pages site). The linked page inherits the target page's content and URL from the originating site.

---

## Related guides

- [Page event history and rollback](../../../docs/development/page-event-history.md) — automatic revision recording, workflow boundaries, validation, and replay
- [Content Management](content-management.md) — content types, widgets, translations, media
- [Multi-site & Multi-lingual](multi-site-multi-lingual.md) — per-locale URLs, hreflang
- [Extending Capell](extending-capell.md) — custom page subjects and blueprints
- [Packages & Add-ons](../../../docs/packages/catalog.md) — Blog article blueprint and package-owned content
- [Artisan Commands](../../../docs/development/artisan-commands.md) — host commands and optional package command ownership
