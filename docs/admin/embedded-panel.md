# Add Capell to an existing Filament panel

If your application already runs a Filament panel, you can add Capell's screens to it instead of giving Capell a panel of its own. Your panel keeps its brand, sign-in page, dashboard, navigation, theme and other screens. Capell adds its screens under one navigation group and checks access through its own role store, so your User model and your permission tables are not changed.

## Set it up

1. Install Core and Admin, then run the installer with your panel's ID and an account that already exists:

    ```bash
    composer require capell-app/core capell-app/admin -W
    php artisan capell:install --panel=backoffice --admin-email=you@example.com --plan
    php artisan capell:install --panel=backoffice --admin-email=you@example.com
    ```

    `--plan` lists every file and table the install would change, and changes nothing. The install adds the plugin line below to your panel provider and sets two values in `.env`: `CAPELL_PANEL_MODE=embedded` and `CAPELL_REFUSE_ACCOUNTS_WITHOUT_POLICY=false`. Set both in your other environments too. The account gets the Administrator role on every site.

    ```php
    ->plugin(CapellAdminPlugin::make()->embedded())
    ```

    Capell keeps its role assignments in its own `capell_role_assignments` table and never runs Core's or Admin's migrations that change Spatie's permission tables. Some other packages have their own: see [Upgrading an embedded install](../operations/upgrading.md#upgrading-an-embedded-install). `embedded()` throws an error naming `CAPELL_PANEL_MODE` if the panel mode is not `embedded`. If you add the line yourself, give the panel its `->id()` first, because packages register their screens for that ID as the plugin is added.

2. Add Capell's views to your panel theme, then run `npm run build`. Without this step Capell's screens open with oversized icons and no spacing. If your panel has no theme yet, make one with `php artisan make:filament-theme` first. In the theme CSS file:

    ```css
    @source '../../../../vendor/capell-app/admin/resources/views/**/*.blade.php';
    @source '../../../../vendor/capell-app/marketplace/resources/views/**/*.blade.php';
    @source '../../../../storage/capell/tailwind-classes.txt';
    ```

3. If your panel has a Users or Roles screen of its own, make sure its model has a policy, for example with `php artisan make:policy UserPolicy --model=User`. Without one, Filament opens the screen to everybody who may enter the panel. Capell's own roles do not decide this. `php artisan capell:doctor` names a model that has no policy.

4. Before you deploy, make sure your User model implements `Filament\Models\Contracts\FilamentUser`. Filament lets any signed-in account into a panel on a local machine, and nobody into it elsewhere until your model has `canAccessPanel()`. `php artisan capell:doctor` says so when people with a Capell role cannot open the panel.

5. Give other people a Capell role. Capell does not read your own roles or permissions. Each role adds to the one before it:

    | Role          | Value           | Can                                                                                                                                                         |
    | ------------- | --------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------- |
    | Author        | `author`        | Create and edit pages, page addresses, redirects and media. On a page that is already live, they can also publish their changes, which visitors see at once |
    | Editor        | `editor`        | Also publish, restore and roll back pages, and open Recently deleted                                                                                        |
    | Administrator | `administrator` | Also delete pages, media and redirects, and manage menus, its site's settings, page restrictions and the public sitemap                                     |

    There is no screen for this in your panel yet, so give roles from code:

    ```php
    use Capell\Core\Contracts\Permissions\UserAccess;

    resolve(UserAccess::class)->assignOnSite($user, $site, 'editor');
    resolve(UserAccess::class)->assignGlobally($user, 'administrator');
    ```

    Settings, Extensions, Layouts, Themes, Blueprints, Languages, Security, Site health, Upgrade and Reports are developer tools. They open for an account whose `show_developer_tools` column is on. The installer switches it on for the account you name.

