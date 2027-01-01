# Admin Extensions

Packages extend the admin through `CapellAdmin`, admin bridges, tagged contracts, settings contributors, and Filament classes.

## Stable Admin zones

Capell exposes deliberately small, typed Admin composition zones. Stable zones
cover Page edit content/actions/header widgets, Page list table columns, the
Extensions dashboard's content before/after the table, header
actions/widgets, table columns/filters, and record actions, and the dashboard's
More actions menu:

```php
use Capell\Admin\Data\AdminZoneContributionData;
use Capell\Admin\Enums\AdminZone;
use Capell\Core\Support\Extensions\ExtensionPosition;
use Filament\Tables\Columns\TextColumn;

$registrar->zone(new AdminZoneContributionData(
    zone: AdminZone::PageListTableColumns,
    key: 'acme.pages.reference-column',
    resolver: static fn (): array => [TextColumn::make('reference')],
    position: ExtensionPosition::after('capell-admin.pages.list.table.columns'),
    permission: 'ViewAny:Page',
    owner: 'acme/example',
    source: AcmeAdminBridge::class,
));
```

The contribution key is scoped to its zone and must be unique. Contributions
are resolved through the shared extension ordering policy, then filtered by
permission and visibility before their typed values are rendered. Existing
`PageTableExtender` implementations remain compatible, but their columns are
appended after this stable pipeline and cannot participate in stable-key
ordering.

### Dashboard More actions menu

`AdminZone::DashboardMoreActions` (`admin.dashboard.more.actions`) adds actions to
the **More actions** menu in the dashboard header, below Edit dashboard and the
reports. Return `Action` or `ActionGroup` values; everything contributed shows
as one divided section of the menu. Review upgrades stays a header button and
is not part of the zone. The zone resolves on the installed dashboard and the
dashboard pages that extend it (the analytics and specialist tools views); the
context's `surface` is the page class and `subject` is the page, so keep an
action to the main dashboard with a visibility check:

```php
use Capell\Admin\Data\AdminZoneContextData;
use Capell\Admin\Data\AdminZoneContributionData;
use Capell\Admin\Enums\AdminZone;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Filament\Actions\Action;

$registrar->zone(new AdminZoneContributionData(
    zone: AdminZone::DashboardMoreActions,
    key: 'acme.dashboard.replay-tour',
    resolver: static fn (): array => [
        Action::make('acmeReplayTour')
            ->label('Replay the tour')
            ->alpineClickHandler("Livewire.dispatch('acme::replay-tour')"),
    ],
    visibility: static fn (AdminZoneContextData $context): bool => $context->surface === CapellDashboard::class,
    owner: 'acme/example',
    source: AcmeAdminBridge::class,
));
```

The legacy `PageEditExtender` and `ExtensionsPageExtender` contracts remain
compatible as explicit post-zone fallback paths. New package code should
prefer `AdminZoneContributionData` so actions, widgets, filters, and table
values can declare relative positions, permissions, and visibility. Zones only
exist where the current screen has a corresponding Filament seam; sidebar
locations remain outside this vocabulary rather than being silently implied.

## Admin Bridges

Use an admin bridge when a package contributes more than one admin concern. The bridge keeps package wiring in one class and lets Capell boot the package's admin surface once.

```php
use Capell\Admin\Data\Bridges\AdminBridgeContextData;
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Support\Bridges\AbstractAdminBridge;
use Capell\Admin\Support\Bridges\AdminBridgeRegistrar;

final class ExampleAdminBridge extends AbstractAdminBridge
{
    public function register(AdminBridgeRegistrar $registrar, AdminBridgeContextData $context): void
    {
        $registrar->resource(ExampleResource::class, group: 'content', name: 'examples');
        $registrar->page(ExampleReportPage::class);
        $registrar->filamentDashboardWidget(ExampleHealthWidget::class, DashboardEnum::SystemHealth);
        $registrar->settingsClass('example', ExampleSettings::class);
        $registrar->settingsSchema('example', ExampleSettingsSchema::class);
    }
}
```

Register the bridge in the `boot()` method of the package admin provider, not in `register()`:

