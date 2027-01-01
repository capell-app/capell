# Create your first page

Publish a page, check it as a visitor, then bring back an earlier version. This is the second getting-started page: [install](install.md), **first page**, [your theme](your-theme.md), [a widget](add-a-widget.md), [go live](go-live.md).

## Sign in

Open `/admin` and sign in with the account the installer created or selected. Or print a sign-in link:

```bash
php artisan capell:user you@example.com
```

The link works once and expires after 15 minutes.

## Guided setup (new sites)

On a new site that nobody has set up yet, Capell offers **Set up your site**. Use it or skip to [Create the page](#create-the-page). To use it, say what the site is for, name the site and Capell creates the starting pages for you to edit. The name goes on the home page, in the browser tab and in search results. An email address or phone number is optional; your home page shows one only when you give it. A page your site already has is left as it is.

![The guided setup page](../images/generated/admin/action-guided-setup.png)

### Building the site in code

Setup first asks **How are you building this site?** Choose **I am building this site in code** to skip the questions about a business. The screen lists the Capell packages and theme that were installed, where page configurators, a local theme and `config/capell*.php` live, the commands you will use (each with a copy button) and what to read next. It asks for the site's name too. **Create a sample page** makes one private draft page and takes you to the same last step, on that page.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/guided-setup-developer-dark.png"><img src="../images/generated/admin/guided-setup-developer.png" alt="The developer screen of guided setup, listing installed packages, paths, commands and links"></picture>

[Light](../images/generated/admin/guided-setup-developer.png) · [Dark](../images/generated/admin/guided-setup-developer-dark.png)

### Change your home page in the visual editor

This is the first thing to do on a new site. You change the page by clicking what you see on it.

1. On setup's last step, select **Publish site** and confirm. Your home page goes live and opens in the visual editor. To come back to it later, select **Visual editor** beside the page in **Pages** (on a phone, in the menu of its row), or under the arrow beside **Save** on the page's own edit screen. If you told setup that you are building the site in code, **Publish site** does not open the visual editor: open your home page from **Pages** instead.
2. Click the headline. Its settings open beside the page. Type your own words in **Title**.
3. Open **Picture** in the same panel, select **Change** and choose a photo of your own in place of the sample.
4. Select **Save** at the top right. It saves everything you typed, and visitors see it at once: open your site's address to check. If the button says **Publish** instead, the page is not live yet, and **Publish** puts it live with your words.

To change something without showing it to visitors, select the arrow beside **Save** and choose **Save as draft**. The page then says that you have changes that are not live, and **Publish** puts them live.

![The home page in the visual editor, with the headline selected and its settings beside the page](../images/capell-visual-editor.jpg)

The dashboard lists the same two changes as **Change the headline** and **Swap the photo**, and ticks each one when it is done.

### Publish, change a line and bring it back

Once the pages exist, setup's last step lists three things to do. Each one ticks itself when it is done.

1. **Publish**: **Publish site** puts your home page live and opens it in the [visual editor](#change-your-home-page-in-the-visual-editor). Its text is finished and says only what you told setup. The other pages stay private drafts with advice on what to write; each joins the menu when you publish it from **Pages**. If you took the home page offline, Publish site changes nothing and says how to put it back. **Write your own home page** stays beside it if you would rather start the home page yourself.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/guided-setup-last-step-created-dark.png"><img src="../images/generated/admin/guided-setup-last-step-created.png" alt="The last step of guided setup straight after the pages are created, with Publish site as the only action"></picture>

[Light](../images/generated/admin/guided-setup-last-step-created.png) · [Dark](../images/generated/admin/guided-setup-last-step-created-dark.png)

2. **Change a line on the page**: opens the page editor in a new tab. Change the title or one sentence and select **Save**. This becomes available once the site is published, so the change is one visitors would see.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/guided-setup-last-step-published-dark.png"><img src="../images/generated/admin/guided-setup-last-step-published.png" alt="The last step after publishing, with changing a line next and restoring still waiting"></picture>

[Light](../images/generated/admin/guided-setup-last-step-published.png) · [Dark](../images/generated/admin/guided-setup-last-step-published-dark.png)

3. **Restore the earlier version**: opens **History** for the same page. Choose the version from before your change and restore it.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/guided-setup-last-step-edited-dark.png"><img src="../images/generated/admin/guided-setup-last-step-edited.png" alt="The last step after a line has been changed, with restoring the earlier version next"></picture>

[Light](../images/generated/admin/guided-setup-last-step-edited.png) · [Dark](../images/generated/admin/guided-setup-last-step-edited-dark.png)

**Finish** becomes available once all three are done. **Skip for now** closes the step; the dashboard checklist then keeps **See an earlier version come back** open until you have restored a version.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/guided-setup-last-step-restored-dark.png"><img src="../images/generated/admin/guided-setup-last-step-restored.png" alt="The last step with every row done and Finish available"></picture>

[Light](../images/generated/admin/guided-setup-last-step-restored.png) · [Dark](../images/generated/admin/guided-setup-last-step-restored-dark.png)

## Create the page

Open **Pages** from the sidebar. A page belongs to a [Site](../reference/glossary.md#editing-terms) and sits in its page tree.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/first-page-pages-list-dark.png"><img src="../images/generated/admin/first-page-pages-list.png" alt="Pages list in Capell Admin before creating a page"></picture>

[Light](../images/generated/admin/first-page-pages-list.png) · [Dark](../images/generated/admin/first-page-pages-list-dark.png)

Check the selected site, then click **New page**. Enter a title and keep the **Default** page type or pick another (the type is only asked when there is more than one). Click **Create**: the page is saved as a draft, with an address made from the title, and its editor opens, where you can also choose a parent page. The page type's blueprint determines the content fields you will see there. You can also open an existing page from the list to practise with seeded content.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/first-page-new-page-action-dark.png"><img src="../images/generated/admin/first-page-new-page-action.png" alt="New page action on the Pages list"></picture>

[Light](../images/generated/admin/first-page-new-page-action.png) · [Dark](../images/generated/admin/first-page-new-page-action-dark.png)

**Site** is the website that owns the page. **Parent page** places it in the tree, which builds its URL: a `team` page under `about` is `/about/team`. Moving or renaming a published page changes its URL and Capell [redirects the old one](../../packages/core/docs/page-management.md#url-history-and-redirects). **Name** is the label in Admin.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/first-page-create-top-fields-dark.png"><img src="../images/generated/admin/first-page-create-top-fields.png" alt="Top fields on the create page form"></picture>

[Light](../images/generated/admin/first-page-create-top-fields.png) · [Dark](../images/generated/admin/first-page-create-top-fields-dark.png)

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/first-page-parent-selector-dark.png"><img src="../images/generated/admin/first-page-parent-selector.png" alt="Parent Page selector on the page form"></picture>

[Light](../images/generated/admin/first-page-parent-selector.png) · [Dark](../images/generated/admin/first-page-parent-selector-dark.png)

## Add the content

Check the **Title** and **Slug**; keep the slug short, because changing it later changes the public URL. Then write a short paragraph in **Content** and choose **Save draft**. The other fields depend on the page type; [Build a page](building-pages.md) covers blocks, Layout Builder and Blade layouts.

In the release after Capell 1.0.100, you can put one word of the big heading in italics or in the accent colour, or break its line: click **Edit as HTML** beside **Title**. Write the heading with the tags the window names, for example `Kitchens <em>for life</em>` or `Kitchens <span class="accent">for life</span>`, look at the preview and click **Use this heading**. **Title** then says **Formatted**. Only the big heading on the page changes: menus, lists, the browser tab and search engines keep the plain title. If you change the title later, Capell says that the words differ and offers **Use the new title without formatting**.

## Add an image (optional)

Upload under **Media** with **Add media** (**Upload files** up to Capell 1.0.100), then add **Alt text** for each language under **Manage media**, and select the item in your page's image field. A file in Media alone does not appear on the page: the page type and theme must render it. See [Media management](../admin/media-management.md#upload-a-file).

## Preview and publish

1. Choose **Preview**, beside the name of the page. A window over the form shows the page with your changes, to you only. Up to Capell 1.0.100, the button is there only with the free Filament Peek extension.
2. Check the **Publish** panel for blockers and dates, then choose **Publish** at the top right, or **Send for review** where your changes need approval. Once the page is live, that button is **Save**, and saving changes the live page.
3. Open the ordinary public URL in a private browser window. Your text should appear without signing in.

A 404 or old content: see [Troubleshooting](../operations/troubleshooting.md#published-pages-still-show-old-content). With a `database` or `redis` queue, keep `php artisan queue:work` running ([pages that never generate](../operations/troubleshooting.md#published-pages-never-generate)). **Unpublish**, behind the arrow of that button, makes the page a draft again.

## Restore an earlier version

1. Change one sentence on the published page and save. Reload the public page.
2. Select **History** in the **Publish** panel. Beside the version from before the change, select **Restore**.
3. Reload the public page: the first sentence is back.

Restoring adds a new version and deletes nothing. It is not a [backup](../operations/backups.md) of the database and media.

Finally, run `php artisan capell:doctor` and follow any `Fix:` line.

## Adjust settings after the page exists (optional)

On edit screens, Capell shows additional page settings and package-provided fields. These can include SEO settings, canonical URL choices, cache behaviour, featured images, and other fields added by extensions.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/first-page-edit-settings-tab-dark.png"><img src="../images/generated/admin/first-page-edit-settings-tab.png" alt="Edit page Settings tab with page-specific controls"></picture>

[Light](../images/generated/admin/first-page-edit-settings-tab.png) · [Dark](../images/generated/admin/first-page-edit-settings-tab-dark.png)

The **SEO settings** tab lists the page's addresses under **Web address**. Use **New page URL** to add one, or the edit action of a row to change it.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/page-url-relation-actions-dark.png"><img src="../images/generated/admin/page-url-relation-actions.png" alt="Page URLs relation with create and edit actions"></picture>

## Configure the Site once (optional)

A **Site** is bigger than one page. It represents the public web property that all its pages belong to.

Brand, logo, contact details, domains and languages belong to the Site and apply to all its pages.

Open **Settings → Sites** when you need to update the company, logo, favicon, brand, domain, language, or related site details behind the pages.

The **Site Domains** relation connects the site's domains to languages. Use **New site domain** or a row's edit action to manage those addresses.

<picture><source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/site-domain-relation-actions-dark.png"><img src="../images/generated/admin/site-domain-relation-actions.png" alt="Site Domains relation with create and edit actions"></picture>

For the full admin map, see the [Admin interface guide](../admin/interface.md).

## Next steps

- [Your theme](your-theme.md) changes how the page looks.

Dive deeper (optional): [Build a page](building-pages.md), [Page types](types.md), [Admin interface](../admin/interface.md).