Who may open your panel is still decided by your own `canAccessPanel()`. Capell decides only who may use Capell's screens. Your own policies decide who may manage your users and roles. An install from an earlier release keeps Capell's rule there until you add a policy: see [Your own Users and Roles screens](../operations/upgrading.md#your-own-users-and-roles-screens).

## Which site people work on

- Somebody with a role on every site sees all sites until they pick one from the switcher.
- Somebody with roles on certain sites works on one at a time. They start on the default site when it is one of theirs, or on their first, and the switcher offers only their own sites.
- A page, menu or site opened from a link opens in its own site, and only for somebody with a role there. Other records, such as an image, answer "not found" until that person switches to the record's site.

## Show pages to visitors

`capell:install --panel` installs Core and Admin only, so nothing shows Capell pages to visitors yet, and the page editor has no **Preview** button. To add public pages:

```bash
composer require capell-app/frontend capell-app/marketplace capell-app/navigation capell-app/layout-builder capell-app/theme-foundation -W
php artisan capell:extension-install capell-app/navigation
php artisan capell:extension-install capell-app/layout-builder
php artisan capell:extension-install capell-app/theme-foundation
php artisan capell:upgrade
php artisan capell:frontend-after-install --apply
```

- `capell:upgrade` creates the tables of Frontend and Marketplace, which `capell:extension-install` does not accept. Run it after the three installs, because Theme Foundation's upgrade needs a table that Layout Builder creates. Until it has run, the Extensions screen shows an error.
- Navigation has a setup command of its own that makes the first menus, listed by `php artisan list capell`. Run it once. Until then, **New Menu** asks for a blueprint that does not exist.
- `capell:frontend-after-install` prints an import and an `input` line for `vite.config.js` when they are missing. Add them and run it again.

Your application's own routes always win. Capell serves `/` only when you remove your own route for it.

An extension may ask your User model what somebody may do, with methods such as `checkPermissionTo()`. When your model has no such method, Capell answers from the Capell role. When it has one, because it uses Spatie's `HasRoles`, your own roles answer, and an extension's screens stay hidden from people your roles do not give its permissions to.

## Name the navigation group

Capell's screens appear under one group, in this order: Pages, Media, Navigation (when the Navigation package is installed), Sites and Extensions. The group is called "Content" unless you name it:

```php
CapellAdminPlugin::make()->embedded('Website')
```

Or set it once with `capell-admin.embedded.navigation_group` in `config/capell-admin.php`:

```php
'embedded' => [
    'navigation_group' => 'Website',
],
```

A name passed to `embedded()` wins over the configuration value. If your panel names its groups with an enum, pass the case instead: `embedded(NavigationGroup::Website)`.

## What changes in your panel and what does not

| Capell adds                                                                          | Capell leaves as you set it                                        |
| ------------------------------------------------------------------------------------ | ------------------------------------------------------------------ |
| Its resources and pages, under one navigation group                                  | Brand name, logo, colours and theme                                |
| Its site switcher and lockdown banner, on Capell's screens only                      | Sign-in page; no sign-in links, invitations or temporary passwords |
| Site scope, lockdown, admin language and request profiling, on Capell's screens only | Dashboard and its widgets                                          |
| Its default sort, on Capell's own tables only                                        | Navigation groups, order and sidebar layout                        |
|                                                                                      | Your resources' tables and create actions                          |
|                                                                                      | User menu and avatars                                              |

Capell's own dashboard, its Users and Roles screens and its dashboard widgets are not added.

## Screens that are not in the menu

These work, but nothing in your panel links to them. Add a navigation item of your own, or open them by address under your panel's path:

| Screen                                       | Address                                                  | Opens for                     |
| -------------------------------------------- | -------------------------------------------------------- | ----------------------------- |
| Recently deleted pages                       | `/recently-deleted`                                      | Editor, Administrator         |
| Redirects, page addresses                    | `/redirects`, `/page-urls`                               | Everybody with a role         |
| Settings                                     | `/settings`                                              | Accounts with developer tools |
| Layouts, Themes, Blueprints, Block templates | `/layouts`, `/themes`, `/blueprints`, `/block-templates` | Accounts with developer tools |
| Languages                                    | `/languages`                                             | Accounts with developer tools |
| Site health, Security, Upgrade, Reports      | `/site-health`, `/security`, `/upgrade`, `/reports`      | Accounts with developer tools |

Capell sends notifications, for example when a page is waiting for review, but your panel shows them only when it has Filament's bell. Add `->databaseNotifications()` to the panel, or those people are told nothing.

## Show the first-run checklist

Capell's setup checklist is a widget you can add to your own dashboard while you set Capell up:

```php
use Capell\Admin\Filament\Widgets\Dashboard\FirstRunChecklistFilamentWidget;

$panel->widgets([FirstRunChecklistFilamentWidget::class]);
```

It shows to anyone with a Capell role, on every site or on the site they are working in.

## Not included yet

- Creating a second site: no role can do it from the panel.
- Going back to **All sites** in the switcher once a site is picked. Sign out and in again to see every site.
- A screen for giving people Capell roles.
- Choosing the admin language, and the Tools menu.
- Impersonation, invitations, sign-in links and temporary passwords.
- Activity logging on your User model.
- `capell:uninstall --panel`.

If your panel uses Spatie's teams feature, Capell reads your team ID as a Capell site ID on your own screens, so Capell's group and checklist there follow the Capell site with that ID.
