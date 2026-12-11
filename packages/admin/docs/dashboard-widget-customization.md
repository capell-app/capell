# Dashboard Widgets: Programmatic API

[![Admin dashboard showing the surface where registered overview stats and widgets appear](./images/screenshots/admin-dashboard.png)](./images/screenshots/admin-dashboard.png)

_The dashboard is direct orientation for this API: registered overview stats and Filament widgets resolve into its configured buckets._

Use this guide when a package or app needs to register dashboard Filament widgets, add overview stats, or adjust dashboard defaults in code. For the admin/operator view of the feature, see [Admin dashboard Filament widgets](../../../docs/admin/dashboard-widgets.md).

## Choose The API

| Need                                                   | Use                                                                                             |
| ------------------------------------------------------ | ----------------------------------------------------------------------------------------------- |
| Add a compact metric to the Capell overview            | `CapellAdmin::registerOverviewStat(...)`                                                        |
| Add a standalone Filament widget                       | `CapellAdmin::registerDashboardFilamentWidget(...)`                                             |
| Register package admin surfaces through one bridge     | `AdminBridgeRegistrar::filamentDashboardWidget(...)` or `extensionDashboardFilamentWidget(...)` |
| Add a widget to a resource or page surface             | `CapellAdmin::contributeToAdminSurface(...)` or an `AdminBridge`                                |
| Supply labels/descriptions for dashboard settings      | A class tagged with `DashboardSettingsContributor::TAG`                                         |
| Read dashboard Filament widgets for a dashboard bucket | `CapellAdmin::getDashboardFilamentWidgets($dashboard)`                                          |
| Filter legacy/core built-in widgets                    | `CapellAdmin::getWidgets(...)`                                                                  |

Prefer overview stats for small package counters. Use a standalone dashboard Filament widget for tables, charts, calendars, health panels, setup panels, or anything with its own actions.

## Dashboard Composition

While a site is being set up, the main dashboard holds only work: the **Get your
site ready** checklist, recently updated pages and **Needs attention**. Filters,
performance and package panels wait until there can be something to show. First run
is per site: the checklist covers the first site the person can access that has a
home page and has never gone live, or the site the work-first dashboard is scoped
to. A site goes live the first time its home page is published and not hidden from
search engines. Core records that per site through
`Capell\Core\Support\FirstRun\SitePublicationMilestones`: when a publication
transition or a save makes the home page public, every five minutes through the
scheduled `capell:sites:record-published` command for a home page that became public
with nothing to announce it (a scheduled time passing or an import), and for existing
sites through the `core.record-published-sites` upgrade step. The date is kept in the
site's own meta (`first_run.published_at`), so it leaves with the site. Unpublishing
the home page later does not bring the first-run layout back.

The dashboard and the sidebar only read. A site whose home page is public counts as
live as soon as it is, before the schedule has recorded the date, and opening the
admin never writes it. Nothing is recorded while a first install is still running.

A site nobody has set up opens guided setup instead of the dashboard, for people who may
edit it. Set `capell-admin.dashboard.guided_setup.redirect` (environment variable
`CAPELL_GUIDED_SETUP_REDIRECT`) to `false` for provisioned sites that should open on the
dashboard. Guided setup keeps its state in the site's meta under `guided_setup`, beside
`first_run.published_at`. The checklist's "Set up your site" task ticks when guided setup
is finished or a site spec has been imported into the site; skipping guided setup does not
tick it. Opening the dashboard sends at most one redirect: restoring a hidden checklist
with `?getting-started` comes first, and guided setup follows on the next visit.

A first install without sample content marks each site it made under
`guided_setup.fresh_install_at` once the install, and every package's own setup, has
finished. The mark records the home page the install left. Guided setup is offered only to a
marked site that nobody has set up, skipped or put live, and whose pages no person has made or
edited; pages that packages seed during the install do not count. A site without the mark, such
as one installed before it existed or a demo install, is never offered setup.

