# Permissions & Approval

Capell Admin ships with **site-scoped RBAC** on top of Spatie's `laravel-permission` package, plus **page-type role restrictions**. Core lets an author send a page for review. The workspace approval workflow is supplied by the optional `capell-app/publishing-studio` package and documented in [PublishingStudio & Versions](https://docs.capell.app/packages/publishing-studio/page-creation-and-approval-flow/).

For an end-to-end walkthrough with a flow diagram and the email notifications sent at each transition, see [Page creation and approval flow](https://docs.capell.app/packages/publishing-studio/page-creation-and-approval-flow/) in the Publishing Studio docs.

---

## Site-scoped roles

Spatie's _team_ feature is enabled with `team_foreign_key = site_id`. Every role and permission assignment is scoped to a single site, so an editor for Site A does not implicitly have the same role on Site B.

- **Middleware** — `SetSitePermissionScope` sets the active Spatie team to the current request's `site_id` before any authorisation check runs. Registered on the admin route group.
- **Trait** — user models use `HasSitePermissions`, which wraps Spatie's role/permission helpers with site-aware variants (e.g. `assignRoleForSite`, `hasRoleForSite`).
- **Admin** — the `Site` edit page has a **Manage site permissions** button, where you choose people and their roles for this site.

## Page-type role restrictions

The `page_role_restrictions` table uses a polymorphic `restrictable` morph so restrictions are defined once per **page type** rather than per page. On the page type configurator admin tab a multi-select syncs the allowed roles for that page type. Users without any of the listed roles cannot see or edit pages of that type, enforced through `PagePolicy`.

Model: `Capell\Core\Models\PageRoleRestriction`.

## Saving, publishing and the shared draft

The main button says what happens. `Capell\Admin\Actions\Pages\ResolvePageSavingAction` decides it for a page and a person, so every screen that saves a page can ask the same place.

| The page                | May publish                       | May only edit  |
| ----------------------- | --------------------------------- | -------------- |
| New, or not on the site | **Publish**                       | **Save draft** |
| Live, no draft          | **Save**: visitors see it at once | **Save draft** |
| Live, with a draft      | **Publish**                       | **Save draft** |
| Has a date to go live   | **Save**: the date stays          | **Save draft** |

There is one button, with an arrow. The arrow holds **Save draft** (**Save as draft** on a live page), **Schedule** and **Unpublish** (live page). For a page or a draft that has a date, the arrow holds **Publish now**. Below a line are Sitemap, Replicate, Delete and what extensions add, and below another line the developer tools. Every save and publish goes into History by itself. Cmd/Ctrl+S does **Save** on a live page and **Save draft** everywhere else, so it never puts something live that was not live before.

A page has one draft, shared by everybody who may edit the page. A live page with a draft opens on it and says "You have changes that are not live", who saved it and when. **Discard** asks once and brings back the live words. If the live page changed after the draft began, Publish names what changed and asks first.

What somebody types and does not save is kept for that person only. It never changes the live page or the draft. Capell mentions it only when they come back to it, with **Restore** and **Discard**, or when keeping it fails.

**Schedule** asks when the page goes live and, if wanted, when it comes down, in the site's time zone. On a live page it schedules the draft: `capell:publish-due-page-drafts` runs every minute through Laravel's scheduler and publishes it with the rights of whoever scheduled it. If somebody who may not publish saves the draft again, the date is dropped and whoever set it is told.

**Preview** is a badge with an eye beside the page's status. An extension provides it, such as `capell-app/filament-peek`, by implementing `Capell\Admin\Contracts\Extenders\PagePreviewActionExtender`; Core shows the first visible action. The badge appears once something is typed, and while the page is not live or has a draft waiting. Without such an extension there is no badge.

## Send for review

The page editor shows **Send for review** in place of **Save draft** as the main button when a package that handles approvals binds `Capell\Core\Contracts\Publishing\PageApprovals` and has them on for that page. `SubmitPageForReviewAction` records the submission and leaves the page off the site. The page then waits under **Needs approval** on the dashboard of everybody who may publish it on that site, and each of them gets one admin notification.

The notification bell shows when the application can support it: the user model uses Laravel's `Notifiable`, and the `notifications` table has Laravel's columns, with `data` stored as JSON on PostgreSQL. Without that the page still waits on the dashboard and nobody is notified.

Publishing or scheduling the page records the review as approved, so it leaves the list. If the page comes off the site later it can be sent again.

`Capell\Admin\Support\Dashboard\PageReviewApprovalsDataProvider` supplies the list. A package with a review workflow of its own binds `DashboardApprovalsDataProvider` instead, and its `submitPageForReview` button is shown in place of Core's.

## Approval workflow

When `capell-app/publishing-studio` is installed, approvals are tracked at the **workspace** level, not per page. A workspace collects all edits that should ship together and moves through the state machine `open -> in_review -> approved -> publishing -> published`. `Capell\PublishingStudio\Models\WorkspaceApproval` is the immutable audit row for every submit, approve, reject, or request-changes event.

See [PublishingStudio & Versions — Approval lifecycle](https://docs.capell.app/packages/publishing-studio/page-creation-and-approval-flow/) for the full machine and the Filament actions that drive it.

## Policies

The default admin panel enables Filament strict authorisation. A resource with no policy, or a policy missing the requested method, raises an error instead of granting access. Custom host panels should also enable `->strictAuthorization()` when integrating Capell resources.

Gate-based access control throughout the admin:

| Policy                | Model (Shield subject) | Covers                                                                                                                                                                                                                                                                                                                                                         |
| --------------------- | ---------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `PagePolicy`          | `Page`                 | view/create/update/delete/publish + page-type role restriction check                                                                                                                                                                                                                                                                                           |
| `SitePolicy`          | `Site`                 | view/manage sites and **Manage site permissions**                                                                                                                                                                                                                                                                                                              |
| `LayoutPolicy`        | `Layout`               | layout access                                                                                                                                                                                                                                                                                                                                                  |
| `MediaPolicy`         | `Media`                | media access                                                                                                                                                                                                                                                                                                                                                   |
| `RedirectPolicy`      | `PageUrl`              | redirect CRUD + import/export gates (redirects are stored in PageUrl), where adding, changing and importing also need `Delete`; a page's own URLs, including its automatic redirects, follow the owning record's policy (`view` for viewing, `update` for editing, deleting, restoring or replicating), and the review guard for any change other than viewing |
| `UserPolicy`          | user model             | user access and user management                                                                                                                                                                                                                                                                                                                                |
| `ActivityPolicy`      | `Activity`             | activity resource permissions                                                                                                                                                                                                                                                                                                                                  |
| `BlockTemplatePolicy` | `BlockTemplate`        | block-template resource permissions                                                                                                                                                                                                                                                                                                                            |
| `RolePolicy`          | configured role model  | role resource permissions                                                                                                                                                                                                                                                                                                                                      |

Navigation policies are package-owned by `capell-app/navigation`. Workspace policies and approval gates are package-owned by `capell-app/publishing-studio`.

All Filament resources resolve their actions through these policies — there are no inline `Gate::allows()` checks in Blade or resource classes.

Activity, BlockTemplate and Role deny access until the corresponding Shield permissions are granted. Layout and Site bulk restore/force-delete require their `RestoreAny`/`ForceDeleteAny` permissions.

Install, upgrade and role seeding defaults grant `admin` Activity read access and BlockTemplate management permissions. Editors need explicit grants for these resources; Role management and the separate activity-log revert/delete permissions retain their existing restricted defaults.

### Policy registration (do NOT rely on Filament-only discovery)

Policies must be **globally registered** via `Gate::policy()` in `AdminServiceProvider::registerPolicies()`. Capell's policies live in `Capell\Admin\Policies\*` and gate models in `Capell\Core\Models\*`; Laravel's convention-based resolver looks for `App\Policies\{Model}Policy` and will **not** find them. Filament's resource system wires them up for requests going through a panel — but anything invoked outside that context (Actions dispatched from CLI, bulk actions, queued jobs, tests) goes through the raw `Gate` facade, which returns "denied by default" for every ability when the policy isn't globally registered.

The bulk-move-pages bug (April 2026) was this exact mistake: only `WorkspacePolicy` was registered, so every other policy silently returned denied for bulk actions. `PolicyRegistrationTest` (`packages/admin/tests/Feature/Policies/PolicyRegistrationTest.php`) locks the registration contract.

### Permission naming — Shield configuration matters

Spatie permission names are generated by Filament Shield using the host app's `config/filament-shield.php`:

- `permissions.case` (default `pascal`) — controls the casing of the affix and subject.
- `permissions.separator` (default `:`) — the joiner between affix and subject.

With the defaults, the permission for `PagePolicy::update()` is `Update:Page`. Legacy Shield setups used `lower_snake` + `_`, producing `update_page`. **Policies must not hardcode either format** — `$user->hasPermissionTo('update_page')` throws `PermissionDoesNotExist` if the host uses the other convention, and the Gate layer swallows the exception as "denied", hiding the real cause.

Use the `ResolvesShieldPermission` trait (`packages/admin/src/Policies/Concerns/ResolvesShieldPermission.php`) in every policy:

```php
use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;

class PagePolicy
{
    use ResolvesShieldPermission;

    private const SUBJECT = 'Page';

    public function update(User $user, Page $page): bool
    {
        return $user->hasPermissionTo(self::permission('update', self::SUBJECT))
            && $page->isAccessibleByUser($user);
    }
}
```

Custom abilities (e.g. `manage_restrictions` on `PagePolicy`, `import` / `export` on `RedirectPolicy`, `update_own` / `manage_permissions` on `SitePolicy`) produce permission names like `ManageRestrictions:Page` — these are **not** auto-generated by Shield's resource scan. Host apps must register them in `filament-shield.php → custom_permissions`.

## Publishing permission

Putting a page live, scheduling it, taking it down and signing off its review need the `Publish:Page` permission (named by your Shield configuration). Editing a page still needs only `Update:Page`, so a role can write and submit pages without publishing them.

Install grants `Publish:Page` to `editor`, `admin` and `super_admin`. On upgrade, a one-time migration grants it to every role that could update pages at that moment, so no existing role loses publishing. Until the permission exists on an install, anyone who can update a page may publish it.

Core exposes the review steps as Actions for workflow packages to call: `SubmitPageForReviewAction` (needs update), `ApprovePageReviewAction` and `RequestPageReviewChangesAction` (need publish).

Someone who can update a page but not publish it cannot change what visitors see or will see on a live or scheduled page, on any install. What they can do instead depends on whether their change can be held:

- **When a package that can stage page edits is installed** (Publishing Studio binds `capell.workspace.page-draft-handler`), the editor keeps their changes in a staged copy of the page and leaves the page as it is. The rule then covers a page taken off the site too.
- **Without one**, their one button is **Save draft**. It saves the page's shared draft, and somebody who may publish puts it live. A page taken off the site can still be edited, because visitors do not see it.

Save changes, Delete, Restore, returning the page to draft, cancelling its expiry, changing its web addresses, restoring a version, writing its publish dates and changing its layout in the layout builder are refused on the server either way. `Capell\Core\Support\Publishing\PageReviewGuard` makes that decision, by the roles the person holds on the page's own site. The same rule applies outside the editor: the Pages list refuses Delete, bulk delete, restore, force delete and bulk move of such a page for that person (the page policy asks the guard, so anything that authorises through it is covered), a bulk move reports the page as skipped because it needs review, the agent tools that write page properties or terms in place refuse it, and the URLs manager refuses to edit, delete, restore or copy the page's own web addresses (including the automatic redirects a slug change leaves behind, since changing their type or URL would give the page a new address), or to point a redirect at it. Deleting a page, moving it, or giving it a new slug is also refused while any page beneath it needs review, so a never-published parent cannot be used to take a live child down or change its address. That check does not depend on the form: the URL rewrite (the one place every address change passes through) and the page's delete, restore and parent-change hooks refuse it for someone signed in whose changes need review, so an agent tool, action or future form is held to it too; writes with nobody signed in (the console, queued jobs, imports) carry on. An application that uses Core without this package has no page policy, so it has to register one, or define an `update` gate, before a signed-in person can change a live page. Restoring an earlier version of a page writes it with model events off, so the restore asks the same guard itself: it is refused for someone who cannot publish when the version would put the page back on the web, or change its slug or parent above a page visitors see. To let such a role change live pages, give it `Publish:Page`. A new page always starts as a draft for somebody who may not publish it.

A package's own page-like record follows the same rule, and can be sent for review, once its model is a registered page variation with publish dates and a `uuid`, and its policy has a `publish` method. `Capell\Core\Support\Publishing\ReviewableRecords` lists them.

## Pictures and other files

Pictures on live pages follow the same review as the page. `Capell\Core\Support\Publishing\MediaReviewGuard` finds every record that shows a file: its owner, attachments, page and term properties, uses a package records in the content graph and, before a write, links pasted into stored text. If visitors see one of them, only somebody who may publish it can change the file, its words, its focal point or where it belongs, or delete it. A site, layout, theme or menu has no publish right of its own, so it accepts somebody who may change it, or who may publish pages on its site. `MediaPolicy` and the media model both ask, so a bulk action, an import or a package's own code gets the same answer.

A package's record that visitors only meet as part of another, such as a section placed on a page, implements `Capell\Core\Contracts\Media\ShownThroughRecords` and returns the records it is placed on. A package with a file library of its own asks `MediaReviewGuard::firstNeedingReview()` with the records that use a file.

A package that makes a record while a page is copied, such as a layout for the copy, adds its pictures inside `MediaReviewGuard::forNewRecord($record, fn () => ...)`. Only pictures on that record, made in the same request, are let through. Every other record keeps its review.

## Redirects

A redirect sends visitors on as soon as it is saved. Adding one, changing one and importing them therefore need the page URL `Delete` permission as well as `Create`, `Update` or `Import`. Of the roles Capell creates, only `admin` and `super_admin` hold it; Authors and Editors hold the others for page addresses. Changing the address of a page still offers to redirect the old address to that page.

## Advanced presentation permission

`presentation.manage_advanced` gates advanced presentation and delivery controls. Users without it can still use the basic editor-facing presentation and interaction controls, but they do not see lower-level delivery settings such as lazy fragment delivery, loading strategy, connection requirement, viewport range, or custom width.

The install and upgrade permission sync grants this permission to `super_admin` by default. Assign it deliberately to editors who understand delivery/performance tradeoffs.

## Giving a role on a site in code

An ordinary install runs with `permission.teams` off. `assignRoleForSite($site, $role)` stores the role with
its site either way, and `removeRoleForSite()` takes it away on that site only. Do not call Spatie's
`assignRole()` for a content role: it names no site, so the person sees no pages.

A role on a site does not let anybody sign in. The Users screens and the site's own permissions form add the sign-in role
for any role that may open the Pages list. In code, call `GrantPanelAccessAction::run($user)` as well:

```php
$user->assignRoleForSite($site, 'author');
GrantPanelAccessAction::run($user);
```

`GrantUserSiteAccessAction::run($actor, $user, $grants)` does both for a signed-in person, with the checks the screens make,
and returns what changed.

`PeopleCanWorkCheck` (`admin.people.can_work`) counts people for whom one of the two is missing, on Site Health and in
`capell:doctor`. It also says how many people look after every site, which is information and never a warning.

`RoleGrantGuard` holds the rules for giving a role: nobody gives one that allows more than their own, and only somebody who
looks after every site gives one to their own account. An action of your own that gives roles asks it too.

## Teams-enabled hosts

`permission.teams = true` uses the Site primary key as the permission team ID.
A workspace selects an edition within that site; it does not supply a different
permission team ID. Null-team role definitions are reusable templates, while
`model_has_roles.team_id` scopes each content-role assignment to its site.

`getAssignedSiteIds()` is an authorisation query restricted to the active team.
Use `getAllAssignedSiteIds()` only for membership discovery, site selectors and
account-level panel admission. Using the all-sites result to authorise content
would allow one site's permissions to operate on another assigned site.

`SetSitePermissionScope` validates requested membership, clears an unresolved
scope, runs the request in the resolved team, and restores the previous team in
`finally`. Register it as persistent middleware for Livewire requests as well.
`PermissionTeamContext::run()` also discards the user's loaded `roles` and
`permissions` relations at both boundaries: clearing the registrar cache alone
does not invalidate Eloquent relations on an already-loaded user.

Global administrators, panel-admission roles and host account capabilities are
explicitly global. Create those assignments with `assignGlobalRole()`, and check
account capabilities with `hasGlobalRole()` or `isGlobalAdmin()`. Both the role
definition and assignment must have a null team for global-administrator access.
Ordinary content checks keep the selected site scope. Frontend role/permission
conditions use the resolved site; missing site context fails closed.

Role catalogue screens restrict site operators to the selected team's role
definitions. Global templates are managed by global administrators. The site
permission action can assign global templates or that site's roles, but rejects
foreign-site roles before replacing any assignments.

## Related files

| Concern                    | File                                                            |
| -------------------------- | --------------------------------------------------------------- |
| Middleware                 | `packages/admin/src/Http/Middleware/SetSitePermissionScope.php` |
| User trait                 | `packages/core/src/Models/Concerns/HasSitePermissions.php`      |
| Page-type restriction      | `packages/core/src/Models/PageRoleRestriction.php`              |
| Host Admin policies        | `packages/admin/src/Policies/*Policy.php`                       |
| Extension approval models  | Owning package docs and source                                  |
| Extension approval actions | Owning package docs and source                                  |
