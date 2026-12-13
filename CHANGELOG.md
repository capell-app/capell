# Changelog

All notable changes to Capell are documented in this file. Release notes for
the 1.x line are published as [GitHub Releases](https://github.com/capell-app/capell/releases)
on this repository; each published release is appended here automatically by
the `Update Changelog` workflow.

## Unreleased

- A page type's **Allow editors to change layouts** switch becomes **Page form shows**, with three choices: **Title and content**, **Title, content and layout** (the default) and **Title and layout**, which leaves the content field out. A page can override its page type in its **Layout** tab. The upgrade turns a page type with the switch off into **Title and content**. Code reads the choice with `Capell\Core\Enums\PageEditingMode::forPage()`; the `layout_editable` meta key is gone.
- Settings has a search box that finds any setting by its label or help text, on every tab and package settings screen, and each tab can end with a collapsed **Advanced** section for options few sites change.
- Eleven settings with only one sensible value are gone, and the upgrade deletes their stored values. Three of them change what an upgraded site does if it had switched them off:
    - **Act as owner** on the Users list now shows to anyone with the `impersonate_users` permission (and super admins). Turning off `enable_support_actions_user_bridge` used to hide it for everyone.
    - Capell's own 404 page is always served, and the site's error page is created on its first 404 when `capell-frontend.system_pages.auto_create_missing` is on (the default). Turning off `custom_error_page_enabled` used to show Laravel's 404 page instead.
    - Capell's maintenance page is always served, including for `artisan down`. While `custom_maintenance_page_enabled` was off, Capell's site and global maintenance switches did nothing; the upgrade switches off any that were left on, and logs which, so those sites stay online.
- `Capell\Admin\Actions\Bridges\ShouldLoadAdminBridgeAction` is removed with the admin user bridge settings it read. A user resource bridge now decides only in `supports()`.
- Editors no longer see Dashboard tools. It now needs `View:DashboardToolsPage`, which the upgrade gives to the admin role; grant it to any custom role that should keep the page.
- Menus now start at Site admin. On an embedded install the Editor and Publisher templates lose Menus on upgrade; give it back with the Site admin template. On a standalone install new editor roles no longer get Menus; grant `ViewAny:Navigation` and `View:Navigation` to a role that needs it.
- The Users list shows one **More actions** menu on every row (it was missing on rows where nothing applied, and "Act as owner" moved the edit button), and the same menu is now on each person's own page. It adds **Email a sign-in link**, **Copy a sign-in link** and **Force a password reset**, and people who have signed in before are now emailed whenever their password changes.
- Security no longer has its own menu item. Site health shows a Security section, with a button to the findings, when there are open findings, and only a small link to Security otherwise.
- `php artisan list` now shows only the everyday Capell commands. The others are hidden and still run by name.
- Getting started is five pages: install, your first page, your theme, a widget and go live. The removed quickstart, tutorial and sales pages are folded into them or the guides.
- Meta descriptions, JSON-LD, social descriptions and `llms.txt` text built from page content no longer include builder block type names or editor state such as widget instance ids.
- `capell:upgrade` now records each installed extension's new Composer version, so updated extensions are no longer listed under Extensions as "Needs attention" with files that no longer match their record. Sites already showing this clear it on their next upgrade.
- With a package installed that can stage page edits, an editor who can update a live, scheduled or expired page but not publish it can no longer delete, restore, force delete or move it from the Pages list, change its properties or terms through the agent tools, or edit, delete or point a URL at it from the URLs manager, including the automatic redirect a slug change leaves behind (which could otherwise be turned into one of its web addresses). Deleting, moving or renaming (a new slug) a never-published page is refused too while a page visitors see sits beneath it, because that takes the live page down or changes its address. The check now sits where addresses are rewritten (the URL rewrite and the page's delete, restore and parent hooks roll back or refuse), not only at each form, so a route that does not know about the review guard is still refused; the page editor shows a message instead. Restoring an earlier version from the History drawer or the activity log is refused too when it would put the page back on the web, or give it a slug or parent that would move the live pages beneath it. The page policy and the move and agent checks now ask the same review guard as the page editor. Without such a package nothing changes.
- An erasure receipt's retained records accept a lower-case canonical UUID as well as a positive integer id, so packages whose records use UUID keys can report what they kept. Any other string, including upper-case, braced or nil UUIDs, is refused.
- Permanently deleting a site is refused while a package holds records that must be kept, such as form submissions under legal hold, which the database would otherwise delete with the site. Packages report such records by tagging a `Capell\Core\Contracts\Privacy\RetainsSiteRecords` implementation with `RetainsSiteRecords::TAG`. The site policy also denies `forceDelete` in that case.

### Added

- The package cache records which Composer packages it was built from. `capell:doctor` (`core.packages.cache-fresh`), the Site Health "Package cache" row, the dashboard health card (`core.package-cache`) and, in production, Laravel's `/up` route fail when the installed packages changed after the cache was built or the automatic rebuild after `composer install` failed, instead of the site quietly hiding new packages or breaking after a removal. Rebuild with `php artisan capell:package-cache`.
- The activity rollup keeps a daily count per page and per click name for a year (at most 200 of each per site, language and day, the rest under `(other)`), so the dashboard's top pages, trending pages and top clicks cover the whole period instead of only the one to seven days of raw activity. Search terms are never kept. `capell:activity:rollup` also rolls up any held day that has no completed rollup, and keeps going past a day that fails.
- Packages can catalogue every outbound message, whatever the channel, through a neutral contract: a stable source key per message class and channel (with raw mail kept as its own unattributed source), the owning package resolved from installed manifests, and discovery of the Mailable and Notification classes in installed packages before they are sent.

### Fixed

- A super admin could delete their own account, or every super admin, from the Users list, and could untick Super admin on the last one, which left nobody able to manage the site: the super admin bypass skips the user policy. The admin now refuses, with a plain message, to delete your own account from the Users list, to delete the last super admin by any route a signed-in person reaches, to take the Super admin role away from the last super admin in the user form, and to rename the Super admin role or move it to another guard, which would strip every super admin at once.
- Choosing a language in the admin user menu changed nothing when the language record carried a regional locale such as `de_DE`: the admin ships its strings under `de`, and Laravel does not fall back from one to the other. The admin now uses the translations for the record's language, offers only languages it has translations for, and hides the language block while fewer than two are available.
- The admin header now holds Preview site (or the site switcher), Search, Tools and the user menu. The apps grid moved into Tools, and packages add Tools entries every admin user sees through `Capell\Admin\Contracts\AdminTools\HeaderMenuItem` (tag `HeaderMenuItem::TAG`). **Admin settings → Admin header** switches Preview site, Search, Apps and each package entry off site-wide; all stay on until switched off. Tools now shows for every admin user who has something in it, with the site tools still limited to administrators. Below the large breakpoint, Preview site and the site switcher move into Tools as rows, so a phone's top bar holds only the menu button, Search, Tools and the user menu. The user form's Admin Language field is hidden, like the user-menu language block, while only one admin language is available.
- On narrow screens, Preview site, the site switcher, workspaces and tools were copied into the slide-out sidebar. That copy is removed: workspaces and tools stay in the top bar's Tools menu at every width, and below the large breakpoint Preview site and the site switcher are rows in Tools.
- Upgrade readiness refused the web upgrade only when the default queue connection was named `sync` or `database`. It now applies the same checks as the queued installers to the default connection, whatever it is called, so a sync driver, a connection that is not configured, or a database queue with no jobs table blocks the web upgrade and points to the manual command.
- A site that cannot be loaded is logged once per site and language per cache window, not on every request, so a misconfigured site no longer writes a log line for each Insights beacon. The request still fails and its caller still reports it.
- Admin pages reuse the global administrator lookup within read requests and check workspace preference column availability once per request. Role checks after tracked database writes, including writes through a separate connection, still read the current assignment.
- Rolling up a day again after the activity prune had removed part of it replaced the stored daily page-view, search and click totals with the smaller remainder. `capell:activity:rollup` now refuses to roll up a day again once its raw rows are gone or the earliest bucket it counted has gone, keeps the stored totals and says why. A day rolled up before the upgrade is counted again, and none of its saved totals falls: a total higher than the rows still held is kept and the day is marked partial. A day that had no activity can still be rolled up again. The same applies to unique visitors and the visitor-marker retention. The activity prune now removes whole UTC days.
- A site-wide visitor figure added up each language's visitors, so a visitor who read two languages counted twice that day. The visitor rollup now keeps a site-wide count as well, and the dashboard reads it.
- Trending pages could show a page as gaining when it had been counted under `(other)` on an earlier day of a site with more than 200 pages. Trending now counts each page's gain as the least it can be. A click a visitor named `(other)` is now counted with the overflow rather than replaced by it.
- The activity rollup and prunes could run side by side: a prune could remove a day while the rollup was counting it, and two rollups could fold the same rare arrival sources into `(other)` twice. The rollup, its source fold and the three prunes now share one lock held by the activity database (a named lock on MySQL and MariaDB, an advisory lock on PostgreSQL, a lock file beside an SQLite database), so it holds across servers whatever cache each uses, and each day's fold adds only the arrivals of the names it removed. The lock is taken on the server written to, never a read replica; a PostgreSQL transaction pooler without a direct endpoint and a connection listing several write servers are refused; every removal first checks the lock is still held; and the `core.activity-maintenance-lock` health check warns when it has been held for more than six hours, and on a database that offers no such lock, where the rollup and prunes cannot run (so `capell:health` reports a warning there).
- `capell:activity:rollup --day=` accepted today, and the prune then treated arrivals after that run as counted and removed them. Today is now refused, and a rollup counts a day whole only when the start it recorded before reading is after the day ended, so the nightly catch-up counts the day again before the prune removes it.
- The rollup and prunes could not tell which days the release before had counted whole: its runs recorded their start only after reading the day, and counted only the sites and languages enabled then. The first `capell:activity:rollup` after the upgrade counts every held day again, for every site and language holding activity, whether collection is on or off, and records that it has; until then every activity and daily-count prune refuses and says why. A day the old prune cut through, shown by a saved total higher than the rows still held, keeps that total and is recorded as partial, and no page trends against it; views that arrived after an earlier rollup read the day, and sites it left out, are counted. The saved totals of a site or language a rollup does not count are now kept, not deleted.
- A visitor day rolled up before the site-wide count existed lost the chance of one when its markers were pruned. The rollup now counts such a day again from its held markers, and the visitor prune keeps them until it has.
- Trending pages compared the period with an earlier one whose older days were already pruned, so most pages looked as if they had gained. Trending is now shown only when both periods are known in full, and an earlier period known to have no views counts as known.
- The dashboard's audience stat added up each day's visitors and called the sum "Visitors", although a returning visitor counts once per day. It now shows average daily visitors, with the visitor-days behind it, and "Views per visitor" is now "Views per daily visitor".
- A referrer or campaign name that brought fewer than three arrivals in a UTC day is counted under `(other)` once the day is over, so the year of arrival sources keeps no name that only one or two arrivals brought. The counts have no visitor link, so this counts arrivals, not people.
- A page whose type is set to never be cached no longer has its render data stored and reused between requests. Its content widgets are now built for every request, so output that depends on the visitor cannot reach another visitor.
- A fallback-language path no longer moves permanently to the translated URL when the requested language's domain is disabled; it answers not found, as it already did when the language had no domain. The one-hour lifetime of that redirect is now documented in the page cache architecture notes.

### Added

- Reorganised the admin sidebar into fixed groups. It now shows four (Website, Design, Grow and Settings) plus a collapsed Developer group for developers and the super admin; Marketing, Business and Reports fold into Grow, and Users and System into Settings. Packages choose a group from `NavigationGroupEnum` instead of registering their own, can replace a core item with `CapellAdmin::replaceNavigationItem()`, and list their settings pages on the Settings page instead of the sidebar. Limits of 8 groups and 10 items per group are enforced by tests, and Recently deleted moves to the sidebar footer. Old group keys and labels are no longer mapped: an item that returns one appears under Settings.
- Documented website-specific page fields with a Client name walkthrough, extension examples, storage and lifecycle comparisons, and reproducible screenshot fixtures.

- Added a progress bar across the `capell:install` steps and a closing summary of 60 lines or fewer (what was installed, the site and admin addresses and the next steps). Plain step lines replace the bar in CI and `--no-interaction` runs, and `-v` keeps the detailed install log and full handoff.
- Added a short install-shaped "What next" list to the `capell:install` handoff (sign-in, first page, theme, content packages or the pending asset build), exported as `tips` in the JSON handoff.
- Added a simple CLI installation flow with one confirmation for foundation defaults, editable customisation, reusable profiles, optional application URL updates and frontend dependency builds.
- Added fail-closed Project Build target compatibility verification and a consumer-owned package installation boundary for applying signed manifests in exact release order.
- Added the Core Filament-neutrality seam and the draft 2.x compatibility decision, dependency baseline, consumer fixture, and old-package failure wording. The 1.x adapters and `filament/support` requirement remain active.
- Added an ordinary draft-save control in the configured page action position without duplicating extension-provided draft actions.

### Changed

- For metric collector authors: rolling up a day again now replaces the saved daily values only for the scopes that run is asked to count. A scope the run is not asked for, such as a site switched off or a language removed since the day was first rolled up, keeps its earlier values instead of losing them. A collector must still cover every scope it is asked for, with one sample for each of its definitions that counts that kind of scope, or the run is recorded as failed and nothing is replaced. So to set a scope's day to nothing, cover the scope and report a zero sample for each definition that counts that kind of scope; it is stored as zero. This applies to every collector that `RollupDailyMetricsAction` runs, including site stats, insights and the extension cookbook's examples.
- Moved the public frontend resource contract into Core. A package that adds styles or scripts to public pages now depends only on Core, and needs `capell-app/core` `^1.0.79`. Update your imports; the old Frontend names are removed, with no aliases:
    - `Capell\Frontend\Contracts\FrontendResourceContributor` and `FrontendResourceSourceData` → `Capell\Core\Contracts\Rendering\…`
    - `Capell\Frontend\Data\FrontendResourceContextData` and `FrontendRuntimeManifestData` → `Capell\Core\Data\Rendering\…`
    - `Capell\Frontend\Data\Assets\FrontendResourceData`, `FrontendResourceContributionData`, `FrontendResourceActivationData` and `InlineResourceSourceData` → `Capell\Core\Data\Rendering\Assets\…`
    - `Capell\Frontend\Enums\FrontendResourceKind`, `FrontendResourcePlacement`, `RenderingStrategyEnum` and `ScriptExecutionMode` → `Capell\Core\Enums\Rendering\…`

    The contributor tag `capell.frontend.resource-contributor` and every shape stay the same.

- Renamed Core's `backup` and `redirects` config files to `capell-backup` and `capell-redirects`, so publishing Core no longer writes a `config/backup.php` that clashes with spatie/laravel-backup or a redirects package. An app that still sets the old `backup.*` or `redirects.*` Capell keys keeps its values for this minor version and receives a deprecation naming the new file; move them to `config/capell-backup.php` and `config/capell-redirects.php`.
- Added named constructors to the Core exceptions that were empty classes. The component, theme and layout not-found messages now say where to register what is missing; every earlier message text is kept as the start of the new one.
- Grouped Admin navigation with local menus for secondary Design tools; removed the separate marketing dashboard page and composed its widgets into Dashboard.

### Fixed

- Stopped `capell:install` aborting with "no such table: cache" on a fresh app that caches in the database: Data structure cache reads now count as misses until the migrations have created the cache table.
- Registered the compiled Admin theme during panel installation, preserving explicit themes and reporting customised provider methods that need manual configuration.
- Resolved missing installer packages before application or database changes, clarified catalogue licensing and first-site URLs, and reported partial failures with focused recovery commands.
- Preserved local Core path constraints during Composer downloads and avoided borrowing vendor migration stubs from a different installed version.
- Preserved site domain ports and the selected site across page creation, validated duplicate page URLs before saving, and simplified page tools and layout navigation.
- Avoided repeated admin contribution sorting and quadratic receipt deduplication during application boot, preserving registration order and cache invalidation.
- Emitted declared package-specific theme identity tokens while rejecting malformed names, reserved core-property collisions, and values outside their declared vocabulary.
- Published generated theme-token CSS atomically and restored genuine database selection in the full CI matrix.

## v1.0.0 - 2026-07-11

Public re-baseline. The repository history was consolidated into a fresh 1.0.0
baseline on 2026-07-11. Releases continue from this baseline as root `v1.0.x`
tags, with per-package tags for the split packages (core, admin, frontend,
installer, marketplace).

## Pre-reset releases (2025-06-09 to 2026-07-09)

The pre-reset `v2.0.x` and original `v1.0.x` numbers describe releases before
the 2026-07-11 re-baseline. Local clones may still retain these historical tags;
their presence does not establish a supported 2.x line. Their work is included
in the consolidated 1.0.0 baseline above. Use the 1.x release notes and the
split-package tags for the current Foundation line; a historical tag or commit
date does not establish a current package publication or application deployment.