```php
CapellAdmin::registerAdminBridge('capell-app/example', ExampleAdminBridge::class);
CapellAdmin::bootAdminBridges('capell-app/example');
```

For one small contribution, direct `CapellAdmin::contributeToAdminSurface(...)` calls are still acceptable. Prefer a bridge when the package adds a resource plus settings, widgets, extenders, or user menu actions.

## Pages

Register package pages through an admin bridge or directly with `AdminSurfaceContributionData::page(...)`:

```php
use Capell\Admin\Data\AdminSurfaceContributionData;

CapellAdmin::contributeToAdminSurface(
    AdminSurfaceContributionData::page(ExampleReportPage::class),
);
```

The page class should provide translated navigation labels:

```php
public static function getNavigationLabel(): string
{
    return __('capell-example::navigation.example_report');
}
```

If the page is the package's main settings or control page, register it as the extension page:

```php
CapellAdmin::registerExtensionPage('capell-app/example', ExampleSettingsPage::class);
```

This registers the Filament page and lists the package on the Extensions management page with a direct **Edit** action. Extension pages do not keep their own direct sidebar item; Capell automatically adds accessible registered extension pages to the grouped Filament sub-navigation on the Extensions page.

## Resources

Register resources when the package owns a model:

```php
use Capell\Admin\Data\AdminSurfaceContributionData;

CapellAdmin::contributeToAdminSurface(
    AdminSurfaceContributionData::resource(ExampleResource::class, group: 'content', name: 'examples'),
);
```

The `group` and `name` pair is the lookup slot other package code can use through `CapellAdmin::getResource($group, $name)`. Use a stable name instead of relying on class names when a package wants to replace or extend a known resource slot.

## Asking before unsaved changes are lost

Capell asks before somebody leaves an edit, create or settings screen with unsaved changes, on every screen whose class is in the `Capell\` namespace, also in an application's own panel. A screen in your own namespace is not covered: it follows the panel's `->unsavedChangesAlerts()` setting. To ask whatever the panel says, add this to each edit and create page:

```php
protected ?bool $hasUnsavedDataChangesAlert = true;
```

A custom page with a form also needs Filament's `HasUnsavedDataChangesAlert` trait. Override `hasUnsavedDataChangesAlert()` to return `true`, keep the form's state in `$data`, and call `$this->rememberData()` after you save.

## Keeping what somebody types

What somebody types in the page editor, on a new page, and on every screen that extends `EditPage` or `CreatePage`, is kept as their private draft. It is offered when they come back. Any other edit or create page gets the same with one line:

```php
use Capell\Admin\Filament\Concerns\KeepsTypedWork;

