# Add Capell to an existing Filament panel

If your application already runs a Filament panel, you can add Capell's screens to it instead of giving Capell a panel of its own. Your panel keeps its brand, sign-in page, dashboard, navigation, theme and other screens. Capell adds its screens under one navigation group and checks access through its own role store, so your User model and your permission tables are not changed.

## Set it up

1. Install Capell, then run the installer with your panel's ID and an account that already exists:

    ```bash
    composer require capell-app/capell
    php artisan capell:install --panel=backoffice --admin-email=you@example.com --plan
    php artisan capell:install --panel=backoffice --admin-email=you@example.com
    ```

    `composer require` alone changes nothing in how your application works. `--plan` lists every file and table the install would change, and changes nothing. The install adds the plugin line below to your panel provider and sets two values in `.env`: `CAPELL_PANEL_MODE=embedded` and `CAPELL_REFUSE_ACCOUNTS_WITHOUT_POLICY=false`. Set both in your other environments too. The account gets the Administrator role on every site.

    If Composer stops because Filament or another package is locked to an older version, add `-W` to the first command. Composer then updates those packages too, so test your application afterwards.

    If visitors should never see Capell pages, for example because Capell only holds content for an application of your own, replace the first command with `composer require capell-app/core capell-app/admin -W`. That leaves out Frontend and Marketplace.

    ```php
    ->plugin(CapellAdminPlugin::make()->embedded())
    ```

    Capell keeps its role assignments in its own `capell_role_assignments` table and changes nothing in Spatie's permission tables. A few packages did in earlier releases: see [Upgrading an embedded install](../operations/upgrading.md#upgrading-an-embedded-install). `embedded()` throws an error naming `CAPELL_PANEL_MODE` if the panel mode is not `embedded`. If you add the line yourself, give the panel its `->id()` first, because packages register their screens for that ID as the plugin is added.

2. Add Capell's views to your panel theme, then run `npm run build`. Without this step Capell's screens open with oversized icons and no spacing. If your panel has no theme yet, make one with `php artisan make:filament-theme` first. In the theme CSS file:

    ```css
    @source '../../../../vendor/capell-app/capell/packages/admin/resources/views/**/*.blade.php';
    @source '../../../../vendor/capell-app/capell/packages/marketplace/resources/views/**/*.blade.php';
    @source '../../../../storage/capell/tailwind-classes.txt';
    ```

    With `capell-app/core` and `capell-app/admin` alone, the first line is `@source '../../../../vendor/capell-app/admin/resources/views/**/*.blade.php';` and the second is not needed.

3. If your panel has a Users or Roles screen of its own, make sure its model has a policy, for example with `php artisan make:policy UserPolicy --model=User`. Without one, Filament opens the screen to everybody who may enter the panel. Capell's own roles do not decide this. `php artisan capell:doctor` names a model that has no policy.

4. Before you deploy, make sure your User model implements `Filament\Models\Contracts\FilamentUser`. Filament lets any signed-in account into a panel on a local machine, and nobody into it elsewhere until your model has `canAccessPanel()`. `php artisan capell:doctor` says so when people with a Capell role cannot open the panel.

5. Give other people a Capell role. Capell does not read your own roles or permissions. Each role adds to the one before it:

    | Role          | Value           | Can                                                                                                                                                            |
    | ------------- | --------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------- |
    | Author        | `author`        | Create pages and change those that are not live yet, and upload media. A live page, and a picture on one, opens for reading and names people who can change it |
    | Editor        | `editor`        | Also publish pages, change live ones, and restore and roll back pages                                                                                          |
    | Administrator | `administrator` | Also delete pages and media, add and change redirects, and manage menus, its site's settings, page restrictions and the public sitemap                         |

    The account you named in step 1 is Capell's owner: Administrator on every site, with developer tools on. The owner opens every Capell screen, adds sites, and gives roles under **People** in Capell's group, to anybody with an account in your application. An Administrator of one site opens **People** too, for the people who already work on that site.

    Capell's people are the accounts of one model, the one in `auth.providers.users.model`. If your application has a second kind of account, do not give those a Capell role: **People** does not list them.

    You can also give roles from code:

    ```php
    use Capell\Core\Contracts\Permissions\UserAccess;

    resolve(UserAccess::class)->assignOnSite($user, $site, 'editor');
    resolve(UserAccess::class)->assignGlobally($user, 'administrator');
    ```

    Settings, Extensions, Layouts, Themes, Blueprints, Languages, Security, Site health, Upgrade and Reports are developer tools. They open for the owner, and for an account whose developer tools the owner switches on under **People** (the `show_developer_tools` column).

    A role of your own never counts in Capell, whatever it is called, and a Capell role never counts in your application. Capell writes to neither your roles nor your permissions.