The install's home page stays public as a placeholder until it is edited: any revision a person
records, including a property value, or any save of its translations after the install, by the
inline editor, an importer or anything else, ends it. The page's content is never inspected. Setup creates its pages as private drafts and keeps the spec it built and the pages
it created. Publish works from that stored spec and touches only what nobody has touched since:
the home page while it is still the placeholder, and each created page that is still a private
draft with no person's revision. A page the person edited, published, scheduled, reverted or
deleted is left exactly as it is. Publish records the go-live and then attaches the uploaded
logo; if the logo cannot be attached, the site stays published, the file is kept, and guided
setup offers to add it again. Nothing the person does in the editor ends setup's offer: the
dashboard offers Publish, to people who may publish, until setup's Publish runs or nothing
untouched is left. A site whose pages were created before setup kept its spec cannot be
published by setup; the dashboard settles it once and says to publish its pages from the
Pages list.

The dashboard holds only setup work while no site the person can access is live. Once
any accessible site is live, a second site still being set up gets the checklist above
the normal dashboard, with the site named in its heading, instead of replacing it.

After that, the dashboard shows filters, a brief Needs attention summary and site
performance. `Pulse` metrics precede the `Trends` and `Insights` panels, which sit
side by side on desktop and stack on mobile. Visit panels appear only when the
analytics source has counted a view or search in the selected period. Otherwise the performance section shows one sentence that
matches the source: nothing recorded in this period yet, analytics could not be
loaded, or no analytics provider is configured. Content `Activity` follows the
performance section. The Filament account and information cards are not shown on
the dashboard; signing out stays in the account menu.

Register a compact overview panel with
`CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Trends, YourWidget::class, DashboardEnum::Main)`.
Widgets without an explicit overview region remain available in **Reports →
Dashboard tools**, rather than expanding the home page. Dashboard tools needs the
`View:DashboardToolsPage` permission, which the admin role has by default and
editors do not. **Explore analytics** opens the specialist analytics dashboard
with the current filter context.

### Add a getting-started task

Packages add tasks to the first-run checklist by implementing
`Capell\Admin\Contracts\Dashboard\FirstRunTaskContributor` (experimental) and
tagging the class:

```php
$this->app->tag([ContactFormFirstRunTask::class], FirstRunTaskContributor::TAG);
```

`tasks(FirstRunTaskContextData $context)` receives the actor, the site and its home
page, and returns `FirstRunTaskData` items. Work out `complete` from data the install
already holds so the task ticks itself, and pass a `url` only when the actor may open
it. Contributed tasks appear after the built-in tasks and before **Publish your
site**. A key that is already in use is skipped, and a contributor that throws is
reported and left out, so the checklist always renders. `tasks()` runs on every dashboard render while a site is being
set up, so keep it to a few indexed queries for that site: no remote calls and no
scans across sites.

Each person can hide the checklist for themselves. While it is hidden and a site
they can access has not gone live, the account menu offers **Help: Get your site
ready** to bring it back. That menu check reads only the saved choice and the
recorded go-live dates, so it never builds the checklist on other admin pages.

Needs attention checks up to three pages missing basic publishing requirements in
the actor's accessible site scope. Its clear state is not a full health or readiness
assessment; links lead to the existing specialist views for those checks.

Visibility is evaluated before composition: empty regions are omitted and a lone
lead panel fills the row. Configured Filament widgets retain their properties.
The Reports menu reads the report registry and respects each page's access and
navigation visibility checks; extensions do not need to add a separate menu link.

## Dashboard Buckets

`DashboardEnum` controls where a widget can render:

```php
<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

enum DashboardEnum: string
{
    case Main = 'main';
    case MarketingStudio = 'marketing_studio';
    case Extensions = 'extensions';
    case NotInstalled = 'not_installed';
    case SystemHealth = 'system_health';
}
```