final class EditSection extends EditRecord
{
    use KeepsTypedWork;
}
```

- A few seconds after the last change, and when the tab is hidden or closed, the form is kept for this person alone. The record, its versions and what visitors see do not change.
- When somebody else has saved the record since, the offer says so, and saving continued work asks first. A screen with `SavesAllOrNothing` or `KeepsNewerSaves` asks when a field that both changed would be replaced. Every other screen asks before its save, and an action that stores the form in another way calls `$this->askBeforeReplacingNewerSave('thatMethod')` inside what catches a `Halt`.
- Saving the screen clears it. An action that stores the form in another way calls `$this->forgetTypedWork()` afterwards.
- Only somebody who may still edit the record can read or continue it. Passwords, and fields whose name ends in `password`, `secret`, `token` or `api_key`, are never kept.
- The browser sends at most 64 KB while a tab closes. On a longer form of your own, the words of the last three seconds can be lost; the page editor leaves a copy in the browser for that.
- A form above 2 MB is not kept, and the screen says so. Work nobody came back for is cleared after 90 days.

## Dashboard Widgets

Use dashboard slots rather than hardcoded admin registration:

```php
CapellAdmin::registerDashboardFilamentWidget(ExampleHealthWidget::class, DashboardEnum::SystemHealth);
```

Widgets should implement `Capell\Admin\Contracts\CapellFilamentWidgetContract` when they participate in Capell dashboard settings.

People add package widgets to their dashboard themselves, with two exceptions.

A panel that should stand there from the start is registered with `CapellAdmin::registerDefaultDashboardPanel(ExampleSpeedWidget::class)`. It appears for everyone whose `canView()` is true. A dashboard somebody has arranged keeps what they chose, and they can add the panel in **Edit dashboard**.

The other is a Getting started list: register it with `CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Setup, …, DashboardEnum::Main)` and give the class a negative `$sort`. It then stands first on the dashboard of everyone whose `canView()` is true, unless they took it off in **Edit dashboard**, so return `false` once the person has done or hidden its steps, or can do none of them. While a site is being set up, Capell's own list takes that place.

## User Menu Items

Use the user menu registry for admin-only package shortcuts and attention counts:

```php
CapellAdmin::registerUserMenuItem(
    key: 'capell-example.notes',
    label: fn (): string => __('capell-example::user-menu.notes'),
    url: fn (): string => route('filament.admin.pages.example-notes'),
    badge: fn (): int => ExampleNote::query()->unread()->count(),
    sort: 40,
);
```

See [User Menu Registry](../../packages/admin/docs/user-menu-registry.md) for the full API, badge rules, and translated package examples.

## Replacing a Page's View

A host application can render its own Blade view in place of a Capell or package page's view. The page keeps its authorisation, record loading, actions and saving:

```php
CapellAdmin::replacePageView(ViewShopOrder::class, 'admin.orders.show');
```

See [Replacing a page's view](../../packages/admin/docs/resource-page-views.md) for the rules.

## Welcome Tour Steps

Packages can add onboarding steps to the Capell admin welcome tour:

```php
CapellAdmin::registerWelcomeTourStep(
    key: 'capell-example.feature',
    title: __('capell-example::welcome.feature_title'),
    description: __('capell-example::welcome.feature_description'),
    element: '.capell-example-feature',
    sort: 80,
);
```

Use stable admin-only selectors for `element`. Omit `element` for a modal step. The tour is shown on the admin dashboard and can be enabled or disabled per user from the user form.

## Dashboard Settings

Packages that add widgets should register them through `registerDashboardFilamentWidget()` and make sure Admin settings can expose their toggles. Small counters that belong inside the Capell overview widget should use `registerOverviewStat()` instead of a standalone widget.

For package settings screens, use `SettingsSchemaRegistry` directly or the bridge registrar helpers:

```php
$registrar->settingsClass('example', ExampleSettings::class);
$registrar->settingsSchema('example', ExampleSettingsSchema::class);
$registrar->settingsMetadata(new SettingsGroupMetadata(
    group: 'example',
    label: 'capell-example::settings.label',
));
```

Settings pages can extend `AbstractPackageSettingsPage` and use `SettingsGroupMetadata` for their page label, icon, and sort.

## Form And Table Extenders

Use tagged extenders when adding fields or actions to core resources:

```php
$this->app->tag([ExamplePageSchemaExtender::class], PageSchemaExtender::TAG);
```

Common tags:

| Need                                                            | Tag or registry                       |
| --------------------------------------------------------------- | ------------------------------------- |
| Page form fields, tabs, sidebar components, relation managers   | `PageSchemaExtender::TAG`             |
| Site form fields, tabs, create wizard fields, relation managers | `SiteSchemaExtender::TAG`             |
| Layout tabs and relation managers                               | `LayoutSchemaExtender::TAG`           |
| User fields, lifecycle, relation managers, and table additions  | `UserResourceBridge::TAG`             |
| Page table columns, filters, bulk actions, query changes        | `PageTableExtender::TAG`              |
| Page header actions                                             | `PageHeaderActionExtender::TAG`       |
| An editor of its own for a page                                 | `PageEditorProvider::TAG`             |
| Site header actions                                             | `SiteHeaderActionExtender::TAG`       |
| Site table row actions                                          | `SiteRecordActionExtender::TAG`       |
| Header actions on arbitrary resource pages                      | `ResourceHeaderActionExtender::TAG`   |
| Page title/slug field actions or after-label schema             | `PageTitleWithSlugInputExtender::TAG` |
| Page edit form actions or header widgets                        | `PageEditExtender::TAG`               |
| Page/site export modal fields and options                       | `PageExportExtender::TAG`             |
| Publish panel sections                                          | `PublishPanelExtender::TAG`           |
| Media edit header actions                                       | `MediaEditActionExtender::TAG`        |
| Extensions page status content                                  | `ExtensionsPageExtender::TAG`         |
| Filament panel configuration                                    | `AdminPanelExtender::TAG`             |
| Admin header tools                                              | `AdminToolItem::TAG`                  |
| Admin header Tools entry                                        | `HeaderMenuItem::TAG`                 |
| Content under the title of any edit page                        | `EditRecordHeadingExtender::TAG`      |

An editor that can hold a page's words itself implements `PageWordsEditor`, which extends `PageEditorProvider`. The page form of such a page says where the words are, and keeps its empty text boxes closed. It also says so when `urlFor()` returns no address for the page, but without the button, and an editor that stands in the page form itself leaves the button out with an empty `buttonLabel()`; a page whose form offers its title and content only keeps its text boxes as they are. Every click on a page opens the page form, whatever holds its words: use `GetEditPageResourceUrlAction` for a link of your own. The Pages list shows a **Visual editor** button beside **Edit** for a page that has an editor of its own; `ResolvePageEditorProviderAction::editorUrl()` gives that address, or null.

Prefer extenders over modifying admin resources directly.

An `EditRecordHeadingExtender` replaces the heading on Capell's own edit pages (pages, sites, layouts). To reach every other edit page in the panel too, including an application's own resources, implement `EditRecordAfterHeadingExtender`: Capell renders what `afterHeading()` returns directly under the page title, without changes to the resource. Pages that already build their heading through Capell call `heading()` instead, so the content never shows twice. Set `capell-admin.edit_record_heading.every_edit_page` to `false` to limit heading extensions to Capell's own pages.

Use the abstract schema extenders when possible:

- `AbstractPageSchemaExtender`
- `AbstractSiteSchemaExtender`
- `AbstractUserResourceBridge`

They provide no-op defaults so a package only overrides the hooks it needs. See [Schema Hooks](../../packages/admin/docs/schemas/hooks.md) for method signatures, hook enums, and resolver debugging.

## Configurators

Configurators shape an existing Capell editing surface: blueprints, pages, sites, languages, layouts, and themes. A configurator implements `Capell\Admin\Contracts\ConfiguratorInterface` with a stable `getKey()`, a `getSort()` order, and a `configure()` method that returns a Filament `Schema`.

Register configurators from an admin bridge:

```php
use Capell\Admin\Enums\ConfiguratorTypeEnum;

