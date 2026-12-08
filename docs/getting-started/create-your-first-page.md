# Create your first page

> **Learn Capell · Optional reading after stage 2** · [Hello world](hello-world.md) · [All stages](capell-learn.md) · Next: [How Capell works](how-capell-works.md#the-core-model)

Create a useful About or Contact page, save a draft, check it, then publish it. Start after a successful install, with an account that can log in to `/admin`. The expected result is your new content at the page’s canonical public URL, visible to a visitor who is not signed in.

If you have not installed Capell yet, start with the [quickstart](quickstart.md) or the full [install guide](install.md).

The required steps are: start from Pages, choose the page context, add the title and slug, write the content, save as draft, then preview and publish. Images, extra content, layout timing and site configuration are marked optional below and can wait.

## Start from guided setup

On a new site that nobody has set up yet, Capell offers **Set up your site**. Say what the site is for, name the site and Capell creates the starting pages for you to edit.

![The guided setup page](../images/generated/admin/action-guided-setup.png)

### Building the site in code

Setup first asks **How are you building this site?** Choose **I am building this site in code** to skip the questions about a business. The screen lists the Capell packages and theme that were installed, where page configurators, a local theme and `config/capell*.php` live, the commands you will use (each with a copy button) and what to read next. **Create a sample page** makes one private draft page and takes you to the same last step, on that page. After `php artisan capell:install --minimal`, setup opens on this screen.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/guided-setup-developer-dark.png"><img src="../images/generated/admin/guided-setup-developer.png" alt="The developer screen of guided setup, listing installed packages, paths, commands and links"></picture>

[Light](../images/generated/admin/guided-setup-developer.png) · [Dark](../images/generated/admin/guided-setup-developer-dark.png)

### Publish, change a line and bring it back

Once the pages exist, setup's last step lists three things to do. Each one ticks itself when it is done.

1. **Publish**: **Publish site** puts the pages you have not touched live together. **Write your own home page** stays beside it if you would rather start the home page yourself.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/guided-setup-last-step-created-dark.png"><img src="../images/generated/admin/guided-setup-last-step-created.png" alt="The last step of guided setup straight after the pages are created, with Publish site as the only action"></picture>

[Light](../images/generated/admin/guided-setup-last-step-created.png) · [Dark](../images/generated/admin/guided-setup-last-step-created-dark.png)

2. **Change a line on the page**: opens the page editor in a new tab. Change the title or one sentence and select **Save changes**. This becomes available once the site is published, so the change is one visitors would see.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/guided-setup-last-step-published-dark.png"><img src="../images/generated/admin/guided-setup-last-step-published.png" alt="The last step after publishing, with changing a line next and restoring still waiting"></picture>

[Light](../images/generated/admin/guided-setup-last-step-published.png) · [Dark](../images/generated/admin/guided-setup-last-step-published-dark.png)

3. **Restore the earlier version**: opens **Version history** for the same page. Choose the version from before your change and restore it.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/guided-setup-last-step-edited-dark.png"><img src="../images/generated/admin/guided-setup-last-step-edited.png" alt="The last step after a line has been changed, with restoring the earlier version next"></picture>

[Light](../images/generated/admin/guided-setup-last-step-edited.png) · [Dark](../images/generated/admin/guided-setup-last-step-edited-dark.png)

**Finish** becomes available once all three are done. **Skip for now** closes the step; the dashboard checklist then keeps **See an earlier version come back** open until you have restored a version.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/guided-setup-last-step-restored-dark.png"><img src="../images/generated/admin/guided-setup-last-step-restored.png" alt="The last step with every row done and Finish available"></picture>

[Light](../images/generated/admin/guided-setup-last-step-restored.png) · [Dark](../images/generated/admin/guided-setup-last-step-restored-dark.png)

## Start from Pages

Open **Pages** from the sidebar. Pages are the main routable content records in Capell: they belong to a [Site](../reference/glossary.md#editing-terms), can sit inside a page tree, and publish to frontend URLs.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/first-page-pages-list-dark.png"><img src="../images/generated/admin/first-page-pages-list.png" alt="Pages list in Capell Admin before creating a page"></picture>

[Light](../images/generated/admin/first-page-pages-list.png) · [Dark](../images/generated/admin/first-page-pages-list-dark.png)

Check the selected site, then click **New page**. Enter a title, keep the **Default** page type or pick another, and choose a parent page if it belongs under one. Click **Create**: the page is added without leaving the list, and the notification links to **Edit page**. The page type's blueprint determines the content fields you will see there. Turn off **Publish now** to start the page as a draft. You can also open an existing page from the list to practise with seeded content.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/first-page-new-page-action-dark.png"><img src="../images/generated/admin/first-page-new-page-action.png" alt="New page action on the Pages list"></picture>

[Light](../images/generated/admin/first-page-new-page-action.png) · [Dark](../images/generated/admin/first-page-new-page-action-dark.png)

## Choose the page context

The first fields decide where the page lives before you write content.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/first-page-create-top-fields-dark.png"><img src="../images/generated/admin/first-page-create-top-fields.png" alt="Top fields on the create page form"></picture>

[Light](../images/generated/admin/first-page-create-top-fields.png) · [Dark](../images/generated/admin/first-page-create-top-fields-dark.png)

**Site** — which public website owns the page. Even on a single-site install, the Site carries the domain, languages, default pages, related sites, and brand-level details the frontend uses.

**Parent page** — where the page sits in the tree.

- Leave it empty for a top-level page such as `/about`.
- Choose a parent when the page belongs under another, such as `/about/team`.

**Name** — the admin-facing name for the page record. It normally follows the page title, but you can change it to keep the admin list clear when the frontend title is long or marketing-led.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/first-page-parent-selector-dark.png"><img src="../images/generated/admin/first-page-parent-selector.png" alt="Parent Page selector on the page form"></picture>

[Light](../images/generated/admin/first-page-parent-selector.png) · [Dark](../images/generated/admin/first-page-parent-selector-dark.png)

## Understand parents and URLs

Capell builds URLs from the page tree.

| Page setup                                   | Resulting URL    |
| -------------------------------------------- | ---------------- |
| Top-level page with slug `about`             | `/about`         |
| Child page with slug `team` under `about`    | `/about/team`    |
| Child page with slug `careers` under `about` | `/about/careers` |

Moving a page to a different parent changes the URL path. Capell creates automatic redirect [Page URLs](../../packages/core/docs/page-management.md) when a published page's slug or parent path changes, so old URLs keep pointing at the current page. Add manual redirects, or import them, from **Redirects** in Admin (under Health). The optional URL Manager package adds hit counts and deeper redirect reporting.

For more background, read [How Capell works](how-capell-works.md#the-core-model).

## Add the title and slug

**Title** — the main human-readable page title. It usually appears in the browser title, search snippets, social previews, and any frontend template that prints the page heading.

**Slug** — the URL segment. Capell fills it from the title, so `About Our Team` becomes `about-our-team`. Edit it when you need a shorter or clearer URL.

**URL preview** — shows the Site domain and parent path before the slug. Use it as a quick check before saving.

Good first-page examples:

| Page          | Title      | Slug       |
| ------------- | ---------- | ---------- |
| About page    | `About`    | `about`    |
| Contact page  | `Contact`  | `contact`  |
| Services page | `Services` | `services` |

Keep slugs short, lowercase, and stable. Changing a slug after publishing changes the public URL.

## Add an image (optional)

If your page needs a photo or illustration, prepare it before attaching it to the page:

Inspect the image control supplied by your page type first. Use the steps below for an existing-media picker. If the page instead provides a media upload control, upload there directly, then follow the metadata check in step 2 for the item attached to your page. A standalone public upload follows the separate guidance in step 3.

1. Open **Media** in the sidebar and choose **Upload files**. Choose an image within your configured upload limits, select the intended site in **Attach to site**, and submit the action. Wait for the upload success notification.
2. Open the uploaded item using **Manage media**. In **Details for each language**, use **Add details for another language** if needed, select the page’s **Language**, and fill **Alt text** with a short description of the meaningful image content. Repeat for the other languages you will publish, then save. Use **Decorative image** only for an image that adds no information.
3. Return to your page. If it offers an existing-media picker, select the uploaded item there. The **Media library** label can also refer to a control that uploads and attaches its own item; check the attached item's language-specific metadata rather than assuming the control selects an existing file. Read the help text before choosing **Upload**: a standalone public image does not create a Media library item or inherit its language-specific alt text. For a standalone upload, use an alt-text field supplied by your page type; if none is available, choose a supported media block or widget instead. Some page types place images in blocks or widgets rather than a page-level field.
4. Save the page and check the image and its description in the preview before publishing. The theme and layout must render the selected image; saving a page-level image or uploading a file to **Media** alone does not place it in the page content. If it is absent, use [Build a page](building-pages.md) to choose an image block or widget supported by your page type.

See [Upload a file](../admin/media-management.md#upload-a-file), [language-specific alt text and captions](../admin/media-management.md#add-alt-text-and-captions-per-language), and [upload limits](../admin/media-management.md#limits). If your page type has no image field or media control, publish the text first and use [Build a page](building-pages.md) to choose an appropriate content structure.

## Write the content

Use the content fields provided by the selected page type. A plain text page normally has a **Content** editor for headings, paragraphs, links, tables, lists, and simple formatting. When the page needs typed blocks or approved section composition, choose the supported path in [Build a page](building-pages.md): a page type that uses blocks, or the optional Layout Builder package for containers, widgets, and widget assets.

For your first page, keep it simple:

1. Add a short heading or opening sentence.
2. Add one paragraph of useful body copy.
3. Choose **Save as draft**.
4. Follow [Preview and publish](#preview-and-publish) below.

## Fill useful extra content (optional)

Open **Extra Content** when the page needs supporting fields.

The exact fields can vary by page type and installed packages, but the common ideas are:

| Field                | What it is for                                                  |
| -------------------- | --------------------------------------------------------------- |
| Summary              | A short description for cards, listings, and fallback metadata. |
| Label                | Alternate text used by some themes or navigation surfaces.      |
| Link text / CTA text | Button or link copy when another page links to this one.        |

You do not need to fill every field on the first pass. Add the content that helps the frontend theme render the page well.

## Pick a layout and publish timing (optional)

**Layout** — which frontend template renders the page. A normal content page can use the default layout; a landing page, article, product page, or campaign page may use a different one if your project has registered it.

**Publish on** — scheduled availability. Leave it empty when the page should be available as soon as it is published.

The page type you chose is related to the layout, but it is not the same thing. A page type defines reusable editing, rendering, and behaviour rules:

| Concept   | Practical meaning                                       |
| --------- | ------------------------------------------------------- |
| Page type | Reusable editing, rendering, and behaviour rules.       |
| Layout    | Controls how the frontend renders the page.             |
| Content   | The text, media, and structured fields the editor adds. |

Developers can register custom page types (called blueprints in code) through Capell extension points. Read [Page types](types.md) for examples and screenshots, or [How Capell works](how-capell-works.md#extension-points) when you are ready for the deeper model.

## Save as draft first

Choose **Save as draft** on the new-page form. The page is stored in Admin, but it is not available to anonymous visitors yet. The other create action is **Save and Publish**, so use the draft action for this first review.

The edit form's save action is labelled **Save** for every page. On a draft it keeps the page a draft; publishing is the separate **Publish now** action in the Publish panel. On an already published page it updates the live page. If workflow packages are installed, draft changes and publishing may move through [approvals](../../packages/admin/docs/permissions-and-approval.md), Publishing Studio, or scheduled publishing; follow the actions and checks your installation presents.

## Preview and publish

1. Open your saved draft for editing from **Pages**. Choose **Preview draft** to open its signed preview in another tab. When editing an existing published page, use the preview action your configured workflow provides and remember that **Save** can update the live page. Check the text, links, and any image. This preview lets you review unpublished content; it does not make the page public.
2. Return to the editor and inspect the **Publish** panel. For an immediate first publication, review its URL and publishing blockers, and avoid a deliberate future **Visible from** or expired **Visible until** date. A saved draft is expected to remain unavailable until you publish it.
3. Choose **Publish now** in the Publish panel on the draft editor, or the publish action provided by your workflow. **Save** keeps a draft as a draft. Resolve any validation or approval message rather than assuming the save made the page live.
4. Copy the canonical public URL for the page and open it in a private browser window with no Admin session. Use the ordinary site URL, not the signed preview link. For a top-level page with slug `about`, this is normally the selected site’s domain followed by `/about`.
5. Confirm that the page loads and shows the text you just wrote, plus the image if you attached one. Reload after any later change to prove it reaches visitors.

The [published public-page example](../frontend/guide.md) shows the kind of frontend result to check. Your page’s appearance depends on its theme and layout. A draft, a future schedule, “Not visible now”, or a successful preview is not a successful immediate publication.

If the public URL returns a 404 or the page stays unavailable, check the selected site, URL, publishing blockers and dates, then use [Troubleshooting](../operations/troubleshooting.md). For a queued page that never generates, follow [Published pages never generate](../operations/troubleshooting.md#published-pages-never-generate).

Use **Unpublish** from the edit page when the page should come down. To schedule a removal, set **Visible until** in the Publish section. Use **Cancel scheduled unpublish** if the page should stay live after a removal date was set.

If the frontend still shows old content, follow [Published pages still show old content](../operations/troubleshooting.md#published-pages-still-show-old-content). The procedure checks which cache package is installed, regenerates stale origin HTML and verifies the canonical response before any edge purge. Static export is separate from refreshing stale pages.

If the project uses a queue connection such as `database` or `redis`, a developer should keep a worker running while testing publishes:

```bash
php artisan queue:work
```

See [Troubleshooting](../operations/troubleshooting.md) if the page shows a 404, stale content, or a blank frontend screen.

## Adjust settings after the page exists (optional)

On edit screens, Capell shows additional page settings and package-provided fields. These can include SEO settings, canonical URL choices, cache behaviour, featured images, and other fields added by extensions.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/first-page-edit-settings-tab-dark.png"><img src="../images/generated/admin/first-page-edit-settings-tab.png" alt="Edit page Settings tab with page-specific controls"></picture>

[Light](../images/generated/admin/first-page-edit-settings-tab.png) · [Dark](../images/generated/admin/first-page-edit-settings-tab-dark.png)

For a first page, avoid tuning everything at once. Confirm the page renders first, then come back for SEO and sharing details.

The **URLs** relation lists the page's public paths and aliases. Use **New page URL** to add a path, or the row's edit action to update an existing one.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/page-url-relation-actions-dark.png"><img src="../images/generated/admin/page-url-relation-actions.png" alt="Page URLs relation with create and edit actions"></picture>

## Configure the Site once (optional)

A **Site** is bigger than one page. It represents the public web property that all its pages belong to.

Site-level details can apply across every page for that site:

| Site detail                | Where it is used                                             |
| -------------------------- | ------------------------------------------------------------ |
| Company or business name   | Footer, contact blocks, schema, and theme copy.              |
| Logo and inverted logo     | Header, footer, dark backgrounds, and theme components.      |
| Favicon and icon           | Browser tabs, saved shortcuts, and app-like surfaces.        |
| Brand color                | Theme accents, buttons, and package-aware UI choices.        |
| Email, phone, contact page | Footer, contact cards, schema, and reusable widgets.         |
| Domains and languages      | URL generation, language tabs, canonical links, and routing. |

Site records live in the **System** area of the admin sidebar. Open **Sites** when you need to update the company, logo, favicon, brand, domain, language, or related site details behind the pages.

The **Site Domains** relation connects the site's domains to languages. Use **New site domain** or a row's edit action to manage those addresses.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/site-domain-relation-actions-dark.png"><img src="../images/generated/admin/site-domain-relation-actions.png" alt="Site Domains relation with create and edit actions"></picture>

Change Site details when the same value should affect the whole website. Change Page details when the value only belongs to one page.

For the full admin map, see the [Admin interface guide](../admin/interface.md).

## Useful next extensions

Do not install every package on day one. Add the next package when the page you are building clearly needs it.

| Extension                                                      | Add it when you need                                                                                       |
| -------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------- |
| [Layout Builder](../packages/layout-builder.md)                | Containers, reusable layout widgets, and approved section composition in a page layout.                    |
| [Content Sections](../packages/content-sections.md)            | Ready-made, themeable page sections (hero, FAQ, pricing) built on Layout Builder.                          |
| [Navigation](../packages/catalog.md#capell-foundation)         | Header, footer, sidebar, or utility menus that link your pages together.                                   |
| Built-in Default Theme                                         | A practical frontend starting point provided by `capell-app/frontend` without installing a theme package.  |
| [Frontend Authoring](../packages/catalog.md#capell-foundation) | Edit page title, description, or content from the public page after the admin-only beacon confirms access. |
| [Media Library](../packages/catalog.md#capell-foundation)      | The Curator media backend and picker, instead of the default Spatie MediaLibrary backend.                  |
| [SEO Suite](../packages/catalog.md#capell-search--seo)         | Audits, structured data, robots controls, and stronger social metadata.                                    |
| [Site Discovery](../packages/catalog.md#capell-foundation)     | HTML/XML sitemaps and discoverability files.                                                               |

That order keeps the learning curve sane: create pages first, add structured blocks or Layout Builder when the content needs it, connect pages with Navigation, protect URLs with Redirects, then add SEO or richer operational tooling when the site is real enough to benefit.

## Next steps

- [How Capell works](how-capell-works.md#the-core-model) (Learn Capell stage 4) explains the Site, Page, URL, Blueprint, Layout and Theme behind the page you just published.

Dive deeper (optional):

- [Build a page](building-pages.md) to choose HTML, blocks, Layout Builder, or a dedicated Blade layout.
- [Glossary](../reference/glossary.md) for quick definitions.
- [Packages and extensions](../packages/catalog.md) for host package boundaries and extension documentation links.