Each bucket maps to an admin surface:

| Dashboard enum                   | Surface                                               |
| -------------------------------- | ----------------------------------------------------- |
| `DashboardEnum::Main`            | Installed admin dashboard at `/admin`.                |
| `DashboardEnum::MarketingStudio` | Marketing widgets available in Dashboard tools.       |
| `DashboardEnum::Extensions`      | Extensions dashboard at `/admin/extensions`.          |
| `DashboardEnum::SystemHealth`    | Reserved for system-health dashboard integrations.    |
| `DashboardEnum::NotInstalled`    | Setup/empty state before Admin has an installed site. |

The main dashboard page is `Capell\Admin\Filament\Pages\CapellDashboard`.

Register against the most specific dashboard. Extension management widgets belong on `DashboardEnum::Extensions`; Marketing dashboard widgets belong on `DashboardEnum::MarketingStudio`.

## Built-In Widgets

The Admin service provider and Filament plugin register the default dashboard Filament widgets. Registration decides which dashboard can use a widget. Settings decide whether a settings-gated widget is visible.

### Main Dashboard

| Widget                            | Default state | Purpose                                                         |
| --------------------------------- | ------------- | --------------------------------------------------------------- |
| `FirstRunChecklistFilamentWidget` | Enabled       | Getting-started checklist while the site is not yet public.     |
| `CapellAccountFilamentWidget`     | Not shown     | Filament account card; kept registered, not placed.             |
| `CapellInfoFilamentWidget`        | Not shown     | Filament version card; kept registered, not placed.             |
| `ListPagesFilamentWidget`         | Enabled       | Recently updated pages filtered by dashboard date range.        |
| `RecentActivityFilamentWidget`    | Enabled       | Recent admin activity when activity exists for the site.        |
| `UpdateAdvisoryFilamentWidget`    | Enabled       | Package/update advisory panel.                                  |
| `MyWorkQueueFilamentWidget`       | Available     | Editor work queue from the configured data provider.            |
| `RecentlyPublishedFilamentWidget` | Available     | Recently published page list from the configured data provider. |
| `PageStatusFilamentWidget`        | Available     | Page status panel.                                              |
| `SiteStatsOverviewFilamentWidget` | Available     | Site stats overview.                                            |

Resource pages can have their own alert widgets, such as page, site, blueprint, language, and theme alerts. Those widgets live on the resource screens rather than the main dashboard.

### Marketing dashboard contributions

| Widget                                         | Purpose                                |
| ---------------------------------------------- | -------------------------------------- |
| `MarketingStudioQuickActionsFilamentWidget`    | Package-contributed marketing actions. |
| `MarketingStudioWorkQueueFilamentWidget`       | Marketing work queue.                  |
| `MarketingStudioLaunchReadinessFilamentWidget` | Launch-readiness status.               |
| `MarketingStudioTimelineFilamentWidget`        | Marketing timeline.                    |
| `MarketingStudioAdvancedFilamentWidget`        | Advanced marketing actions.            |

### Extensions

| Widget                                        | Purpose                                              |
| --------------------------------------------- | ---------------------------------------------------- |
| `ExtensionStatsOverviewFilamentWidget`        | Installed/uninstalled/attention/update/block counts. |
| `ExtensionHealthFilamentWidget`               | Extension health summary.                            |
| `ExtensionDiagnosticsFilamentWidget`          | Extension diagnostics.                               |
| `ExtensionUpdateReadinessFilamentWidget`      | Update readiness checks.                             |
| `ExtensionDependencyGraphFilamentWidget`      | Extension dependency graph.                          |
| `ExtensionRuntimeCompatibilityFilamentWidget` | Runtime compatibility checks.                        |
| `ExtensionActionsFilamentWidget`              | Extension quick actions.                             |
| `RecentlyChangedExtensionsFilamentWidget`     | Recent extension state changes.                      |
| `InstalledExtensionsFilamentWidget`           | Installed extension table.                           |