$registrar->configurator(
    ExampleSiteConfigurator::class,
    group: ConfiguratorTypeEnum::Site->value,
    name: ExampleSiteConfigurator::getKey(),
);
```

Keep configurators thin: assemble Filament components there, put domain work in Actions, and keep visible text in translations. Wrap normal fields in contained `Section` components, the same presentation rule as settings schemas. Use package settings schemas for package-level configuration; use configurators only to extend an existing editing surface.

## Page Table Status

The main Pages table renders one core publish/workflow status column. Admin owns the column layout; packages that provide workflow semantics should replace the resolver instead of adding a competing status column.

Bind `Capell\Admin\Contracts\Pages\PageTableStatusResolver` from the package admin provider:

```php
use Capell\Admin\Contracts\Pages\PageTableStatusResolver;
use Capell\Admin\Data\Pages\PageTableStatusData;
use Capell\Core\Models\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

$this->app->singleton(PageTableStatusResolver::class, ExampleWorkflowPageStatusResolver::class);

final class ExampleWorkflowPageStatusResolver implements PageTableStatusResolver
{
    /**
     * @param  Builder<Page>  $query
     * @return Builder<Page>
     */
    public function modifyQuery(Builder $query): Builder
    {
        return $query->with('latestWorkflowStep');
    }

