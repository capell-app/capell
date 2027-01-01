# Install Capell

This is the first getting-started page: **install**, [first page](create-your-first-page.md), [your theme](your-theme.md), [a widget](add-a-widget.md), [go live](go-live.md).

Create a Laravel application with the free Capell 1.x CMS packages and sign in to its admin.

- **You already run a Laravel application:** follow [Existing Laravel applications](install-matrix.md#existing-laravel-applications) instead, and back up first.
- **You want to use Docker:** follow [Mac and Windows local development](local-development.md).

## Requirements

| Requirement | Supported value                                    |
| ----------- | -------------------------------------------------- |
| PHP         | 8.4+                                               |
| Laravel     | 13.x                                               |
| Filament    | `^5.12.1`, installed by the selected Admin package |
| Database    | MySQL 8+, MariaDB 10.5+, PostgreSQL 16+, or SQLite |
| Node.js     | Optional: 20.19+ or 22.12+                         |
| Composer    | 2.7+                                               |

You need Node.js only to [change a theme's own styles or scripts](#without-nodejs).

Hosts, browsers, Windows and the languages of the admin are on [What Capell supports](../operations/compatibility.md#what-capell-supports).

Required PHP extensions: `fileinfo`, `intl`, `mbstring`, `openssl`, `curl`, `simplexml`, `PDO`, and either `gd` or `imagick`. Enable the PDO driver for the database you selected: `pdo_sqlite` for SQLite, `pdo_mysql` for MySQL or MariaDB, or `pdo_pgsql` for PostgreSQL.

<a id="fresh-laravel-application"></a>
<a id="1-create-and-configure-laravel"></a>
<a id="2-install-the-free-capell-cms-packages"></a>

## Install

Run this one command. It creates a Laravel application that uses SQLite, adds Capell, installs it and opens it in your browser:

```bash
composer create-project laravel/laravel capell-site && cd capell-site && composer require capell-app/capell && php artisan capell:install --open
```

The install asks one question: your email. It then sets up everything else, including the site's styles.

<a id="without-nodejs"></a>
PHP and Composer are all it needs. Without Node.js, the site and its admin use the finished styles that come with Capell. They cover Capell's own themes and packages, except the React and Vue adapters, which need a build. Colours, fonts and logos you choose in Admin still apply. Install Node.js when you write CSS, JavaScript or templates of your own, then run `php artisan capell:frontend-after-install --apply` to build them.

To use another database, or to stop between steps, run the parts yourself. Set `APP_URL` and the database, cache, session and queue values in `.env` before the last command:

```bash
composer create-project laravel/laravel capell-site
cd capell-site
composer require capell-app/capell
php artisan capell:install
```

Up to Capell 1.0.100, the install needs more than PHP's default memory of 128 MB. If `php -r "echo ini_get('memory_limit');"` prints less than `256M` (`-1` means no limit), write `php -d memory_limit=256M artisan capell:install` in place of `php artisan capell:install`. If the install has already stopped, [start it again with more memory](../operations/troubleshooting.md#install-out-of-memory).

The free Capell CMS packages are MIT-licensed. They install from public Packagist repositories without a Capell account or Marketplace credentials.

<a id="4-read-the-result-correctly"></a>
<a id="5-open-admin-and-the-public-page"></a>

## Check that it worked

A successful install prints this summary, then your next steps. Your packages and addresses may differ:

```text
Installation complete

  Preset     Brochure
  Installed  capell-app/admin, capell-app/filament-peek, capell-app/frontend,
             capell-app/html-cache, capell-app/navigation,
             capell-app/site-discovery, capell-app/theme-foundation
  Site       http://localhost:8000/
  Sign in    http://localhost:8000/admin/sign-in-link?...
             The link works once. For a new one, run php artisan capell:user owner@example.test
  Home page  Published. Admin will offer its edit link from the next request
  Checks     Migrations completed, setup completed, doctor passed
```

1. With `--open`, the site starts and your browser opens the sign-in link. Without it, run `php artisan serve` and open the link yourself. Press **Sign in**. The link works once; `php artisan capell:user owner@example.test` prints a new one.
2. You land on **Set up your site**, where you name the site and say what it is for. **Pages** in the sidebar lists every page.
3. Open `http://localhost:8000` in a private window. You see your home page without signing in.
4. Run `php artisan queue:work` in a second terminal and leave it running. What you publish is live without it, but emails, the smaller sizes of your photos and other background work wait for it. On a server, [keep a worker running](../operations/going-live.md#queue-worker).

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/admin-pages-list-dark.png">
  <img src="../images/admin-pages-list.png" alt="Pages list after a healthy install with page state and actions available">
</picture>

[Light](../images/admin-pages-list.png) · [Dark](../images/admin-pages-list-dark.png)

_A healthy install reaches the styled Pages resource with the expected records, state, and actions; this is separate from command success alone._

`doctor passed` means no health check failed. The summary adds a `Warnings` line when a check reports one. Warnings do not stop the site working: `php artisan capell:doctor --warnings` lists each one with its fix.

If the install stops, it names the step and prints what to do. Fix that, then run `php artisan capell:install` again. [Install and hosting problems](../operations/troubleshooting.md#install-and-hosting) covers the common causes. If you cannot get on, [ask for help](../operations/troubleshooting.md#ask-for-help-with-an-install).

## Related guides

| I need to...                                                                                               | Read                                                                                                   |
| ---------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------ |
| <a id="try-the-demo"></a>Look around a site with sample content                                            | [Try the demo](install-matrix.md#try-the-demo)                                                         |
| <a id="existing-laravel-applications"></a>Add Capell to an application I already run                       | [Existing Laravel applications](install-matrix.md#existing-laravel-applications)                       |
| <a id="install-into-an-existing-filament-panel"></a>Use my own Filament panel                              | [Install into an existing Filament panel](install-matrix.md#install-into-an-existing-filament-panel)   |
| <a id="3-run-the-cli-installer"></a>Know what the install asks and changes                                 | [What the install asks and changes](install-matrix.md#what-the-install-asks-and-changes)               |
| <a id="installer-options"></a>Run the install with options, or in CI                                       | [Installer options](install-matrix.md#installer-options)                                               |
| <a id="manual-package-selection"></a>Choose the packages myself                                            | [Manual package selection](install-matrix.md#manual-package-selection)                                 |
| <a id="paid-package-access"></a>Install a paid package                                                     | [Paid package access](install-matrix.md#paid-package-access)                                           |
| <a id="hosting-checklist"></a>Check a host before I install                                                | [Hosting checklist](../operations/production-checklist.md#hosting-checklist)                           |
| <a id="file-permissions"></a><a id="install-time-write-permissions"></a>See which files the install writes | [Install-time write permissions](../operations/production-checklist.md#install-time-write-permissions) |
| <a id="themes-and-frontend-assets"></a>Rebuild themes and frontend assets                                  | [Themes and frontend assets](../operations/troubleshooting.md#themes-and-frontend-assets)              |
| <a id="recover-missing-frontend-css"></a>Fix a page with no styling                                        | [Recover missing frontend CSS](../operations/troubleshooting.md#recover-missing-frontend-css)          |
| <a id="production-verification"></a>Check a site before it goes live                                       | [Verify before traffic](../operations/going-live.md#verify-before-traffic)                             |
| <a id="troubleshooting"></a>Fix an install that failed                                                     | [Troubleshooting](../operations/troubleshooting.md)                                                    |
