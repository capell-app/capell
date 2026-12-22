# Add Capell to an existing Filament panel

If your application already runs a Filament panel, you can add Capell's screens to it instead of giving Capell a panel of its own. Your panel keeps its brand, sign-in page, dashboard, navigation, theme and other screens. Capell adds its screens under one navigation group and checks access through its own role store, so your User model and your permission tables are not changed.

## Set it up

1. Set the panel mode in `.env`, before you run Capell's migrations:

    ```dotenv
    CAPELL_PANEL_MODE=embedded
    ```

    In embedded mode Capell keeps its role assignments in its own `capell_role_assignments` table and never runs Core's or Admin's migrations that change Spatie's permission tables. Some other packages have their own: see [Upgrading an embedded install](../operations/upgrading.md#upgrading-an-embedded-install). See [Configuration](../development/configuration.md) for the setting.

2. Add the plugin to your panel provider:

    ```php
    use Capell\Admin\Filament\Plugin\CapellAdminPlugin;

    public function panel(Panel $panel): Panel
    {
        return $panel
            // ... your existing panel configuration
            ->plugin(CapellAdminPlugin::make()->embedded());
    }
    ```

    `embedded()` throws an error naming `CAPELL_PANEL_MODE` if the panel mode is not `embedded`, so a panel never runs half embedded. Give the panel its `->id()` before this line: packages register their screens for that id as the plugin is added.

3. Add Capell's views to your panel theme, so Tailwind builds the classes Capell's screens use. In your theme CSS file:

    ```css
    @source '../../../../vendor/capell-app/admin/resources/views/**/*.blade.php';
    @source '../../../../vendor/capell-app/marketplace/resources/views/**/*.blade.php';
    @source '../../../../storage/capell/tailwind-classes.txt';
    ```

4. Give people a Capell role template. Capell does not read your own roles or permissions. Each template adds to the one before it:

    | Template   | Can                                                                                                   |
    | ---------- | ----------------------------------------------------------------------------------------------------- |
    | Editor     | Create and edit pages, page addresses and media                                                       |
    | Publisher  | Also publish, restore and roll back pages                                                             |
    | Site admin | Also delete, and manage navigation, its site's settings, redirects and page restrictions              |
    | Developer  | Also blueprints, layouts, themes, block templates, languages and extensions; given on every site only |

    `capell:install --admin-email=<email>` gives that existing account Site admin on every site. Until the embedded Users screen arrives, give other people a template from code:

    ```php
    use Capell\Core\Contracts\Permissions\UserAccess;

    resolve(UserAccess::class)->assignOnSite($user, $site, 'editor');
    resolve(UserAccess::class)->assignGlobally($user, 'publisher');
    ```

Who may open your panel is still decided by your own `canAccessPanel()`. Capell decides only who may use Capell's screens.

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

Capell's own dashboard, its Users and Roles screens and its dashboard widgets are not added. Pages Capell does not list in its group, such as Settings or Site health, can still be opened by URL by people whose role template allows them.

## Show the first-run checklist

Capell's setup checklist is a widget you can add to your own dashboard while you set Capell up:

```php
use Capell\Admin\Filament\Widgets\Dashboard\FirstRunChecklistFilamentWidget;

$panel->widgets([FirstRunChecklistFilamentWidget::class]);
```

It shows to anyone holding a role template, on every site or on the site they are working in.

## Not included yet

Embedded mode does not yet include impersonation, invitations and sign-in links, Capell's Users and Roles screens, or activity logging on your User model. If your panel uses Spatie's teams feature, Capell reads your team id as a Capell site id on your own screens, so Capell's group and checklist there follow the Capell site with that id. The `capell:install --panel=<id>` option that adds the plugin and sets the panel mode for you is coming next.