    public function resolve(Page $page): PageTableStatusData
    {
        return new PageTableStatusData(
            label: __('capell-example::workflow.awaiting_review'),
            shortLabel: __('capell-example::workflow.review_short'),
            tooltip: __('capell-example::workflow.awaiting_review_tooltip'),
            color: 'info',
            icon: Heroicon::OutlinedClipboardDocumentCheck,
        );
    }
}
```

Core falls back to publish-date states: deleted, expired, scheduled, and published. Approval, draft, rollback, and workspace states belong in workflow packages through this resolver.

## Extensions Dashboard

`/admin/extensions` is the Extensions dashboard. Keep package management pages in the Filament left sub-navigation by registering them with `CapellAdmin::registerExtensionPage($packageName, PageClass::class)`.

Use dashboard Filament widgets for operational package status, health checks, shortcuts, and marketplace-style actions that belong on the overview. Register widgets against the Extensions dashboard scope:

```php
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Facades\CapellAdmin;

CapellAdmin::registerDashboardFilamentWidget(
    ExampleExtensionHealthFilamentWidget::class,
    DashboardEnum::Extensions,
);
```

Admin bridges can use the convenience method:

```php
$registrar->extensionDashboardFilamentWidget(ExampleExtensionHealthFilamentWidget::class);
```

Every extension dashboard Filament widget must use a globally unique `settingsKey()`, preferably package-prefixed, so dashboard customisation can enable, disable, reorder, and resize it without colliding with core widgets.

Extension dashboard Filament widgets may implement `Capell\Admin\Contracts\Extensions\ExtensionDashboardFilamentWidgetContract` when they want to expose their package-author metadata explicitly. The contract defines the widget settings key, label, description, default span, default order, dashboard scope, and `canView()` gate. Existing `CapellFilamentWidgetContract` widgets remain supported; the contract is for packages that want their dashboard contribution to be self-describing.

Packages can also contribute operation data without coupling to the Filament UI. Register providers from an admin bridge:

```php
$registrar->extensionHealthProvider(ExampleHealthProvider::class);
$registrar->extensionRuntimeCheckProvider(ExampleRuntimeProvider::class);
$registrar->extensionQuickActionProvider(ExampleQuickActionProvider::class);
$registrar->extensionUpdateMetadataProvider(ExampleUpdateProvider::class);
$registrar->extensionDependencyProvider(ExampleDependencyProvider::class);
```

Provider contracts live in `Capell\Admin\Contracts\Extensions`:

| Contract                          | Use                                                                                                  |
| --------------------------------- | ---------------------------------------------------------------------------------------------------- |
| `ExtensionHealthProvider`         | Adds package health alerts to the diagnostics surface.                                               |
| `ExtensionRuntimeCheckProvider`   | Adds runtime compatibility checks such as queues, cache stores, services, or package-specific gates. |
| `ExtensionQuickActionProvider`    | Adds safe package-level operational shortcuts. Keep destructive work permission-gated.               |
| `ExtensionUpdateMetadataProvider` | Supplies update readiness states when metadata comes from a package or marketplace integration.      |
| `ExtensionDependencyProvider`     | Adds uninstall, disable, or update blockers beyond Capell core package protection.                   |

Core catches health provider failures and records a warning diagnostic for the affected package instead of breaking the dashboard. Marketplace integration remains optional; core widgets work from local manifests, installed package data, extension records, runtime gates, and health alerts.

## Extensions Page Actions

Use `Capell\Admin\Support\Extensions\ExtensionsPageActionRegistry` when a package needs to add a command to the Extensions page.

Register header actions for package-level work such as installing example content, syncing metadata, or opening a setup flow. Register table actions only when the action belongs to a specific extension row.

The Extensions page already provides core row actions such as documentation and uninstall where available, so packages should not duplicate those actions.

See [Build an extension end to end](build-extension-end-to-end.md) for the full package authoring flow and code examples.

## Extensions Page Contributions

Optional packages should extend the core Extensions page instead of registering a competing package manager page.

Use `ExtensionsPageActionRegistry` for header actions that open modal workflows:

```php
resolve(ExtensionsPageActionRegistry::class)->registerHeaderAction(
    fn (ExtensionsPage $page): Action => Action::make('examplePackageAction')
        ->label(__('capell-example::actions.example'))
        ->modalContent(view('capell-example::filament.extensions.example-modal')),
);
```

Gate package-management work with `->authorize(fn (): bool => ExtensionsPage::canManageExtensions())`.

Use `registerTableAction()` when the action belongs to one extension row. Table action callbacks receive the row as an array:

```php
resolve(ExtensionsPageActionRegistry::class)->registerTableAction(
    fn (ExtensionsPage $page): Action => Action::make('checkExtensionHealth')
        ->label(__('capell-example::actions.check_health'))
        ->action(fn (array $record): mixed => CheckExtensionHealthAction::run($record['name'])),
);
```

Use `ExtensionsPageExtender::TAG` for status alerts or explanatory blocks shown in the Extensions dashboard actions area. Keep package-specific business logic inside the package contributor. New operational surfaces should prefer an Extensions dashboard Filament widget.

Marketplace connection UI should stay action-oriented:

- When the site is not connected, show the connection state and the **Connect Capell account** action.
- When the site is connected, do not render a success alert above the table. Show **Open Marketplace** as the primary header action.
- **Open Marketplace** opens the marketplace browser in a Filament modal from `/admin/extensions`, keeping installed extensions and marketplace browsing in one workflow.
- Do not use a large success alert for the connected state. The account link is a means to access Marketplace, not the destination.
- Marketplace catalogue API calls must request JSON and use a sort value the Capell app API supports. The safe default is `recommended`; Capell app also accepts the browser sort values `featured_latest`, `latest`, `price_low`, `price_high`, and `name`.

## Navigation

The sidebar shows four groups, in this order: the Dashboard (ungrouped, at
the top), then Website, Design, Grow and Settings. Developers and super admins
also get a fifth, collapsed Developer group after them. Packages still choose from
the cases of `Capell\Admin\Enums\NavigationGroupEnum`; each case is folded into
one of the four groups when the sidebar is built. Packages choose a case; they
cannot add a group. If a package needs an area that none of the cases fits,
propose a new case in a pull request to Core.

| Case you choose                    | Shown in  | What belongs there                                                                                                      |
| ---------------------------------- | --------- | ----------------------------------------------------------------------------------------------------------------------- |
| `Website`                          | Website   | What an editor uses in a normal week: pages, media, menus and lists of things people write, such as articles and events |
| `Design`                           | Design    | Sections, layouts, themes, block templates and blueprints                                                               |
| `Marketing`, `Business`, `Reports` | Grow      | Forms, contacts, newsletters, campaigns, SEO, bookings, payments, shops, reports                                        |
| `Users`, `Settings`                | Settings  | Settings, Sites, Users, Extensions and Site health; every other screen is listed on the Settings screen                 |
| `Developer`                        | Developer | Webhook and mail logs, deployments, demo content and developer reference tools                                          |

The Settings group's case is `NavigationGroupEnum::Settings` (key `settings`),
and the Grow group's is `NavigationGroupEnum::Marketing` (key `marketing`), so
packages written for earlier releases keep working.

Choose the case by who uses the screen. A site owner with no developer must be
able to run their site from Settings: settings, sites, languages, health and
extensions. Items in the `Developer` case show only to the super admin or someone
with "Show developer tools" switched on, in their own group, so they never crowd
Settings; they hold logs and integration plumbing that only someone debugging
needs. Every item still checks its own permission, so a role without a screen's
permission never sees it.

### A site's own groups

A site, or a package from outside Capell, can name a group of its own. Return the name people should
read, or an enum case whose `getLabel()` gives it:

```php
#[Override]
public static function getNavigationGroup(): string|UnitEnum|null
{
    return __('Boat hire');
}
```

The group is shown under that name after Capell's groups, and is closed until somebody opens it or
one of its screens. Inside it, `$navigationSort` sets the order, as in any Filament panel, and the
group with the lowest number comes first. The role editor lists the group's resources under the same name. Its links never
count towards the limits of Website and Settings.

A blank name, or a translation key without its text, makes no group: the item is shown under Settings.

Return the case from a resource or page's `getNavigationGroup()`:

```php
use Capell\Admin\Enums\NavigationGroupEnum;
use Override;
use UnitEnum;