### Legacy Widget Enum

`FilamentWidgetEnum` is the legacy/core list used by `CapellAdmin::getWidgets()`. Each enum value is a fully-qualified widget class name.

```php
<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

enum FilamentWidgetEnum: string implements HasLabel
{
    case AccountWidget = CapellAccountFilamentWidget::class;
    case FilamentInfoWidget = CapellInfoFilamentWidget::class;
    case ListPagesFilamentWidget = ListPagesFilamentWidget::class;
    case MyWorkQueueFilamentWidget = MyWorkQueueFilamentWidget::class;
    case PageStatusFilamentWidget = PageStatusFilamentWidget::class;
    case RecentlyPublishedFilamentWidget = RecentlyPublishedFilamentWidget::class;
    case SiteStatsOverviewFilamentWidget = SiteStatsOverviewFilamentWidget::class;
    case UpdateAdvisoryFilamentWidget = UpdateAdvisoryFilamentWidget::class;
}
```

Core dashboard pages now use `registerDashboardFilamentWidget()` plus widget `settingsKey()` values for layout settings. Add package-owned widgets through a service provider or admin bridge rather than adding new enum cases.

## API Reference

| Method                                                                               | Use                                                                                                                                                    |
| ------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `registerOverviewStat(...)`                                                          | Registers one small stat inside the Capell overview widget. Stats can share a `settingsKey` so one toggle controls a group.                            |
| `getOverviewStats(bool $onlyEnabled = true)`                                         | Resolves registered overview stats for rendering.                                                                                                      |
| `getOverviewStatKeys()`                                                              | Returns the unique settings keys used by registered overview stats.                                                                                    |
| `registerDashboardFilamentWidget(string $widgetClass, DashboardEnum ...$dashboards)` | Registers a Filament widget class with one or more dashboard buckets.                                                                                  |
| `getDashboardFilamentWidgets(DashboardEnum $dashboard)`                              | Returns registered widget classes for that dashboard, sorted by pinned/default/configured order.                                                       |
| `getWidgets(null\|bool\|Closure $filter = null)`                                     | Returns legacy/core `FilamentWidgetEnum` widgets. Use `null` for all classes, `true` or `false` for enabled/disabled enum cases, or a callable filter. |
| `setEnabledWidgets(array<string\|FilamentWidgetEnum> $widgets)`                      | Legacy helper for replacing the enabled set used by `getWidgets()`. Prefer settings-key based dashboard settings for new package widgets.              |

`registerDashboardFilamentWidget()` only registers availability. Runtime visibility still depends on the widget's `canView()` method and, for settings-aware widgets, `AdminSettings::enabled_widgets[$settingsKey]`.

## Register Overview Stats

Overview stats are best for small counts, percentages, current status values, and links into package resources.

```php
<?php

declare(strict_types=1);

namespace Capell\Blog\Providers;

use Capell\Admin\Facades\CapellAdmin;
use Capell\Blog\Models\Article;
use Illuminate\Support\ServiceProvider;

final class AdminServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        CapellAdmin::registerOverviewStat(
            key: 'blog_overview.articles',
            label: fn (): string => __('capell-blog::dashboard.articles'),
            value: fn (): int => Article::query()->count(),
            group: fn (): string => __('capell-blog::dashboard.group'),
            description: fn (): string => __('capell-blog::dashboard.articles_description'),
            sort: 100,
            defaultEnabled: false,
            settingsKey: 'blog_overview',
            settingsLabel: fn (): string => __('capell-blog::dashboard.blog_overview'),
            settingsDescription: fn (): string => __('capell-blog::dashboard.blog_overview_description'),
        );
    }
}
```

Multiple stats can share the same `settingsKey`. The settings UI then shows one toggle while the overview widget renders every enabled stat in that group.

## Register A Custom Widget

