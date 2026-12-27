# Choose your frontend

Build your frontend your way: start from a Capell theme, or build your own with no compromise.

This page sets the ways to build the public site side by side, then says where a theme ends, where a widget ends and where your own application views begin. Every route except the last renders through the same Laravel application that runs Admin.

## The ways to build the public site

| Route                                   | Suits                                                                      | You write                                                                                              | Capell gives you                                                                        | You give up                                                                                 | Maturity                                | Read next                                                                                                                 |
| --------------------------------------- | -------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------ | --------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------- | --------------------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| Use a Capell theme as it is             | A site that needs to go live before anyone writes templates                | Nothing; editors pick presets in Theme Library                                                         | Layouts, presets, brand tokens, dark mode and assets from the theme package             | Markup beyond what the theme's presets and tokens change                                    | Stable (`capell-app/theme-foundation`)  | [Theme Library](../admin/theme-library.md)                                                                                |
| Change a theme                          | A site that is close to a theme but needs its own colours, fonts or views  | A child theme that sets `extends` and holds only the changed views and assets                          | Everything the parent theme renders, plus your overrides                                | Some upgrade work when the parent theme changes a view you replaced                         | Stable                                  | [Creating custom themes](../packages/creating-custom-themes.md)                                                           |
| Write your own theme in Blade           | A team with its own design that wants Capell pages in the same Laravel app | Blade views registered with `LayoutViewRegistry`, and render data from a `PublicRenderDataContributor` | Routing, site and language resolution, draft preview, page history, caching and headers | Theme Library presets and tokens, unless you add a theme definition                         | Stable; the contributor is experimental | [Build a client site](../getting-started/build-a-client-site.md), [Build a page](../getting-started/building-pages.md)    |
| Livewire on Capell pages                | Pages with forms, filters or live data                                     | Livewire components, and a `rendering_strategy` on the page type                                       | The same page pipeline, with Livewire allowed only on the pages that opt in             | Full-page HTML caching for the interactive requests                                         | Stable                                  | [Application pages](application-pages.md) for full Livewire routes inside the theme                                       |
| Inertia with Vue                        | A team that already writes Vue and wants Capell pages as Inertia props     | A theme whose definition declares `FrontendRuntime::Inertia`, and Vue page and widget components       | The Inertia bridge, the `Capell/Page` component name and sanitised page props           | A Vite build for Vue; no first-party Inertia theme is published yet                         | Beta (`capell-app/inertia`)             | [Capell Inertia runtime](../getting-started/inertia-runtime.md), [Inertia widgets](../getting-started/inertia-widgets.md) |
| Hybrid: Capell pages beside your routes | An app that already has `/dashboard`, `/pricing` or an account area        | Your own routes and controllers, as today                                                              | Every path your routes do not claim, and an optional themed shell for your routes       | Nothing on your routes; themed shells are experimental                                      | Stable; Application pages experimental  | [Frontend extensions: routes and reserved paths](../packages/frontend-extensions.md#routes-and-reserved-paths)            |
| A separate frontend over `/api/v1`      | A Next.js, Nuxt or mobile client that must stay outside Laravel            | The whole frontend, reading JSON                                                                       | Read-only pages, navigation, collections, search, media and token-scoped draft preview  | Capell's HTML rendering, themes, widgets and HTML cache; Capell is not built headless-first | Preview (`capell-app/api`)              | [API package](https://docs.capell.app/packages/api)                                                                       |

React is shown in the Inertia docs as a worked example through `capell-app/inertia-react-adapter`, which is also beta. Vue is the default adapter (`CAPELL_INERTIA_ADAPTER=vue`).

## A minimal example for each route

### Use a Capell theme as it is

`capell:install` installs Foundation as the default theme. If your site was installed without it, add Layout Builder and Foundation, then make Foundation the live theme. Its theme key is `default`.

```bash
composer require capell-app/layout-builder capell-app/theme-foundation
php artisan capell:package-cache:clear
php artisan capell:extension-install capell-app/layout-builder
php artisan capell:extension-install capell-app/theme-foundation
php artisan capell:theme:activate default --all-sites
```

Editors then choose a preset and change tokens such as `primaryColor` or `headingFont` in **Theme Library → Customise**, and check the result in **Preview** before **Apply**.

### Change a theme

Scaffold a project-local child theme that extends Foundation. It holds only what you change.

```bash
php artisan capell:make:theme acme --name=Acme --extends=default --local
```

The scaffold writes `capell.json`, Composer metadata, a runtime provider, a footer view that replaces the parent theme's footer, a CSS file and a package contract test in `packages/acme-theme`, as the Composer package `app/acme-theme`, then prints the commands that make it usable. Run them in this order:

```bash
composer config repositories.acme-theme path packages/acme-theme
composer require app/acme-theme:@dev
php artisan capell:package-cache:clear
php artisan capell:extension-install app/acme-theme
php artisan capell:theme:activate acme --default-site --default
php artisan capell:frontend-tailwind-assets
php artisan capell:theme:doctor acme --path=packages/acme-theme
```

### Write your own theme in Blade

Register your views in a service provider. The starter kit does exactly this in `app/Providers/AppServiceProvider.php`:

```php
use Capell\Core\Support\Themes\LayoutViewRegistry;

$views = app(LayoutViewRegistry::class);
$views->registerLayout('capell.themes.capell-app.studio.layout', 'Studio');
$views->registerMaster('capell.themes.capell-app.studio.empty', 'Studio');
```

Select the views on a layout in Admin (**Files**: `layout_file` and `master_file`). The layout view receives `$publicRenderData`, `$pageRecord`, `$site`, `$language`, `$layout`, `$theme` and `$slot`. Read your own values from `$publicRenderData->extensionData('your-key')`, filled by a class tagged with `PublicRenderDataContributor::TAG`, so the view never queries models:

```blade
@php ($studio = $publicRenderData->extensionData('studio'))
<h1>{{ $studio->title }}</h1>
```

Unregistered `master_file` and `layout_file` values are rejected when a layout is saved and return a generic 404 at render time.

### Livewire on Capell pages

Opt a page type in by setting `rendering_strategy` in its `meta` to `blade-islands` (Blade with Livewire components where you place them) or `livewire` (a full Livewire page). The default is `blade`. Public HTML that contains Livewire state on a page without one of these strategies fails the public render contract, unless an installed package declares that it requires Livewire.

A full Livewire route of your own can render inside the theme as an application page:

```php
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('capell::application')]
final class Orders extends Component {}
```

```php
Route::middleware(['web', 'auth', 'frontend.application:account'])
    ->get('/account/orders', Orders::class);
```

The `account` area must exist first: create its shell page type and register it with `ApplicationAreaRegistry`, as [Application pages](application-pages.md) shows. An unregistered area throws.

Application pages are always private: they send `Cache-Control: no-store, private`. The HTML cache package does not serve Livewire or Inertia requests from cache.

### Inertia with Vue (beta)

`capell-app/inertia` and `capell-app/inertia-vue-adapter` are not on Packagist yet, so Composer cannot install them. Once a project has both packages, enable them:

```bash
php artisan capell:package-cache:clear
php artisan capell:extension-install capell-app/inertia
php artisan capell:extension-install capell-app/inertia-vue-adapter
```

The bridge renders pages through the `capell-inertia::app` root view and the `Capell/Page` component. You also supply the theme: its `ThemeDefinitionData` sets `runtime: FrontendRuntime::Inertia`. No first-party Inertia theme package is published at the moment, so this route starts with writing that theme.

### Hybrid: Capell pages beside your routes

Capell's page route is a fallback (`Route::get('{url}', PageController::class)->fallback()` in `packages/frontend/routes/web.php`), so any route your application registers answers first. Capell answers every other path. Capell registers its own `/` route only when `capell-frontend.register_home_route` is `true`.

Reserve a prefix you will use later so the page fallback returns 404 for it instead of looking up a page:

```php
use Capell\Frontend\Support\Routing\ReservedFrontendPathRegistry;

resolve(ReservedFrontendPathRegistry::class)->reservePrefix('dashboard');
```

To wrap one of your routes in the theme's header and footer, use [Application pages](application-pages.md) (experimental).

### A separate frontend over `/api/v1`

```bash
composer require capell-app/api
```

```http
GET /api/v1/pages/resolve?url=/about
GET /api/v1/navigation
```

The API is read-only. Published pages need no token by default; draft preview uses Sanctum tokens. Use it when the frontend cannot live in the Laravel app. When it can, one of the routes above keeps preview, caching and themes in one place.

## Theme, widget or your own view

Each piece has one job.

**A theme is the look.** Layouts, brand tokens, presets and the views that wrap content. It never queries models: views read the hydrated render data Capell prepares. See [Frontend themes](themes.md).

**A widget is one piece of content an editor places.** A registered key, the data the editor fills in, and a view that receives prepared data. Widgets come from Layout Builder (`LayoutWidgetRegistry`) and are placed in a layout's containers. See [Widgets](widgets.md) and [Widget registration](widget-registration.md).

**An app view is yours.** Your route, your controller, your view. Capell does not render it unless you ask, through [Application pages](application-pages.md) (experimental).

| I want to…                                                   | It belongs in                                                                 |
| ------------------------------------------------------------ | ----------------------------------------------------------------------------- |
| Change the site's colours, fonts or corner radius            | The theme: a preset or tokens in Theme Library                                |
| Change the site header, footer or logo markup                | The theme: views registered with `ThemeChromeRegistry`                        |
| Give one bespoke page its own markup                         | The theme: a dedicated layout with its own `master_file`                      |
| Let editors add a pricing table to any page                  | A widget                                                                      |
| Let editors place a call to action or card grid              | A widget                                                                      |
| Add a contact form editors can place on a page               | A widget, with `rendering_strategy` `blade-islands` if it uses Livewire       |
| List products from your own Eloquent models on a Capell page | A widget whose data is prepared in PHP, never queried from Blade              |
| Build a signed-in dashboard or account area                  | Your own route; add `frontend.application:{area}` to show it inside the theme |
| Keep `/pricing` as a controller you already have             | Your own route; it wins over the page fallback                                |
| Serve JSON to a mobile app                                   | `capell-app/api`                                                              |

## What every route keeps

Draft preview, page history and restore, scheduled publishing and per-site, per-language URLs belong to the page record, not to the view that renders it. Capell resolves the site, language, page and its publish dates before any view runs, so they work the same with a Capell theme or with views you wrote.

Views your application registers through `LayoutViewRegistry` get the same draft preview and restore as a theme package. `packages/frontend/tests/Feature/HostLayoutViewPreviewAndRestoreTest.php` renders a draft through host-registered views in preview while its public URL returns 404, and serves the restored version through the same views after a restore.

This does not apply to the separate-frontend route: an API client renders its own HTML, so it shows a draft only when it requests the page with a preview token. It does not apply to your own routes either, which are ordinary Laravel responses.

## Related guides

- [Frontend](index.md)
- [Build a page](../getting-started/building-pages.md)
- [Page history and rollback](../development/page-event-history.md)
- [Public HTML safety](public-html-safety.md)