#[Override]
public static function getNavigationGroup(): string|UnitEnum|null
{
    return NavigationGroupEnum::Business;
}
```

Settings metadata lives in Core, which cannot import Admin, so
`SettingsGroupMetadata::$navigationGroup` takes the case value as a string, for
example `navigationGroup: 'marketing'`.

Within a group, core items keep a fixed order and package items follow in
alphabetical order of their labels, so `$navigationSort` does not move a package
item between core items. Groups with no item the person can open are hidden.
Group assignment does not grant access: keep resource policies and page
permissions in place.

### The Settings screen lists the rest

Website and Settings stay short, so that people find their everyday work. One class,
`Capell\Admin\Support\Navigation\SettingsScreens`, holds the rule:

- Website shows at most six links (`capell-admin.navigation.max_website_items`). Capell's own
  screens come first, then those of other packages, in the order of the sidebar.
- Settings shows five: Settings, Sites, Users, Extensions and Site health.
- Every other screen of those two groups is listed on the Settings screen, under one of six
  headings: Content, Web addresses, Languages, Extensions, People and Running the site.

Nothing is lost when a screen moves there. Its address and permission stay the same, the admin
search finds it, and Settings is the marked link in the sidebar while it is open. A person
who may not open Settings gets a Settings link to the same list, holding only the screens they
may open. It needs no permission, and is not shown to somebody with nothing on it.

A package screen needs no change. If it chooses `Website` and six links are already there, it is listed
under Content. To choose the heading and say what the screen is for, add a static method to the resource,
page or cluster:

```php
/** @return array{section: string, about: string, words: string} */
public static function settingsScreen(): array
{
    return [
        // content, web_addresses, languages, extensions, people or running_the_site
        'section' => 'web_addresses',
        // One line, shown under the name on the Settings screen and in the search.
        'about' => __('example::admin.short_links_about'),
        // Optional: other words to find it by, such as an earlier name. Not shown.
        'words' => 'vanity urls',
    ];
}
```

A screen with this method is always listed on the Settings screen and never takes one of the six places, so
leave it out of a screen that editors use every week. It is a plain method, not an interface: earlier
releases of Capell ignore it and show the screen in its group as before.

A site's own screens stay where its developer put them and do not count towards the six: a resource or
page whose class is in the application, or a link added with `navigationItems()`. A panel with its own
`navigation()` menu, and a panel that embeds Capell, are not changed.

### Limits

Core Capell keeps to at most 9 groups and 10 top-level items in each group,
and every group holds at least 2 items. The limits live in
`capell-admin.navigation` and are enforced by tests against the core sidebar.
A site with many packages installed can go over the item limit; every item still
shows in its group.

To keep a group short:

- A package with more than 3 screens registers one sidebar item, a Filament
  cluster, and shows its other screens as the cluster's sub-navigation.
- Package settings pages built on `AbstractPackageSettingsPage` do not appear in
  the sidebar. They appear as cards on the Settings page, under the same group
  headings. Override `getHubDescription()` and `isConfigured()` to fill the card.
- A package that supersedes a core screen replaces it rather than adding a
  second item:

```php
CapellAdmin::replaceNavigationItem(
    replacedKey: \Capell\Admin\Filament\Resources\Redirects\RedirectResource::class,
    replacementKey: \Capell\Example\Filament\Pages\ExampleRedirectsPage::class,
);
```

The replacement takes the replaced item's place in the sidebar or on the Settings screen, also when the
package registered it with `registerExtensionPage()`.

### Labels

Name a group or item after the thing the person manages, in plain words: Users,
not People; Reports, not Insights. Do not use category words such as Content,
Growth, Publishing, Operations, Integrations, Settings or Tools as group names. The
navigation tests reject these labels.

### Admin search

The admin search lists every screen in the sidebar and on the Settings screen that the person may open, by
its navigation label. A package screen needs nothing extra. It is left out for
anyone who fails its `canAccess()` check, and whenever the package keeps it out
of the menu. Search never calls `getNavigationBadge()`, so a badge that runs a
query does not slow it down. Screens inside a cluster are found through the
cluster's own item.

### Moving from the old groups

Earlier releases let packages return any translated group label and register
their own groups. Capell's packages choose a `NavigationGroupEnum` case instead:
one that still returns an old key or label is shown under Settings and logged.
A package from outside Capell can return a case, or [name its own group](#a-sites-own-groups). `CapellAdmin::registerNavigationGroup()` no
longer adds a group.

## Permissions

A package declares the permissions it adds in the `permissions` list of `capell.json`. Name each one `Verb:Subject` in PascalCase, such as `View:ExtensionCookbook` or `Manage:ExtensionCookbook`.

```json
{
    "permissions": ["View:ExtensionCookbook", "Manage:ExtensionCookbook"]
}
```

When the package is installed or enabled, Capell creates each declared permission for the `web` guard and grants it to the super admin role. No other role receives it: an administrator assigns it to roles from the Roles screen. Running install or enable again changes nothing, and a grant an administrator already made stays.

Wire the permission into a policy so the admin screens honour it. The policy method checks the same string, for example `$user->can('View:ExtensionCookbook')`. A manifest permission with no policy check grants nothing by itself, and `capell:extension-audit` reports a contribution that names a permission the manifest does not declare.

Uninstalling a package leaves its permissions and role grants in place, so assignments survive a reinstall and audit history stays readable. Delete the permissions from the Roles screen when you retire them for good.

## Debugging Admin Extensions

If an admin contribution is missing, start with [Extension Troubleshooting](extension-troubleshooting.md). The common fixes are:

- confirm the package admin provider is loaded;
- confirm the bridge was registered and booted for the package name;
- run `php artisan capell:admin-clear-cache`;
- run `php artisan capell:admin-cache-configurators` for configurators and schema extenders;
- run `php artisan capell:admin-cache-widgets` for widgets;
- re-run `php artisan capell:admin-install` when permissions or policies changed.

## Command palette

Extensions register commands at boot with `CapellAdmin::registerCommand()` and `PaletteCommandData`. The registry lives for the worker's lifetime: do not register commands per request or capture the current user in a callback. An optional `visible` closure receives the current authenticated panel actor and runs inside the page's site permission scope on every access computation. Without it, the destination must resolve to an accessible registered Filament page or resource; unresolved destinations and actions are hidden. Extensions must also authorise the destination itself.

```php
use Capell\Admin\Data\PaletteCommandData;
use Capell\Admin\Facades\CapellAdmin;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