Create a Filament widget. Implement `CapellFilamentWidgetContract` and use `GatedByRoleAndSettings` when the widget should support dashboard settings and Capell role gating.

```php
<?php

declare(strict_types=1);

namespace Vendor\Package\Filament\Widgets;

use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Filament\Widgets\Widget;

final class PackageStatusWidget extends Widget implements CapellFilamentWidgetContract
{
    use GatedByRoleAndSettings;

    /** @var list<string> */
    protected static array $rolesConfigKeys = ['administrator', 'super_admin'];

    protected static string $settingsKey = 'vendor_package.status';

    protected static ?int $sort = 80;

    protected string $view = 'vendor-package::widgets.status';
}
```

Then register the widget in a service provider:

```php
<?php

declare(strict_types=1);

namespace Vendor\Package\Providers;

use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Facades\CapellAdmin;
use Illuminate\Support\ServiceProvider;
use Vendor\Package\Filament\Widgets\PackageStatusWidget;

final class PackageServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        CapellAdmin::registerDashboardFilamentWidget(PackageStatusWidget::class, DashboardEnum::Main);
    }
}
```

For extension-management widgets, use the bridge registrar when the package already has an admin bridge:

```php
$registrar->extensionDashboardFilamentWidget(PackageStatusWidget::class);
```

That registers the widget against `DashboardEnum::Extensions`.

## Settings Metadata

Dashboard settings can infer labels from widget headings, but package docs and admin screens read better when widgets expose explicit metadata.

Use `DashboardSettingsContributor` to provide the label, group, and description for a widget settings key:

```php
<?php

declare(strict_types=1);

namespace Vendor\Package\Admin;

use Capell\Admin\Contracts\DashboardSettingsContributor;
use Capell\Admin\Enums\DashboardWidgetSectionEnum;

final class PackageDashboardSettingsContributor implements DashboardSettingsContributor
{
    public function settingsKeys(): array
    {
        return [
            [
                'key' => 'vendor_package.status',
                'label' => (string) __('vendor-package::dashboard.status_widget'),
                'group' => (string) __('vendor-package::dashboard.group'),
                'description' => (string) __('vendor-package::dashboard.status_widget_description'),
                'section' => DashboardWidgetSectionEnum::Health,
            ],
        ];
    }
}
```

Tag it from the package service provider:

```php
$this->app->tag([PackageDashboardSettingsContributor::class], DashboardSettingsContributor::TAG);
```

Use package-prefixed keys, for example `vendor_package.status`. If two contributors provide the same key, the later-loaded contributor wins.

`section` places the widget under one of the three tabs in dashboard settings: a `Capell\Admin\Enums\DashboardWidgetSectionEnum` case (`Content`, `Health` or `Marketing`). A widget without a contributor entry can declare a static `dashboardSection(): DashboardWidgetSectionEnum` method instead. Anything else lands under Content.

The enum is a stable contract: cases are only ever added, never renamed or removed. A value that is not a case, a plain string included, falls back to Content, so a widget from a package built against a later release still appears.

## Defaults And Sync

Dashboard settings store two arrays on `Capell\Admin\Settings\AdminSettings`:

| Setting           | Purpose                                                                                |
| ----------------- | -------------------------------------------------------------------------------------- |
| `enabled_widgets` | Boolean visibility by widget settings key, such as `list_pages` or `extensions.stats`. |
| `widget_order`    | Sort order by widget settings key.                                                     |

Settings entries are discovered from:

1. Registered dashboard Filament widgets that expose `settingsKey()`.
2. Legacy built-in `FilamentWidgetEnum` values.
3. Overview stat groups registered with `CapellAdmin::registerOverviewStat()`.
4. Contributors tagged with `DashboardSettingsContributor::TAG`.

Dashboard settings are normalised by `SyncDashboardFilamentWidgetSettingsAction`.