Who may open your panel is still decided by your own `canAccessPanel()`. Capell decides only who may use Capell's screens. Your own policies decide who may manage your users and roles. An install from an earlier release keeps Capell's rule there until you add a policy: see [Your own Users and Roles screens](../operations/upgrading.md#your-own-users-and-roles-screens).

## Which site people work on

- Somebody with a role on every site sees all sites until they pick one from the switcher. **All sites** in the switcher takes them back.
- Somebody with roles on certain sites works on one at a time. They start on the default site when it is one of theirs, or on their first, and the switcher offers only their own sites.
- A page, menu or site opened from a link opens in its own site, and only for somebody with a role there. Other records, such as an image, answer "not found" until that person switches to the record's site.

## Show pages to visitors

With `capell-app/capell`, everything for public pages is there except the build. Your application builds the stylesheet, and Capell pages answer with an error until it has:

```bash
php artisan capell:frontend-after-install --apply
```

The first time, the command prints an import and an `input` line for `vite.config.js`. Add them and run it again. The command then writes Capell's stylesheet to `resources/css/capell`, adds the npm packages your theme needs to `package.json`, installs them and runs your build.

### Add the visual editor, menus and a theme

These are free extensions. Layout Builder brings the visual editor, Navigation brings menus, and Theme Foundation is the theme the others build on:

```bash
composer require capell-app/layout-builder capell-app/navigation capell-app/theme-foundation -W
php artisan capell:extension-install capell-app/layout-builder
php artisan capell:extension-install capell-app/navigation
php artisan capell:extension-install capell-app/theme-foundation
```

The visual editor has screens of its own, so add two lines to your panel theme's CSS file: `@source '../../../../vendor/capell-app/layout-builder/resources/views/**/*.blade.php';` and `@source '../../../../vendor/capell-app/layout-builder/resources/modules/*/views/**/*.blade.php';`. Without them, parts of the editor lack spacing. Then build:

```bash
php artisan capell:frontend-after-install --apply
```

After `composer require` you can also install them in your panel: open **Extensions**, then **Available**, and choose **Install**. An extension that needs another one first names it there. Add the lines and run the last command afterwards, and again whenever you add a theme. To use another theme, open **Themes** from Capell's **Settings** screen and choose **Use this theme**.

### If you installed Core and Admin alone

Nothing shows Capell pages to visitors, and the page editor has no **Preview** button. To add public pages later:

```bash
composer require capell-app/frontend capell-app/marketplace capell-app/navigation capell-app/layout-builder capell-app/theme-foundation -W
php artisan capell:extension-install capell-app/navigation
php artisan capell:extension-install capell-app/layout-builder
php artisan capell:extension-install capell-app/theme-foundation
php artisan capell:upgrade
php artisan capell:frontend-after-install --apply
```

`capell:upgrade` creates the tables of Frontend and Marketplace, which `capell:extension-install` does not accept. Run it after the three installs, because Theme Foundation's upgrade needs a table that Layout Builder creates. Until it has run, the Extensions screen shows an error.

Your panel theme's CSS file needs three more lines before the last command: the two for the visual editor above, and `@source '../../../../vendor/capell-app/marketplace/resources/views/**/*.blade.php';`.

### Your own routes

Your application's own routes always win. Capell serves `/` only when you remove your own route for it.

An extension's screens follow Capell's roles too. Each extension says which of Author, Editor and Administrator gets each of its permissions, and the owner has them all. To give a role more, name the permissions in `config/capell-admin.php`:

```php
'embedded' => [
    'role_permissions' => [
        'editor' => ['ViewAny:Submission', 'View:Submission'],
    ],
],
```

The three settings are `capell-admin.embedded.role_permissions.author`, `capell-admin.embedded.role_permissions.editor` and `capell-admin.embedded.role_permissions.administrator`. An Administrator also gets what you give the other two. Nobody can be given the right to act as somebody else this way.

## Name the navigation group

Capell's screens appear under one group, and each person sees only what they may open: Pages, Media, an extension's own screens such as Navigation and Articles, Settings, Sites, People, Extensions and Site health. Everything else is listed on Capell's **Settings** screen. The group is called "Content" unless you name it:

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
| Filament's notification bell, for people with a Capell role, when you have none      | Your resources' tables and create actions                          |
| Asking before unsaved changes are lost, on Capell's screens only                     | Your screens keep your panel's `unsavedChangesAlerts()` setting    |
|                                                                                      | User menu and avatars                                              |

Capell's own dashboard, its Users and Roles screens and its dashboard widgets are not added.

If your application keeps files or an activity log in the same `media` and `activity_log` tables as Capell, Capell's screens show only the rows about Capell's own records.

## Where the other screens are

These have no place of their own in the menu. **Settings** in Capell's group links to those a person may open, and each has an address under your panel's path:

| Screen                                       | Address                                                  | Opens for                         |
| -------------------------------------------- | -------------------------------------------------------- | --------------------------------- |
| Redirects, page addresses                    | `/redirects`, `/page-urls`                               | Everybody with a role             |
| Public sitemap                               | `/sitemap`                                               | Administrator                     |
| Settings by topic                            | `/settings`                                              | The owner, and developer tools on |
| Layouts, Themes, Blueprints, Block templates | `/layouts`, `/themes`, `/blueprints`, `/block-templates` | The owner, and developer tools on |
| Languages                                    | `/languages`                                             | The owner, and developer tools on |
| Security, Upgrade, Reports                   | `/security`, `/upgrade`, `/reports`                      | The owner, and developer tools on |
| Activity, translations                       | `/activities`, `/translation-board`                      | The owner                         |

## Notifications

Capell sends notifications, for example when a page is waiting for review. They arrive in Filament's bell. If your panel has no bell, Capell adds one for people with a Capell role and nobody else, as long as your User model uses `Notifiable` and the `notifications` table exists. To decide it yourself, call `->databaseNotifications()` or `->databaseNotifications(false)` after the plugin line.

## Show the first-run checklist

Capell's setup checklist is a widget you can add to your own dashboard while you set Capell up:

```php
use Capell\Admin\Filament\Widgets\Dashboard\FirstRunChecklistFilamentWidget;

$panel->widgets([FirstRunChecklistFilamentWidget::class]);
```

It shows to anyone with a Capell role, on every site or on the site they are working in.

## Take Capell out again

Keep the install in a commit of its own; its file list is what you undo here. The order matters: `composer remove` ends with an error while your panel provider still names Capell, and so does your next build while your Vite config does.

1. Take the `->plugin(CapellAdminPlugin::make()->embedded())` line and its `use` line out of your panel provider, and the two Capell lines out of `vite.config.js` if you added them.
2. Run `composer remove capell-app/capell`, or the Capell packages you required.
3. Delete the migrations the install added to `database/migrations` and `database/settings`. They use Capell's classes, so `migrate` would stop at them in a new environment.
4. Delete `public/vendor/capell-frontend`, `public/capell-logo.svg`, `resources/css/capell`, `bootstrap/cache/capell-*`, `storage/app/capell` and `storage/framework/cache/capell-*`, and take the two `CAPELL_` values out of `.env`.

Capell's tables and its columns on `users` stay in the database, with their content, until you drop them yourself. Your own rows, roles, policies and routes are as they were.

## Not included yet

- Choosing the admin language, and the Tools menu.
- Impersonation, invitations, sign-in links and temporary passwords.
- Activity logging on your User model.
- `capell:uninstall --panel`: see "Take Capell out again" above.

If your panel uses Spatie's teams feature, Capell reads your team ID as a Capell site ID on your own screens, so Capell's group and checklist there follow the Capell site with that ID.
