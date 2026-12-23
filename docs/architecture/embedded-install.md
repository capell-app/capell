# Embedded Install: Access Without User Model Traits

An embedded install adds Capell's screens to a Filament panel the host application already runs. The host keeps its own User model, its own roles and permission tables, its brand, sign-in and dashboard. This note fixes the contracts that the embedded install is built to, so that the access service, the role store, the panel plugin, the installer option and the fixture app agree.

Status on `main` when this note was written:

| Part | What it covers | State |
| --- | --- | --- |
| Access service | Every Capell role or permission check goes through `UserAccess` | Merged (#1674) |
| Embedded role store | Capell's role templates in `capell_role_assignments`, one `Gate::before` hook | Merged (#1680) |
| Embedded panel plugin | `CapellAdminPlugin::make()->embedded()` | Merged (#1681) |
| Installer option | `capell:install --panel=<id>` | Built; the first version is described under "What the first version of the option does" |
| Fixture host app | CI install into a customised host | Testbench fixture only (`packages/admin/tests/Feature/Install/EmbeddedPanelInstallTest.php`), SQLite; the MySQL run is not started |

The first three parts were built before this note was written. The sections below describe what they do, record where the build differs from the plan, and set the contract for the installer option and the fixture app.

## Why the full install cannot go into an existing panel

The full install changes files and tables that a production application owns:

- `packages/core/src/Support/Install/Patches/UserModelPatch.php` rewrites `app/Models/User.php`. It adds the `FilamentUser` interface, four admin traits (`HasImpersonation`, `HasPanelShield`, Spatie's `HasRoles`, Capell's `HasSitePermissions`), Capell's `LogsActivity` trait and a `getActivitylogOptions()` method. Its `probe()` returns `Customised` when the file is not a single `App\Models\User` declaration (more than one type or namespace, a function, other statements), when the class is abstract or readonly or does not directly extend `Illuminate\Foundation\Auth\User`, when it has imports that could clash, when `hasPortableUserShape()` finds any trait, interface, method or property beyond the skeleton's (or trait adaptations), or when it holds any existing activity-logging reference, and the patch then reports the User model as customised. A production User model is the file most likely to be customised.
- `packages/core/database/migrations/2026_05_10_190832_19_add_team_id_to_permission_tables.php` turns Spatie's tables into site-scoped tables. It checks each of `roles`, `model_has_roles` and `model_has_permissions` separately with `TableName::externalExistsAndIsOwned(..., 'create_permission_tables')`, which is true when the table exists and Spatie's create migration is recorded (true on any ordinary Spatie host) and throws when the table exists without that record. For each table that passes, it adds a nullable team column, drops the `roles` unique index on `(name, guard_name)` and replaces it with `(team, name, guard_name)`, and replaces the primary keys of both pivot tables with team-scoped unique indexes. Every `hasRole()` check in the host would then depend on the active team id. The table names come from the one global `permission.table_names` config, so they cannot point Capell at different tables without moving the host's too.
- `CapellAdminPlugin` in its standalone form renames the panel, replaces its logo, adds sign-in routes and middleware, sets a default sort on every table in the panel and rebinds Filament's navigation manager (table below).

The embedded install answers each of these with a different rule: no edit to the User model, no change to the host's permission tables, and no change to panel behaviour outside Capell's own screens, including the host's export and import download routes, which are served as Filament serves them unless the download was started in a Capell panel (gap 9).

## Access contract

Capell code asks `Capell\Core\Contracts\Permissions\UserAccess` about a user and never calls a role or permission method on the User model. A host model without Capell's or Spatie's traits then answers "no" instead of failing with an undefined method error.

The interface (`packages/core/src/Contracts/Permissions/UserAccess.php`):

| Method | Answers |
| --- | --- |
| `managesRoles(?Authenticatable)` | Whether the user model can hold roles at all |
| `isGlobalAdministrator(?Authenticatable)` | Holds the installation-wide super-admin role |
| `holdsAnyRole(?Authenticatable, string\|array\|Role)` | Holds one of the roles in the active permission scope |
| `roleNames(?Authenticatable)` | Role names held in the active scope |
| `managesPermissions(?Authenticatable)` | Whether the user model can hold permissions at all |
| `permissionNames(?Authenticatable)` | Permission names held in the active scope, or null when the model cannot hold any |
| `hasPermission(?Authenticatable, string, ?string $guard)` | Holds the permission in the active scope; an unknown permission is not held |
| `assignedSiteIds(?Authenticatable, bool $acrossAllSites)` | Sites where the user holds a role |
| `assign`, `assignGlobally`, `assignOnSite` | Gives a role in the active scope, on every site, or on one site |

Two implementations exist. `CapellServiceProvider` binds one with `bindIf`, so an application can replace it. A replacement may also implement `Capell\Core\Contracts\Permissions\ListsSiteRoles`, so the Users list can name the role that stops an edit; without it, the list says only that the account cannot be changed:

- `TraitUserAccess` (standalone, the default) delegates to the methods that `HasSitePermissions` and Spatie's `HasRoles` add to the model, guarded by `method_exists`. A standalone install behaves as it did before the service existed.
- `EmbeddedUserAccess` (when `capell.install.mode` is `embedded`) answers from `capell_role_assignments` only. It never reads the host's roles, permissions or traits.

The mode comes from `capell.install.mode`, set by `CAPELL_PANEL_MODE`. `InstallMode::current()` throws on any value other than `standalone`, `embedded` or empty, because a mistyped value read as standalone would run the migrations and syncs that change the host's permission tables.

Site scope is not a parameter on the service. Both implementations read the active site from `PermissionTeamContext`, which the admin's `SetSitePermissionScope` middleware sets on Capell's screens. Code that runs outside a Capell request (navigation item visibility on a host page, for example) wraps the check in `EmbeddedSiteScope::run()`.

### Where the build differs from the plan

The plan named five methods: `isGlobalAdmin`, `can(ability, ?site)`, `rolesFor(?site)`, `assign` and `revoke`. The merged contract differs in three ways, and these are the decisions that stand:

- **Names and granularity.** The methods above replace the planned five one to one where a caller needed them, plus `managesRoles`, `managesPermissions`, `permissionNames` and `assignedSiteIds`, which existing callers used through `method_exists` checks.
- **No site argument.** `can(ability, ?site)` became `hasPermission` with the site taken from `PermissionTeamContext`. Every existing caller already ran inside a scope set by middleware or by `SiteAccess::forActor()`, and a second way to pass the site would let the two disagree.
- **`revoke` is not on the interface.** Only `EmbeddedUserAccess::revoke(user, RoleTemplate, ?Site)` exists. In a standalone install the Users and Roles screens remove roles through Spatie directly, and no Capell code outside them takes a role away. Add `revoke` to the interface when the first caller in shared code needs it.

### Ability checks in an embedded install

Embedded mode adds one hook, `EmbeddedAbilityGate`, registered as `Gate::before` only when the mode is embedded. It answers only the permission names in `RoleTemplatePermissions::declaredPermissions()`, which is Capell's own `CapellPermission` list, and returns `null` for every other ability. The host's gates and policies then decide host abilities as before.

Resource permission names such as `Update:Page` follow Filament Shield's naming, so a host that uses Shield may already have a permission with the same name for its own resource. The Gate hook therefore does not claim them. Capell's policies ask `UserAccess::hasPermission()` directly, and `CapellAbility::allowsFor()` does the same for pages and settings screens, so a resource name is answered by Capell's role store only when Capell is the one asking.

### Questions extensions ask the User model

Many packages still call `checkPermissionTo()`, `getAssignedSiteIds()` and similar methods on the signed-in person. `EmbeddedUserQuestions` answers them from `UserAccess` for a User model that has no such method, through Eloquent builder macros, and only in embedded mode. A method or query scope of the host's always wins. `method_exists()` checks still say no, so code that guards with one refuses rather than allows. It is a bridge: packages should ask `UserAccess` themselves, which also covers hosts whose model uses Spatie's `HasRoles`.

### The site a Livewire update works in

Livewire runs a screen's persistent middleware to its end before it loads the component, so a scope that `SetSitePermissionScope` takes back on the way out is gone when the record is read. During an update the middleware hands the scope to `LivewireSiteScope`, which keeps one per screen in the request and gives the original back when the request ends. `EmbeddedPanelEditingTest` opens and saves through the real update address with a stock User model; `Livewire::test()` skips that middleware and cannot notice the fault.

### The boundary test

`packages/core/tests/Arch/UserAccessBoundaryTest.php` fails on a call to any of 27 role or permission methods (the eight in the command below plus `checkPermissionTo`, `getRoleNames`, `getAllPermissions`, `getAssignedSiteIds`, `syncRoles` and others) anywhere under `packages/*/src`, except in `TraitUserAccess` and `HasSitePermissions`. Calls on `$role` and `$package` are ignored, because those receivers are Spatie's `Role` model and Capell's package data, not a user.

The test catches method calls only. It does not catch direct queries against Spatie's tables or the `roles` relation on the User model, which some Capell code still uses (gap 7 below).

`packages/core/tests/Arch/EmbeddedRoleStoreBoundaryTest.php` fails if `EmbeddedUserAccess`, `EmbeddedAbilityGate`, `RoleAssignment`, `RoleTemplate`, `RoleTemplatePermissions`, `NoRoleTemplatePermissions` or `InstallMode` references any `Spatie\Permission` class.

## Every call site and what replaced it

The plan asked for every result of this command, with a disposition:

```bash
rg -n -e '->(isGlobalAdmin|hasRole|hasAnyRole|assignRole|hasPermissionTo|assignGlobalRole|assignRoleForSite|getRolesForSite)\(' packages/*/src
```

### Before the access service (commit `2d86d8117d`)

The command returned 41 lines in 26 files. "Not a user" means the receiver is package data, a Spatie `Role` model or a private method on the class itself, so the call needs no change.

| File and line | Call | Disposition on `main` |
| --- | --- | --- |
| `core/src/Support/Install/PackageWorkflowPlanner.php:262` | `$package->hasRole(PackageRole::WorkflowFinal)` | Not a user: package data. Unchanged |
| `core/src/Support/Install/ThemePackageCandidates.php:207` | `$package->hasRole(PackageRole::DefaultTheme)` | Not a user: package data. Unchanged |
| `core/src/Support/Packages/PackageRoleResolver.php:48` | `$package->hasRole($role)` | Not a user: package data. Unchanged |
| `core/src/Support/Permissions/SiteAccess.php:287` | `$actor->isGlobalAdmin()` | `UserAccess::isGlobalAdministrator()`; the logic moved into `TraitUserAccess` |
| `core/src/Support/Permissions/SiteAccess.php:297` | `$actor->hasRole($role)` (super admin) | Same as above |
| `core/src/Actions/Install/GrantInstallUserAdminAccessAction.php:37` | `$user->assignRole($role)` | `UserAccess::assignGlobally()`. In embedded mode the action gives the Administrator role on every site and switches the developer tools on instead |
| `core/src/Actions/Install/CreateAdditionalInstallUsersAction.php:57` | `$this->assignRole(...)` | Not a user: private method, renamed `assignInstallRole()` |
| `core/src/Actions/Install/CreateAdditionalInstallUsersAction.php:92` | `$user->assignRole(Role::findOrCreate(...))` | `UserAccess::assignGlobally()`. Still creates a Spatie role first: gap 3 below |
| `core/src/Actions/Install/CreateAdditionalInstallUsersAction.php:105` | `$user->assignRoleForSite($site, $role)` | `UserAccess::assignOnSite()`. Same gap |
| `core/src/Models/Concerns/HasSitePermissions.php:38` | `$this->assignRole($role)` | Inside the trait itself. Allowed by the boundary test |
| `core/src/Models/Concerns/HasSitePermissions.php:46` | `$this->assignRole(Role::findOrCreate(...))` | Inside the trait itself. Allowed |
| `core/src/Models/Concerns/HasSitePermissions.php:97` | `$this->getRolesForSite($site)` | Inside the trait itself. Allowed |
| `admin/src/Models/Concerns/HasImpersonation.php` | `$this->isGlobalAdmin()` | `TraitUserAccess`, from `ImpersonationRules`. Impersonation is not offered in embedded mode, and the host's own is not changed |
| `admin/src/Actions/Notifications/ResolveDefaultPackageOperationRecipientsAction.php:62` | `$user->isGlobalAdmin()` | `UserAccess::isGlobalAdministrator()` |
| `admin/src/Actions/Notifications/ResolveDefaultPackageOperationRecipientsAction.php:65` | `$user->hasRole($role)` | Folded into the same call |
| `admin/src/Support/Workspace/AdminWorkspaceRegistry.php:112` | `$actor->isGlobalAdmin()` | `UserAccess::isGlobalAdministrator()` |
| `admin/src/Support/Workspace/AdminWorkspaceRegistry.php:121` | `$actor->hasRole($role)` | `UserAccess::holdsAnyRole()` |
| `admin/src/Support/Impersonation/ImpersonationCeiling.php:139` | `$user->hasRole(superAdminRole)` | `UserAccess::holdsAnyRole()` |
| `admin/src/Support/Impersonation/ImpersonationCeiling.php:162` | `$user->hasRole(superAdminRole)` | `UserAccess::holdsAnyRole()` |
| `admin/src/Support/Activity/ActivityPageAccess.php:45` | `$actor->isGlobalAdmin()` | `UserAccess::isGlobalAdministrator()` |
| `admin/src/Filament/Concerns/GatedByRoleAndSettings.php:70` | `$user->hasAnyRole($roleNames)` | `UserAccess::holdsAnyRole()`. In embedded mode the role keys are first mapped to templates (`RoleTemplate::holdingStandaloneRole()`) and checked inside `EmbeddedSiteScope` |
| `admin/src/Support/Users/RoleGrantGuard.php:19` | `$actor->isGlobalAdmin()` | `UserAccess::isGlobalAdministrator()` |
| `admin/src/Filament/Widgets/Dashboard/WorkFirst/AttentionWidget.php:145` | `$actor->hasRole($role)` | `UserAccess::holdsAnyRole()` |
| `admin/src/Actions/GrantDeclaredPermissionRolesAction.php:84` | `$role->hasPermissionTo(...)` | Not a user: Spatie `Role`. Unchanged. Runs only from `SyncCapellPermissionsAction`, which returns early in embedded mode |
| `admin/src/Actions/GrantCapellDefaultRolePermissionsAction.php:35` | `$role->hasPermissionTo(...)` | Not a user: Spatie `Role`. Unchanged. Same early return |
| `admin/src/Support/Agent/AgentAdminAuthorization.php:101` | `$user->isGlobalAdmin()` | `UserAccess::isGlobalAdministrator()` |
| `admin/src/Actions/Users/InviteUserAction.php:50` | `$actor->isGlobalAdmin()` | `UserAccess::isGlobalAdministrator()` |
| `admin/src/Actions/Users/InviteUserAction.php:142` | `$user->assignRole($role)` | `UserAccess::assign()`. Standalone only: the Users screen is not registered in embedded mode |
| `admin/src/Actions/Users/GrantPanelAccessAction.php:35` | `$user->hasRole($roleName)` | `UserAccess::holdsAnyRole()`. The action returns early in embedded mode |
| `admin/src/Actions/Users/GrantPanelAccessAction.php:39` | `$user->assignRole(Role::findOrCreate(...))` | `UserAccess::assign()`. Same early return |
| `admin/src/Actions/Dashboard/CanViewWorkFirstAnalyticsAction.php:33` | `$actor->hasRole($role)` | `UserAccess::holdsAnyRole()` |
| `admin/src/Filament/Resources/Blueprints/Actions/EditPropertyRulesAction.php:111` | `$user->isGlobalAdmin()` | `UserAccess::isGlobalAdministrator()` |
| `admin/src/Livewire/Header/AdminTools.php:165` | `$this->isGlobalAdmin($user)` | Not a user: private method, renamed `isGlobalAdministrator()` |
| `admin/src/Livewire/Header/AdminTools.php:223` | `$this->isGlobalAdmin($user)` | Same private method |
| `admin/src/Livewire/Header/AdminTools.php:238` | `$user->hasRole($role)` | `UserAccess::holdsAnyRole()` |
| `admin/src/Livewire/Header/AdminTools.php:243` | `$user->isGlobalAdmin()` | `UserAccess::isGlobalAdministrator()` |
| `admin/src/Filament/Resources/Users/Schemas/UserForm.php:283` | `$actor->isGlobalAdmin()` | `UserAccess::isGlobalAdministrator()`. Standalone only |
| `admin/src/Policies/PagePolicy.php:289` | `$user->isGlobalAdmin()` | `UserAccess::isGlobalAdministrator()` |
| `admin/src/Policies/SitePolicy.php:44` | `$user->isGlobalAdmin()` | `UserAccess::isGlobalAdministrator()` |
| `admin/src/Policies/SitePolicy.php:53` | `$user->isGlobalAdmin()` | `UserAccess::isGlobalAdministrator()` |
| `admin/src/Policies/SitePolicy.php:177` | `$user->isGlobalAdmin()` | `UserAccess::isGlobalAdministrator()` |

The command is narrower than the boundary test. The same change also moved the policies' `checkPermissionTo()` calls (`GlobalResourcePolicy`, `LayoutPolicy`, `MediaPolicy`, `PagePolicy`, `RedirectPolicy`, `SitePolicy`, `UserPolicy`) to `UserAccess::hasPermission()`, and every `getAssignedSiteIds()` or `getAllAssignedSiteIds()` call to `UserAccess::assignedSiteIds()`.

### On `main` now

The command returns 14 lines. Each is allowed:

| File and line | Why it stays |
| --- | --- |
| `core/src/Models/Concerns/HasSitePermissions.php:38`, `:46`, `:97` | The trait's own methods |
| `core/src/Support/Permissions/TraitUserAccess.php:37`, `:46`, `:56`, `:129`, `:145` | The standalone implementation of `UserAccess` |
| `core/src/Support/Install/PackageWorkflowPlanner.php:262`, `ThemePackageCandidates.php:207`, `Support/Packages/PackageRoleResolver.php:48` | Package data, not a user |
| `admin/src/Actions/GrantCapellDefaultRolePermissionsAction.php:35`, `GrantDeclaredPermissionRolesAction.php:84` | Spatie `Role` model; standalone only |

The wider method list in the boundary test also matches `$role->syncPermissions()` and `$role->givePermissionTo()` in `SeedDefaultRolesAction`, `SeedRolePresetRolesAction`, `ResetRoleToDefaultPermissionsAction`, `SyncPackagePermissionsAction`, `GrantDeclaredPermissionRolesAction` and `GrantCapellDefaultRolePermissionsAction`. All are Spatie `Role` writes that run only in a standalone install: through `SyncCapellPermissionsAction` and `SyncPackagePermissionsAction` (both return early in embedded mode), through `InviteUserAction` (Users screen, standalone only) or through the Roles screen (standalone only).

## Where roles live in an embedded install

### Decision: Capell's own table, holding role templates only

`capell_role_assignments` (`packages/core/database/migrations/2026_12_08_000010_create_capell_role_assignments_table.php`) holds one row per user, template and site:

| Column | Meaning |
| --- | --- |
| `assignable_type`, `assignable_id` | The user, by morph class and key (string, so integer, UUID and ULID keys all fit) |
| `template` | One of `editor`, `publisher`, `site_admin`, `developer` (`RoleTemplate`) |
| `site_id` | The site, or null for every site. Cascades when the site is deleted |

The pair `(assignable, template, site_id)` is unique. Each template's permission list is resolved in code by `RoleTemplatePermissions`, which the admin package implements as `AdminRoleTemplatePermissions`: Author writes and previews; Editor also publishes and restores; Administrator also runs navigation, settings, redirects and people for the site. Blueprints, layouts, themes, extensions, security, upgrades and reports belong to no role: a person with "Show developer tools" switched on (`DeveloperTools`, the `show_developer_tools` user column) holds `developerToolPermissions()` on top of their roles. Without the admin package, `NoRoleTemplatePermissions` gives nothing. The plan named `ResolveDefaultRolePermissionsAction` for this; it was not used, because that action keeps only the names present in Spatie's `permissions` table (`existing()`), and `AdminRoleTemplatePermissions` builds the lists in code so that an embedded install needs no permission tables.

Rules that follow from it:

- Nobody is a global administrator in an embedded install. `EmbeddedUserAccess::isGlobalAdministrator()` always returns false, so every check goes through a template's permissions.
- Role names are compared as given. `RoleTemplate::holdingStandaloneRole()` maps a standalone role key (`editor`, `admin`, `super_admin`, `developer`) to the templates that hold it, but only `GatedByRoleAndSettings` calls it today. Other callers that pass a configured standalone role name to `holdsAnyRole()` get a narrower answer in embedded mode (gap 8 below).
- A role that is not a template is refused with an `InvalidArgumentException` and nothing is stored. An unknown value already in the table is skipped when read. The unique index includes the nullable `site_id`, and databases treat NULLs as distinct, so duplicate every-site rows are prevented by `firstOrCreate()` in `EmbeddedUserAccess::store()`, not by the index.
- Capell writes nothing to the host's Spatie tables, `config/permission.php` or Shield's configuration in embedded mode, apart from the gaps listed below. The access service never reads them, but a few direct queries elsewhere still do (gap 7 below).
- The six Core and Admin migrations that change Spatie's tables are left out in embedded mode (`InstallMode::HOST_PERMISSION_MIGRATIONS`). Core's and Admin's `HasMigrations` drop them from their lists, `PublishMigrationsAction` never copies them into the host's folder, and `MigrateParameters` and the upgrade's pending list skip copies already there: `2026_05_10_190832_19_add_team_id_to_permission_tables`, `2026_07_23_000002_enforce_global_permission_team_uniqueness`, `2026_11_14_000001_grant_publish_page_where_update_page_is_granted`, `2026_12_10_000001_grant_recently_deleted_where_restore_page_is_granted`, `2026_12_10_000030_move_standalone_roles_to_the_three_default_roles` and `2026_12_21_000010_drop_stale_permission_pivot_primary_keys`.
- `SyncCapellPermissionsAction` and `SyncPackagePermissionsAction` return early, so no permission or role rows are seeded.
- The Roles resource and Shield's panel plugin are not registered (`CapellAdminPlugin::registerPlugins()`), and the permission matrix stays a standalone feature.

### Rejected: turn on Spatie teams in the host

Teams is one global switch (`permission.teams`). Turning it on changes every role check in the host to read the active team id, and needs the team migration above, which alters the host's `roles` unique index and both pivot tables' primary keys. A host that already uses Spatie without teams would see its own `hasRole()` checks return different answers. A host with teams already on would have its own team ids colliding with Capell's site ids in the same column.

### Rejected: a second Spatie registrar for Capell's tables

Spatie's `PermissionRegistrar` is a container singleton that reads its table names, model classes, cache key and team setting from the same global `permission.*` config. A second registrar would need its own Role and Permission models, its own cache and its own copy of `HasRoles` on the User model, which is the trait the embedded install exists to avoid. It would also give the host two parallel role systems with the same vocabulary, which is harder to explain than four fixed templates.

## What the panel plugin does in each mode

`packages/admin/src/Filament/Plugin/CapellAdminPlugin.php`. "Skip" means embedded mode does not do it; "keep" means it does; "scoped" means it runs only on Capell's own screens or objects.

| Standalone behaviour | Embedded |
| --- | --- |
| `brandName('Capell')`, Capell logo and logo height | Skip |
| Default avatar provider, Capell user menu items and profile link | Skip |
| Auth middleware `ShowInstallCommandWhenCapellIsNotInstalled` | Skip |
| Auth middleware `EnforceLockdownAdminAccess`, `SetAdminLocale`, `ProfileAdminRequest` | Scoped: run through `RunOnCapellScreens`, with `SetSitePermissionScope`, only on Capell requests |
| `RequireTemporaryPasswordChange` (persistent) | Skip |
| Invitation, request-sign-in-link, sign-in-link and temporary-password routes | Skip |
| Sign-in link render hook after the login form | Skip |
| Export and import download routes (`TransferDownloadEnum::registerPanelRoutes`) | Keep. This adds routes to the host's panel and is not scoped to Capell's screens (gap 9) |
| CSS layer order style hook | Skip |
| Header actions, mobile header, admin language select, palette tools, hidden-navigation state hooks | Skip |
| Site switcher, lockdown banner and record heading hooks | Scoped: rendered only when `CapellScreen::isCurrent()` |
| Page editor autosave and its "Saved" status | Keep: the hook is limited to `EditPage` |
| Opening the home page editor on the first sign-in | Skip |
| `UserPolicy` and `RolePolicy` on the host's User and Role models | Only while the host has no policy for the model, and only when `capell-admin.embedded.refuse_accounts_without_policy` is not `false`. The installer sets it to `false`, so this covers installs from before that setting (`HostAccountPolicies`) |
| Recently deleted link and agent bridge hooks | Skip |
| Clearing the panel's navigation groups and setting Capell's | Skip |
| Binding `NavigationManager` to `WorkspaceNavigationManager` | Skip. The host's manager is wrapped by `EmbeddedNavigationManager`, which drops only Capell's own items |
| Capell navigation items and groups | Replaced by five items under one group, in order: Pages, Media, Navigation (when installed), Sites, Extensions. The group defaults to the translated "Content" and can be set with `embedded($group)` or `capell-admin.embedded.navigation_group` |
| Sidebar collapse settings and top sub-navigation | Skip |
| `Table::configureUsing` default sort | Scoped: applied only when the table's Livewire component is a Capell object |
| `CreateAction::configureUsing` | Keep. It configures Capell's own `CreateAction` subclass, so host create actions are unchanged in both modes |
| Capell dashboard page | Skip: removed from the discovered pages |
| Dashboard widgets added to the panel | Skip: registered as Livewire components only, so Capell's pages can render them but the host's dashboard does not gain them |
| Users and Roles resources | Skip, on every panel of the application that adds Capell |
| Shield panel plugin | Skip (embedded mode is read from `InstallMode`, not only the plugin flag) |
| Spatie translatable panel plugin | Keep, when the panel does not already have it |
| Installed package admin providers, configurators, extension panel wiring (`InstalledPanelRuntime::extend`) | Keep |
| Capell resources and pages from installed packages | Keep, merged with the host's existing resources |
| Built-in Editor and Operator workspaces (`registerBuiltInWorkspaces`) | Skip |
| Pre-install admin surface pages registered before Capell is installed | Skip. Before `capell:install` has run, `registerEmbedded()` calls `AdminRuntimeActivator::prepare()` and `bootEmbedded()` calls `AdminRuntimeActivator::activate()`, and `registerEmbedded()` still adds the `RunOnCapellScreens` middleware and the export and import download routes, and `bootEmbedded()` still wraps the navigation manager and sets the scoped `Table::configureUsing` and `CreateAction::configureUsing`. The middleware, navigation wrapper and table defaults act only on Capell's own screens, items or objects, and no Capell resources, pages or navigation items are added. The export and import download routes are taken over in every mode, but an embedded install serves any download not started in a Capell panel as Filament does: see gap 9 |

Registering `embedded()` while `capell.install.mode` is not `embedded` throws a `LogicException` naming `CAPELL_PANEL_MODE`, so the plugin cannot run with the standalone access service and the host's permission tables.

## What the installer option may change

`capell:install --panel=<id>` must change only these files:

- `composer.json` and `composer.lock`;
- one panel provider file: one `->plugin(CapellAdminPlugin::make()->embedded())` line and its `use` statement, through a panel provider patch;
- published Capell configuration, including `capell.install.mode=embedded` (or the `CAPELL_PANEL_MODE` key in `.env`);
- migrations, as files and as rows in the `migrations` table.

Nothing else. In particular the option skips `UserModelPatch`, `AdminPanelThemePatch` and the welcome-route replacement. Capell's page route is already registered as a fallback (`packages/frontend/routes/web.php`), so the host's routes keep matching first.

The rest of the option's contract:

- `--plan` prints, before anything is written: the files above; the tables to be created; the host tables to be changed, with each column or index (see the rule below); and one line for each unmet requirement (PHP ^8.4, Laravel ^13, Filament ^5.12.1), exiting with code 1 when any is unmet.
- The theme prompt offers "Capell Foundation theme" or "No theme: I will build my own frontend".
- `capell:uninstall --panel=<id>` takes out the same provider line and import, through the existing removal path.
- Running the option twice changes nothing the second time.

### What the first version of the option does

`php artisan capell:install --panel=<id> --admin-email=<existing account>`:

- Finds the panel provider in `app/Providers/Filament` by panel ID, class, file name or path through `PanelProviderTargetResolver`, and refuses when no single provider matches, listing the panel IDs it found.
- Refuses unless `--admin-email` names an existing account, and refuses `--force`, `--demo`, `--theme`, `--site-type` and `--packages`. It installs Core and Admin only; themes and extensions are added from Admin afterwards. The theme prompt is not offered.
- Refuses when the provider already adds `CapellAdminPlugin` without `->embedded()`, or when `panel()` is not a single `return $panel->...` chain, and asks for the line to be added by hand. It also refuses when the database already holds a standalone install.
- Writes `CAPELL_PANEL_MODE=embedded` to `.env` before it touches the provider (`CapellAdminPlugin::make()->embedded()` refuses to boot without it). Without a `.env`, the environment must already set it.
- Writes `CAPELL_REFUSE_ACCOUNTS_WITHOUT_POLICY=false` to `.env` when the key is not there, and says that a Users or Roles screen of the host's needs a policy.
- Adds the plugin line and its import with `EmbeddedPanelPluginPatch`, the only install patch that runs in embedded mode. `UserModelPatch`, `AdminPanelThemePatch`, the runtime role patch and the welcome route are not run. The doctor accepts the host's own `bootstrap/app.php` for the combined role.
- Skips the panel scaffold, `filament:upgrade`, the permission sync, Shield, the Tailwind sources, the resource rebuild, the sitemap, developer tooling and every frontend after-install step.
- Gives the named account the Administrator role on every site in `capell_role_assignments`.
- A second run prints "already installed" and changes nothing.
- `--plan` prints a plain list: the provider, `.env`, migrations, the storage link, every table Capell creates, the host tables it adds to (`users` columns, the `media` index and `deleted_at`, the activity log column, the sessions and notifications tables when missing), what it leaves alone, and the account. It does not check PHP, Laravel or Filament versions.
- A run that stopped after its migrations can be run again: tables Capell's recorded embedded migration created are not a clash. A host table with one of those names, with no such record, is still refused.
- A failed run's resume and `--plan` hints name `--panel`, not `--packages`, so following them never starts a standalone install.

Known limits of the first version: `capell:uninstall --panel=<id>` is not built; the fixture runs on SQLite under Testbench, not MySQL; `capell:admin-install` still runs `filament:assets`, which writes Filament's assets into `public/`; `storage:link` and the sessions and notifications migrations run when missing; the host builds Capell's frontend stylesheet itself (`capell:frontend-after-install --apply`), and the doctor reports that instead of a missing stylesheet; the command refuses while the configuration is cached, because the install's child processes would read the cached standalone mode.

### Engineering limits for host tables Capell shares

Capell requires Spatie Media Library and Activity Log, and works with the host's `users` table, so an embedded install shares three host tables. These are limits for the installer and the fixture app to enforce. They are not a public promise: the only approved claim is A-04's wording, "installs into your existing Filament panel without changing your User model", and it stays gated on the fixture app.

- **Within the limits, and named in `--plan`:** adding a nullable column, a column with a default, or an index to `users`, `media` or the activity log table.
- **Outside the limits:** rewriting the host's existing rows, rebuilding a table, adding a foreign key on a host table, or changing a host table's primary key or unique indexes. The Spatie permission tables are not shared at all: nothing is added to them.

### Gaps to close before the fixture can pass

Checking this note against the code on `main` found places where an embedded install would still change, or depend on, something the host owns. Gaps 1 to 6 belong to the installer option; gaps 7 and 8 belong to the access service; gap 9 is a decision to make before A-13. The fixture app asserts each one.

1. **Spatie's create migration.** Closed: in embedded mode the action never publishes `create_permission_tables` and skips any vendor stub the host already has (published, registered or run), so it never moves or deletes the host's files. `PublishVendorMigrationsAction` publishes `create_permission_tables` with no install-mode check. On a host without Spatie, an embedded install would create `roles`, `permissions` and the pivot tables in the host's database. The same action can also move or delete the host's own pending vendor migration files when it finds a matching name. Skip the Spatie stub in embedded mode, and leave files that the host published alone.
2. **Page-type role restrictions.** Closed differently from the plan below: in embedded mode `2026_05_10_190832_20_create_page_role_restrictions_table` is left out (`InstallMode::HOST_TABLE_MIGRATIONS`) and `2026_12_16_000010_add_embedded_install_tables_and_user_columns` still creates `page_role_restrictions`, with an indexed `role_id` and no foreign key to the host's `roles`, because about ten eager loads of `blueprint.roleRestrictions` and a `whereDoesntHave('roleRestrictions')` query need the table to exist. The table stays empty: `HasPagePermissions::isAccessibleByUser()` and `Page::scopeInaccessibleToUser()` treat embedded mode as "no restrictions", and the field is hidden and never saved (`PageBlueprintConfigurator`, `UpdateBlueprintAction`). `2026_05_10_190832_20_create_page_role_restrictions_table` creates a foreign key to `config('permission.table_names.roles')` with cascade delete, which ties a Capell table to the host's `roles` rows. Add it to `InstallMode::HOST_PERMISSION_MIGRATIONS` and keep page-type role restrictions a standalone feature. Leaving the migration out is not enough on its own: `HasPagePermissions::isAccessibleByUser()` (called by `PagePolicy`), `Page::scopeInaccessibleToUser()` and the role-restrictions field in `PageBlueprintConfigurator` all read `page_role_restrictions`, so each must treat embedded mode as "no restrictions".
3. **Starter users.** Closed: in embedded mode the action refuses starter users with a message and writes nothing, and `--panel` never asks for them. `CreateAdditionalInstallUsersAction` creates new users in the host's `users` table. The starter roles are the configured super-admin role and `editor` (`InstallInputFactory`). When the host has `roles` and `model_has_roles` tables, the action calls `Role::findOrCreate()` for either role, which writes the host's `roles` table. `editor` is then accepted by `EmbeddedUserAccess` because it is a template value, and `super_admin` is refused with an `InvalidArgumentException`. Without those tables the action creates the users, assigns nothing and reports that the role could not be assigned. In embedded mode the option must not create starter users; it refuses them with a message.
4. **Admin setup.** Closed: in embedded mode `SetupCommand` skips Shield and panel integration and returns before `TailwindSourceRegistrar`, and `RefreshAdminPanelUpgradeTask` skips `shield:generate`. `capell:install` runs `capell:admin-setup` (`InstallStepExecutor`), which runs `shield:super-admin` and `shield:generate` (`SetupCommand::setupAuthentication()`) with no mode check. Those write the host's roles, permissions and role assignments. `capell:upgrade` also runs `shield:generate` (`RefreshAdminPanelUpgradeTask`). The setup command can also rewrite `resources/css/filament/admin/theme.css` (`TailwindSourceRegistrar`). Skip all three in embedded mode.
5. **The `users` table.** Closed: in embedded mode the migrations that add a foreign key to `users`, rebuild it or backfill its rows are left out of the migration list (`InstallMode::HOST_TABLE_MIGRATIONS`), and `2026_12_16_000010_add_embedded_install_tables_and_user_columns` adds the same columns with no foreign key and no backfill. `TemporaryAdminPassword::setPasswordIfNeverSignedIn()` refuses. Seven Core migrations change it:
   - `..._18_add_bio_to_users_table` adds nullable `bio`, and `..._21_add_dismissed_hints_to_users_table` adds nullable `dismissed_hints`. Allowed.
   - `2026_08_13_000002_add_admin_workspace_preferences_to_users_table`, repaired by `2026_10_29_000001`, adds `admin_workspace_preferences`. Allowed.
   - `..._22_add_preferred_admin_language_to_users_table` adds `preferred_admin_language_id` with a foreign key to Capell's `languages` table. Not allowed: in embedded mode, keep the column and drop the foreign key.
   - `2026_10_29_000002_repair_ancillary_user_columns` can rebuild the whole `users` table on SQLite, and on MySQL, MariaDB and PostgreSQL adds the `users` to `languages` foreign key whenever it is missing, which would put back the key the previous item drops. Not allowed: skip it in embedded mode.
   - `2026_12_02_000010_add_first_sign_in_columns_to_users_table` adds `first_signed_in_at` and `must_change_password` (not null, default false), then updates every existing user's `first_signed_in_at`. The columns are allowed; the update is not. In embedded mode, skip the update. A null `first_signed_in_at` means "this password may be replaced" to `TemporaryAdminPassword::setPasswordIfNeverSignedIn()` (used by `CloudBootstrapCommand`), so without the backfill every existing host user would qualify. That path must refuse in embedded mode, so a host user's password is never overwritten.
6. **Other shared tables.** `2026_10_05_000001_add_attribute_changes_to_activity_log_table` adds a column to the host's activity log table. `2026_05_10_190832_17_add_collection_index_to_media_table` adds an index and `2026_06_25_000001_add_deleted_at_to_media_table` adds `deleted_at` to the host's `media` table. Their ownership checks pass on any host that ran the vendor create migrations. `2026_11_14_000001_share_translation_media_with_translatable_owner` updates `media` rows, but only rows whose owner is a Capell translation, which a new embedded install has none of. All four are within the limits above, and `--plan` names them.
7. **Host tables Capell still reads.** Closed: in embedded mode `HasPagePermissions` and `Page::scopeInaccessibleToUser()` apply no restrictions, `HeaderNavigationAccessResolver` does not constrain blueprints by host roles, the restrictions field is hidden with no options, and `BuildReportVisibilityFormStateAction` offers the role template values. Direct queries outside the access service read Spatie's tables or the User model's `roles` relation: `HasPagePermissions` (`model_has_roles` and `$user->roles`), `Page::scopeInaccessibleToUser()`, `HeaderNavigationAccessResolver` (`model_has_roles`), `PageBlueprintConfigurator` (Spatie `Role::query()` for the restrictions field) and `BuildReportVisibilityFormStateAction` (Spatie `Role::query()`, reached when the admin settings page fills its form). In embedded mode each must answer from `UserAccess` or treat the feature as off. The boundary test does not catch these, because they are queries, not method calls on the user.
8. **Standalone role names.** `EmbeddedUserAccess::holdsAnyRole()` compares names as given. The default standalone names (`author`, `editor`, `administrator`) are the same strings as the role values, so a caller that passes a configured role, such as `CanViewWorkFirstAnalyticsAction::withinSite()` with `capell.roles.administrator`, gets the matching role. A host that renames a configured role gets a narrower answer; widgets go through `GatedByRoleAndSettings`, which maps each `capell.roles` key with `RoleTemplate::holdingStandaloneRole()` (`author` is held by all three roles, `editor` by Editor and Administrator, `administrator` and `super_admin` by Administrator). Developer tools are not a role: `AdminNavigationOrganiser` and `AttentionWidget` read the `DeveloperTools` switch.
9. **Export and import download routes.** Fixed. In embedded mode `CapellAdminPlugin::registerEmbedded()` still registers `TransferDownloadEnum::registerPanelRoutes` on the host's panel, and `ProvenanceRouteCollection` (installed in every mode, even before `capell:install` has run) still re-points Filament's global export and import download routes at Capell's controller through `TransferDownloadEnum::takeOverRegisteredRoute()`, which strips Filament's `AuthenticateDownload` middleware from them. `ServeTransferDownloadAction` then serves a download through Capell only when the visitor is signed in to a Capell panel and the record's recorded origin is a panel Capell extends. Every other download, such as a host export made before the install, one started in a host panel Capell does not extend, or any download while the `admin_transfer_origins` table is missing, is served as Filament serves it: Filament's `AuthenticateDownload` on the signed link's guard, then Filament's controller. A signed-out visitor is not looked up, so Filament's own authentication answers (a 401), not Capell's sign-in. Standalone installs are unchanged: a download with no recorded origin is refused with a 403. Known limits: a Capell-panel export started before origins were recorded is treated as a host export in an embedded install, and a Capell-origin export whose owner is signed in only on a host guard, or whose panel is gone, is now served through Filament's owner-only check instead of being refused.

`GrantInstallUserAdminAccessAction` already gives the Administrator role on every site and switches the developer tools on in embedded mode. `--admin-email=<email>` must name an existing account, because the embedded install never creates the host's users.

## What the first embedded version leaves out

- Impersonation (`HasImpersonation` is not on the host's model).
- Invitations, one-time sign-in links and temporary passwords.
- Package permissions in the role templates: `AdminRoleTemplatePermissions` lists Core, Admin and menu permissions only, so a package screen that asks for its own permission stays closed.
- The Users and Roles screens and the permission matrix. Templates are given with the install's `--admin-email` option or in code through `UserAccess`; a screen for giving templates is later work.
- Activity logging on the host's User model.
- Default recipients for package operation notifications: `ResolveDefaultPackageOperationRecipientsAction` sends to global administrators, and an embedded install has none.
- Page-type role restrictions (gap 2 above).
- Starter users created by the installer (gap 3 above).

## What the fixture app must prove

The fixture host app has its own panel with a brand and dashboard, a User model with two extra traits, its own `canAccessPanel()` and its own activity logging, Spatie installed without teams and seeded with two roles, its own `/` route and one resource. After an embedded install it asserts:

- `app/Models/User.php` has the same hash;
- the host's `roles`, `permissions`, `model_has_roles`, `model_has_permissions` and `role_has_permissions` tables have the same schema and rows;
- no foreign key references the host's `roles` table, and no foreign key was added to any host table;
- existing rows in `users`, `media` and the activity log table keep their values, and the only schema changes to those tables are the ones `--plan` named;
- `/` responds as before; `/admin` shows the host's brand and dashboard, with Capell's group;
- a published Capell page returns 200, and restoring an earlier version brings back its title;
- after removal, `git status` in the fixture is clean apart from migrations that ran.

Until it passes on SQLite and MySQL, copy must not use A-04's claim, "installs into your existing Filament panel without changing your User model".