- Missing known keys are added to `enabled_widgets`.
- Keys in `AdminSettings::defaultWidgetOrder()` are treated as default-enabled.
- Package widgets that are known but not part of the default order are added as available, not force-enabled.
- Removed keys, such as retired legacy widgets, are cleaned up.
- If every known default was disabled during setup, the action can repair the default layout.

`NormalizeDashboardFilamentWidgetSettingsAction` handles submitted dashboard layout state. It updates only the keys for the dashboard being customised and preserves settings for other dashboards.

The built-in numeric settings (`my_work_queue_limit`, `recently_published_limit`, and friends) are documented on the admin [Customise your dashboard](../../../docs/admin/dashboard-customize.md#widget-limits) page.

Avoid using `setEnabledWidgets()` for new package dashboards. It stores legacy enum/class values for `getWidgets()` and does not express the settings-key layout used by the current dashboard customiser.

## Ordering

Dashboard Filament widget order is resolved in this order:

1. A widget pins itself first only by setting a negative `protected static ?int $sort` in its own class. Filament's default (`$sort` left null, read as -1) does not pin. Dashboard settings lists pinned widgets under "Fixed at the top", where they can be turned off but not moved.
2. Unpinned widgets with a settings key group by section (Content, Health, Marketing).
3. `AdminSettings::widget_order[$settingsKey]` wins when present, then `AdminSettings::defaultWidgetOrder()`.
4. The widget's Filament sort value is used as the default.
5. Class name order breaks ties.

Dashboard settings shows one drag list per section, and the dashboard orders every unpinned widget that has a settings key by section first (Content, then Health, then Marketing), then by its saved order. A widget can move within its section but not ahead of an earlier section; an order saved before sections existed keeps its relative order inside each section.

Use a stable, package-prefixed `settingsKey()` before relying on configured order. Widgets without a settings key can render, but users cannot reliably enable, disable, or reorder them through the dashboard settings UI.

## Request-Scoped Data

If `canView()` and widget hydration need the same expensive data, put that lookup behind `AdminDashboardDataRequestCache` or a package equivalent. Visibility checks run before rendering, so repeating the same queries there can make dashboards feel slow.

## Related Code

| File                                                                                                                                     | Purpose                                  |
| ---------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------- |
| [`../src/Filament/Pages/CapellDashboard.php`](../src/Filament/Pages/CapellDashboard.php)                                                 | Main dashboard page and date filter.     |
| [`../src/Support/CapellAdminManager.php`](../src/Support/CapellAdminManager.php)                                                         | Widget and overview stat registration.   |
| [`../src/Enums/DashboardEnum.php`](../src/Enums/DashboardEnum.php)                                                                       | Dashboard buckets.                       |
| [`../src/Enums/FilamentWidgetEnum.php`](../src/Enums/FilamentWidgetEnum.php)                                                             | Legacy/core built-in widget enum.        |
| [`../src/Settings/AdminSettings.php`](../src/Settings/AdminSettings.php)                                                                 | Stored dashboard settings.               |
| [`../src/Filament/Settings/Schemas/DashboardSettingsSchema.php`](../src/Filament/Settings/Schemas/DashboardSettingsSchema.php)           | Settings UI metadata aggregation.        |
| [`../src/Actions/SyncDashboardFilamentWidgetSettingsAction.php`](../src/Actions/SyncDashboardFilamentWidgetSettingsAction.php)           | Default setting repair/sync.             |
| [`../src/Actions/NormalizeDashboardFilamentWidgetSettingsAction.php`](../src/Actions/NormalizeDashboardFilamentWidgetSettingsAction.php) | Dashboard layout normalisation.          |
| [`../src/Contracts/DashboardSettingsContributor.php`](../src/Contracts/DashboardSettingsContributor.php)                                 | Settings metadata contribution contract. |

## Related guides

- [Admin dashboard Filament widgets](../../../docs/admin/dashboard-widgets.md)
- [Customise your dashboard](../../../docs/admin/dashboard-customize.md)