CapellAdmin::registerCommand(new PaletteCommandData(
    id: 'acme.reports',
    label: __('acme::reports.command'),
    url: '/admin/reports',
    visible: static fn (Authenticatable $actor): bool => Gate::forUser($actor)->allows('viewReports'),
));
```

Visibility callbacks stay on the server, are excluded from transformed/JSON data, and must never be queued or serialised. Register the callback itself at boot; resolve actor-specific decisions when it runs.

Core command IDs are reserved: `capell.pages`, `capell.sites`, `capell.themes`, `capell.publishing-studio`, `capell.settings` and `capell.extensions`. Extension commands using one of these IDs are ignored with a debug log, including when that core destination is inaccessible or absent from the panel.

Navigation shortcuts in `capell-admin.shortcuts` resolve core targets (with or without the `capell.` prefix) against accessible **core commands only**. An extension ID or URL matching a core destination cannot restore its shortcut. Themes resolves through the `Theme` admin resource group; Publishing Studio resolves through the optional `Workspace` group. Both must be registered on the current panel and pass `canAccess()`.

Extension navigation shortcuts require an exact registered extension command ID, an explicit `visible` callback that allows the actor, and a command URL. URL-path matching and automatic ID prefixes are not supported for extension commands. The shortcut receives that command's resolved URL; commands without a URL cannot enable navigation shortcuts. Hidden extension commands and their shortcut labels/URLs are omitted from render data.

The body-start palette tools view computes commands and shortcuts once and passes the render data to both the keyboard handler and the palette. Search filters the rendered list locally after a 250 ms debounce, without server requests or additional permission queries. Livewire actions recompute access using the original page's recorded site context. Access results are never stored across renders or in Livewire's public state; the request-scoped route context stores no grants and survives permission cache resets. Keyboard listeners are removed when the component is destroyed or Livewire navigation begins.
