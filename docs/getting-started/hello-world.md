# Hello world: publish, preview and restore a page

> **Learn Capell · Stage 2 of 6 · about 15 min** · Previous: [Why Capell](why-capell.md) · [All stages](capell-learn.md) · Next: [Your first session](first-session.md)

Create a new Capell site, publish a page, check a draft before it goes live and bring back an earlier version. You finish with a page visitors can open and proof that an edit can be undone.

The 15 minutes excludes the Composer download on a cold cache. You need PHP 8.4 or newer with `pdo_sqlite`, Composer and the [Laravel installer](https://laravel.com/docs/installation). There is no Node build and no queue worker. Keep port 8000 free.

## 1. Create the site

```bash
laravel new hello-capell --using=capell-app/starter-kit --no-interaction
cd hello-capell
php artisan serve
```

Leave `php artisan serve` running and open a second terminal in the `hello-capell` folder. The site is at `http://localhost:8000`.

## 2. Sign in to Admin

In the second terminal, print a one-time sign-in link:

```bash
php artisan capell:admin-login-link admin@example.test
```

Open the printed link and press **Sign in**. The link works once and expires after 15 minutes. Run the command again if it expires.

## 3. Create a draft page

1. Open **Pages** in the sidebar and click **New page**.
2. Enter the title `Hello Capell`. Leave **Page type** as **Default**.
3. Turn off **Publish now** and click **Create**.
4. In the "created" notification, click **Edit page**.

The Publish panel reads **Draft** and "Not live yet. Visitors cannot see this page."

## 4. Write the page text

The starter kit's layout prints the page title and the **Summary** field, so that is the text you edit here.

1. Under **Translations**, open the **SEO** tab (not **SEO settings**) and type `This is my first Capell page.` in **Summary**.
2. Click **Save draft** at the top of the page.

## 5. Preview the draft

Click **Preview saved draft** at the top of the page. A new tab shows the page as visitors will see it, with your title and summary. The preview link is signed and only works for someone signed in to Admin.

Now open `http://localhost:8000/hello-capell` in a private browser window. It shows a page not found message, because the page is still a draft.

## 6. Publish

1. Click **Publish** at the top of the page. A notification says "Published." and the Publish panel changes to **Published**.
2. Reload `http://localhost:8000/hello-capell` in the private window. Your title and summary appear.

## 7. Change the page and restore it

1. In the **SEO** tab under **Translations**, replace the **Summary** with `I changed this sentence.` and click **Save changes**.
2. Reload the public page. It shows the new sentence.
3. In the Publish panel, click **Version history**. The newest edit is the row marked "Summary changed".
4. On that row, click **Changes**. The panel lists **Before** `This is my first Capell page.` and **After** `I changed this sentence.` Click **Close**.
5. On the row directly below it, click **Restore**, then **Restore this version**. A notification says "The page was rolled back."
6. Reload the public page. Your first sentence is back.

Restoring adds a new version at the top of the list and deletes nothing, so you can also restore the sentence you replaced. Page versions cover the page and its content. They do not replace a [backup](../operations/backups.md) of the database and media.

## 8. Check the install

In the second terminal, run the health check:

```bash
php artisan capell:doctor
```

The summary line reads "All checks passed.", "Checks passed with warnings. The site works; fix the warnings when you can." or, if a check failed, "One or more checks failed. See suggestions above." When any check reports a warning, a last line gives the count and tells you to run `php artisan capell:doctor --warnings` to read each one. A fresh install can still list a few, and a warning does not stop you. A failed check is marked with a red cross and has a `Fix:` line under it. Follow that line, then run the health check again.

## Optional, when you need it

Nothing below is needed to finish this page.

| Topic | Read |
| --- | --- |
| Add Capell to an application you already run | [Install guide](install.md#existing-laravel-applications) |
| Install with the guided Installer instead of the starter kit | [Installer route](quickstart.md) |
| Change how the site looks | [Theme Library](../admin/theme-library.md) |
| Build pages from sections and widgets | [Layout Builder](../packages/layout-builder.md) |
| Make a live site faster | [Performance](../performance/README.md) |
| Add client-side behaviour with Inertia | [Capell Inertia runtime](inertia-runtime.md) |
| Add free or paid packages | [Packages and extensions](../packages/catalog.md) |
| Check the site and put it on a server | [Site Health](../operations/site-health.md), [Going live](../operations/going-live.md) |
