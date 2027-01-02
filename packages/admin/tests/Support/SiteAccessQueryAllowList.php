<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Support;

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Support\Auth\AdminLoginLinks;
use Capell\Admin\Support\Editor\StoredHtml\StoredHtmlDocument;
use Capell\Core\Enums\ExtensionHealthAlertSeverity;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\ExtensionHealthAlert;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\SlowPageDay;
use Capell\Core\Models\TermPropertyValue;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Activity\ActivityLogCompat;
use Capell\Core\Support\Json\JsonCodec;
use Capell\Core\Support\Media\MediaUse;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\HostUserType;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Capell\Marketplace\Support\MarketplaceQueueWorkerCommand;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Exact file/method/origin exceptions; an unrelated query still fails closed. */
final class SiteAccessQueryAllowList
{
    /** @return array<string, list<string>> */
    public static function entries(): array
    {
        return [
            // The default answers for every address of the install, so sites the person cannot open count as well.
            'packages/admin/src/Actions/Sites/DeleteSiteFromAdminAction.php' => [
                'handle|' . Site::class . '::query()->whereKeyNot($site->getKey())->exists()',
                'handle|' . Site::class . '::query()->whereKeyNot($site->getKey())->default()->exists()',
            ],
            // Only a record of no site, which SiteAccess leaves out for everybody but a global person. Its policy is asked before anything changes, which the bin tests of menus and saved sections prove.
            'packages/admin/src/Filament/Actions/RestoreRecordAction.php' => [
                'sharedByAllSites|$record::query()->onlyTrashed()->whereNull(\'site_id\')->whereKey($record->getKey())->lockForUpdate()->first()',
            ],
            // Only what this person deleted a moment ago. Bringing it back asks for the site and the right again, which PagesInTheBinTest proves.
            'packages/admin/src/Support/Bin/UndoTicket.php' => [
                'recordsOf|(new $class())->newQueryWithoutScopes()->whereKey($key)->first()',
            ],
            // The scheduler has nobody signed in and empties the bin of every site. It shows nobody anything.
            'packages/admin/src/Actions/ClearBinAction.php' => [
                'expired|$model->newQueryWithoutScopes()->whereNotNull($model->qualifyColumn(\'deleted_at\'))->where($model->qualifyColumn(\'deleted_at\'), \'<=\', $before)',
                'hasOtherCopies|$record->newQueryWithoutScopes()->where(\'uuid\', $attributes[\'uuid\'])->whereKeyNot($record->getKey())->exists()',
                'hasPictureUsedElsewhere|' . Media::class . "::query()->whereIn('model_type', " . MediaUse::class . '::morphTypes($record))->where(\'model_id\', $record->getKey())->get()',
            ],
            // The scheduler has nobody signed in. The weekly message about slow pages covers every site and goes only to
            // administrators of every site, which SlowPagesEmailTest proves. Site health itself lists one chosen site.
            'packages/admin/src/Actions/SlowPages/SendSlowPagesEmailAction.php' => [
                'sentThisWeek|' . SlowPageDay::class . "::query()->where('reported_at', '>', " . CarbonImmutable::class . '::now()->getTimestamp() - self::PAUSE_SECONDS)->exists()',
                'lastReported|' . SlowPageDay::class . '::query()->whereIn(\'subject_key\', $keys)->whereNotNull(\'reported_ms\')->orderBy(\'id\')->pluck(\'reported_ms\', \'subject_key\')',
                'remember|' . SlowPageDay::class . '::query()->where(\'subject_key\', $page->key)->where(\'day\', \'>=\', ' . SlowPageDay::class . '::windowStart())->update([\'reported_ms\' => $milliseconds, ...$reportedAt === null ? [] : [\'reported_at\' => $reportedAt]])',
            ],
            // The words were read through SiteAccess in the lines before, for one record of the person's own site. What is recorded
            // on a language that was taken away is asked for by their numbers. ActivityHistoryRelationManagerTest proves it.
            'packages/admin/src/Filament/RelationManagers/ActivityHistoryRelationManager.php' => [
                'newest|' . Activity::class . "::query()->where('subject_type', (new " . Translation::class . "())->getMorphClass())->whereIn('subject_id', \$words->keys())",
            ],
            // An upgrade has nobody signed in. It needs to know whether the install has, or had, more than one site, and who holds a role that names none.
            'packages/admin/src/Support/Upgrade/GiveSiteToRolesStoredWithoutOneStep.php' => [
                'onlySite|' . Site::class . '::query()->withTrashed()->limit(2)->get()',
                'activity|$model::query()',
                'roleRows|' . DB::class . '::table($this->pivot())->whereIn(\'model_type\', $user instanceof ' . Model::class . ' ? array_values(array_unique([$user::class, $user->getMorphClass()])) : [])',
                // Only the people peopleToMend() found, read again without those in the bin, to give them the site and log it.
                'run|$this->userModel()?->newQuery()->whereKey($ids)->get()',
            ],
            // Health counts people whose role names no site as well, whom no site would show. It returns numbers, never people,
            // and Site Health shows them only to somebody who looks after every site.
            'packages/admin/src/Support/Users/PeopleWhoCannotWork.php' => [
                'count|$userModel::query()',
            ],
            // The scheduler has nobody signed in and publishes the due drafts of every site. Each one is published as the person
            // who set its date, whose right to publish that page on its site is checked again first.
            'packages/admin/src/Actions/Pages/PublishDuePageDraftsAction.php' => [
                'handle|' . PageDraft::class . "::query()->whereNotNull('goes_live_at')->where('goes_live_at', '<=', now())->oldest('goes_live_at')->orderBy('id')->pluck('id')",
                'handle|' . PageDraft::class . '::query()->with(\'scheduledBy\')->find($id)',
                'recordOf|$class::query()->withoutGlobalScope(' . SoftDeletingScope::class . '::class)->find($draft->record_id)',
                'stop|' . PageDraft::class . '::query()->whereKey($draft->getKey())->where(\'revision\', $draft->revision)->where(\'goes_live_at\', $draft->goes_live_at)->update([\'goes_live_at\' => null, \'scheduled_by\' => null])',
            ],
            'packages/admin/src/Support/PageDrafts/PageFormDraftPart.php' => [
                // Publishing has locked this page after checking the person may update it; its translations belong only to that page morph/key.
                'savedAt|$record->translations()->latest(\'updated_at\')->lockForUpdate()->first()?->getAttribute(\'updated_at\')',
            ],
            // Livewire's own request handler, which happens to be called update. No model is involved.
            'packages/admin/src/Support/Livewire/ContainedHandleComponents.php' => [
                'update|parent::update($snapshot, $updates, $calls)',
            ],
            // Language matching uses only Page morph owners selected by the caller's
            // explicit SiteAccess boundary, preserving authorised non-live workspaces.
            // Generic Translation scoping would silently force the live Page scope.
            'packages/admin/src/Actions/Dashboard/ConstrainDashboardPageLanguageAction.php' => [
                'handle|' . Translation::class . '::query()',
            ],
            // Only the row of the one record the form has already opened for this person. It is locked, or hashed to see
            // whether it changed; none of its values reach a screen.
            'packages/admin/src/Support/Livewire/StoredRecord.php' => [
                'state|$record->newQueryWithoutScopes()->whereKey($record->getKey())->toBase()->first()',
                'lock|$record->newQueryWithoutScopes()->whereKey($record->getKey())->toBase()->lockForUpdate()->first([$record->getKeyName()])',
                // Compared with the record in hand, which gives yes or no.
                'isNewest|$record->newQueryWithoutScopes()->whereKey($record->getKey())->toBase()->first()',
            ],
            // Settings belong to the whole installation. Whoever sees their form reads who changed them, and when.
            'packages/admin/src/Support/Settings/SettingsSaves.php' => [
                'notes|' . ActivityLogCompat::class . '::activityModelClass()::query()',
            ],
            // Workspace preferences belong to an authenticatable actor, not site content.
            // Keep the host model's connection and global scopes, and restrict every
            // read/update to that actor's primary key; available() rejects other models.
            // The shared findings store is keyed by the site ids the calling report or tile already scoped through SiteAccess.
            'packages/admin/src/Support/Pages/AutomaticPageAddress.php' => [
                // Only a free number leaves this query. Jobs with nobody signed in use it too, and a scoped read would then offer a taken address.
                'numbered|' . Translation::class . '::query()->when($languageId !== null, fn($query) => $query->where(\'language_id\', $languageId))->where(\'meta->slug\', \'like\', $word . \'-%\')->toBase()->pluck(\'meta\')->map(static fn(mixed $meta): mixed => data_get(json_decode((string) $meta, true), \'slug\'))->flip()',
            ],
            'packages/admin/src/Support/Reports/ReportFindingStore.php' => [
                'replace|' . DB::class . '::table(self::slicesTable())->upsert([[\'slice_key\' => $this->sliceKey($category, $siteId), \'site_id\' => $siteId, \'category\' => $category->value, \'refreshed_at\' => $now]], [\'slice_key\'], [\'refreshed_at\'])',
                'replace|' . DB::class . '::table(self::table())->where(\'category\', $category->value)->when($siteId === null, fn($query) => $query->whereNull(\'site_id\'), fn($query) => $query->where(\'site_id\', $siteId))->delete()',
                'replace|' . DB::class . '::table(self::table())->insert($chunk)',
                'refreshedAt|' . DB::class . '::table(self::slicesTable())->where(\'slice_key\', $this->sliceKey($category, $siteId))->value(\'refreshed_at\')',
                'oldestRefresh|' . DB::class . '::table(self::slicesTable())->when($siteIds !== null, fn($query) => $query->where(fn($inner) => $inner->whereIn(\'site_id\', $siteIds)->orWhereNull(\'site_id\')))->min(\'refreshed_at\')',
                'read|' . DB::class . '::table(self::table())',
            ],
            // The person opens this link signed out. The query locks the one account the link was made for, by its own key,
            // and nothing of it is shown.
            'packages/admin/src/Actions/Auth/ConfirmAddressAction.php' => [
                'handle|$person->newQuery()->lockForUpdate()->find($person->getKey())',
            ],
            // The last-super-admin guard must count super admins across the whole installation:
            // scoping it to the actor's sites would miss super admins out of their reach.
            'packages/admin/src/Support/Users/SuperAdminProtection.php' => [
                'superAdminKeys|$model->newQuery()->whereIn($model->getQualifiedKeyName(), $holders)->pluck($model->getKeyName())->map(fn(mixed $key): string => (string) $key)->values()',
            ],
            'packages/admin/src/Support/Workspace/AdminWorkspacePreferenceStore.php' => [
                'dashboardScope|$actor->newQuery()->whereKey($actor->getKey())->value(self::COLUMN)',
                'dashboardAdvisoryDecision|$actor->newQuery()->whereKey($actor->getKey())->value(self::COLUMN)',
                'dashboardRecoveryState|$actor->newQuery()->whereKey($actor->getKey())->value(self::COLUMN)',
                'dashboardLayout|$actor->newQuery()->whereKey($actor->getKey())->value(self::COLUMN)',
                'dashboardOptions|$actor->newQuery()->whereKey($actor->getKey())->value(self::COLUMN)',
                'firstRunChecklistHidden|$actor->newQuery()->whereKey($actor->getKey())->value(self::COLUMN)',
                'merge|$actor->newQuery()->whereKey($actor->getKey())',
            ],
            // Whether somebody looks after every site shows only against all the sites there are, the ones they may not see
            // included. Only the keys are read, each site is then asked about for that person, and the answer is yes or no.
            'packages/admin/src/Support/Permissions/InstallationRights.php' => ['countFor|' . Site::class . "::query()->get(['id'])"],
            // Existence only, to tell a deleted site from a site the owner may not import into; the
            // permission check then runs in that site's permission scope.
            'packages/admin/src/Actions/Transfers/EnsureImportOwnerAdmittedAction.php' => ['handle|' . Site::class . '::query()->whereKey((int) $siteId)->exists()'],
            // The No credit added tile and filter narrow a media query the caller has already scoped with
            // SiteAccess; the translations relation only reads that file's own credit.
            'packages/admin/src/Filament/Resources/Media/Tables/MediaTable.php' => [
                'whereMissingCredit|$query->whereDoesntHave(\'translations\', fn(Illuminate\\Database\\Eloquent\\Builder $translations): Illuminate\\Database\\Eloquent\\Builder => $translations->whereNotNull(\'meta->credit\')->where(\'meta->credit\', \'!=\', \'\'))',
            ],
            // Compensation checks the captured primary key for any surviving owner,
            // including a trashed row or an owner outside the actor's current grants.
            // Scoping this existence check could delete another site's live files.
            // Whether a file is in use is a question about every site, so a picture another site shows is never deleted.
            // Places this person may not open are only counted: SiteAccess::canUseRecord() decides what is named.
            'packages/admin/src/Actions/Media/DeleteMediaAction.php' => [
                'handle|' . Media::class . '::query()->withoutGlobalScopes()->lockForUpdate()->whereKey($media->getKey())->first()',
            ],
            'packages/admin/src/Support/Media/MediaUseFinder.php' => [
                'primeAll|' . Media::class . '::query()->withoutGlobalScopes()->get()',
                'holders|' . AssetAttachment::class . '::query()->withoutGlobalScopes()->where(\'asset_type\', $media->getMorphClass())->where(\'asset_id\', (string) $media->getKey())->toBase()->get([\'related_type\', \'related_id\'])',
                'holders|' . PagePropertyValue::class . '::query()->withoutGlobalScopes()->where(\'media_id\', $media->getKey())->distinct()->pluck(\'page_id\')',
                'holders|' . TermPropertyValue::class . '::query()->withoutGlobalScopes()->where(\'media_id\', $media->getKey())->distinct()->pluck(\'term_id\')',
                'holders|' . ContentGraphEdge::class . "::query()->withoutGlobalScopes()->whereIn('target_type', " . MediaUse::class . '::morphTypes($media))->where(\'target_id\', $media->getKey())->toBase()->get([\'source_type\', \'source_id\'])',
                'records|$model->newQueryWithoutScopes()->whereKey($some)->get()',
            ],
            'packages/admin/src/Actions/Media/UploadSiteMediaAction.php' => ['cleanAttempt|' . Media::class . '::query()->withTrashed()->useWritePdo()->whereKey($attempt->mediaId)->exists()'],
            // Not a query: the text box's own reader of what is typed, which holds no records.
            'packages/admin/src/Support/Editor/StoredHtml/StoredHtmlStateCast.php' => [
                'get|parent::get($state)',
                'get|parent::get(' . StoredHtmlDocument::class . '::loosen($state, keepsDefaults: true))',
                'html|parent::get(' . StoredHtmlDocument::class . '::loosen($document))',
            ],
            // Filament's navigation manager, not a model query: the override reads
            // the parent's registered groups before regrouping them.
            'packages/admin/src/Support/Navigation/WorkspaceNavigationManager.php' => ['get|parent::get()'],
            // Filament's list of panels and the router's list of routes, neither of which is a query.
            'packages/admin/src/Support/Panels/LatePanelRegistry.php' => [
                'getDefault|parent::getDefault()',
                'get|parent::get($id, $isStrict)',
                'all|parent::all()',
            ],
            'packages/admin/src/Support/ProvenanceRouteCollection.php' => ['get|parent::get($method)'],
            // Installation readiness is global; an actor with no site grants
            // must not be offered installation for an already installed CMS.
            // Says only that a colour reaches another site as well, never which; a site the person cannot open changes too.
            'packages/admin/src/Filament/Pages/GuidedSetup.php' => ['colourHelp|' . Site::class . '::query()->whereKeyNot($this->site()->getKey())->whereRelation(\'theme\', \'key\', $themeKey)->exists()'],
            'packages/admin/src/Filament/Pages/CapellDashboard.php' => ['getWidgets|' . Site::class . '::query()->exists()', 'dashboardEnum|' . Site::class . '::query()->exists()'],
            'packages/admin/src/Filament/Resources/Pages/Pages/CreatePage.php' => [
                'mount|' . Site::class . '::query()->exists()',
                // Filament's Livewire hydrate hook, not Model::hydrate(): it re-authorises the create page on every update.
                'hydrate|parent::hydrate()',
            ],
            // The status panel authorises the record through its registered view
            // policy instead of SiteAccess: a shared (no-site) record that a
            // package policy allows for a site editor must stay reachable, and a
            // model with no policy is refused.
            'packages/admin/src/Filament/Livewire/PublishStatusPanel.php' => ['record|$class::query()->findOrFail($this->recordId)'],
            // Theme settings are installation-wide. Purging only the saving
            // actor's sites would retain stale public output on every other site.
            // A theme's look is shared by every site that uses it; only the cache keys of the sites are read, and nothing is shown.
            'packages/admin/src/Actions/Themes/SaveChosenThemeLookAction.php' => ['allSiteSurrogateKeys|' . Site::class . '::query()->pluck(\'id\')->map(fn(int $siteId): string => \'site-\' . $siteId)->all()'],
            'packages/admin/src/Filament/Pages/SettingsPage.php' => ['allSiteSurrogateKeys|' . Site::class . '::query()->pluck(\'id\')->map(fn(int $siteId): string => \'site-\' . $siteId)->all()'],
            // Permission definitions, users and role pivots are installation-wide.
            'packages/admin/src/Filament/Actions/Site/ManageSitePermissionsAction.php' => ['assignmentsFor|' . DB::class . '::table($modelHasRolesTable)->where($teamColumn, $site->getKey())->whereIn(\'model_type\', $modelTypes)->orderBy(\'model_id\')->get([\'model_id\', \'role_id\'])', 'assignmentsFor|$userModel::query()->whereKey($userIds)->pluck(\'id\')->map(fn(mixed $userId): int => (int) $userId)->all()'],
            // Accounts have no site. Who may publish a page is read from the roles held on that page's own
            // site or on every site, whoever is asking, and each person found is then asked the publish policy.
            'packages/admin/src/Actions/Publishing/FindPagePublishersAction.php' => [
                'handle|$model::query()->findMany($this->candidateIds((new $model())->getMorphClass(), $siteId))',
                'holders|' . DB::class . '::table(config()->string(\'permission.table_names.\' . $table, $table))->where(\'model_type\', $morphClass)',
            ],
            // Accounts have no site. The words a person typed are compared with the names of whoever works on their own sites,
            // or on every site, to take those names out of a message that may become public. No name is shown.
            'packages/admin/src/Actions/ProblemReports/ResolveSiteWordsAction.php' => [
                'peopleNamedIn|$actor->newQuery()',
                'holders|' . DB::class . '::table($pivot)',
            ],
            // In an application's own panel Capell keeps who holds which role in one table of its own. The lookup by role
            // takes the site as an argument, and is asked by jobs and notifications that act for nobody.
            'packages/admin/src/Support/Embedded/CapellPeople.php' => [
                'query|' . RoleAssignment::class . "::query()->whereIn('assignable_type', " . HostUserType::class . '::namesFor($person))',
                // Accounts with developer tools and no role have no site to start from. Only Capell's owner is shown them.
                'withDeveloperToolsOnly|$person->newQuery()->where(' . DeveloperTools::class . '::COLUMN, true)->orderBy($person->getQualifiedKeyName())->get()',
                'query|$person->newQuery()->whereKey($holders->distinct()->pluck(\'assignable_id\')->all())->orderBy($person->getQualifiedKeyName())',
            ],
            // The one origin of the people screen's list, narrowed in the next statement to the actor's own sites.
            'packages/admin/src/Support/Users/CapellRoleRules.php' => ['visibleTo|' . RoleAssignment::class . '::query()->whereIn(\'template\', $known)->whereIn(\'assignable_type\', ' . HostUserType::class . '::namesFor($actor))'],
            // Locks one role the caller was already allowed to change, by its own key.
            // The second asks only whether the same person holds a role on any site at all, to know whether the last one went.
            'packages/admin/src/Actions/Embedded/ChangeCapellRoleAction.php' => [
                'handle|' . RoleAssignment::class . '::query()->lockForUpdate()->find($assignment->getKey())',
                'switchDeveloperToolsOffWithTheLastRole|' . RoleAssignment::class . "::query()->whereIn('assignable_type', " . HostUserType::class . "::namesFor(\$person))->where('assignable_id', (string) \$person->getKey())->lockForUpdate()->first()",
            ],
            // An installation-wide health check that counts rows and reads none.
            'packages/admin/src/Support/Permissions/RowsUnderEarlierUserName.php' => ['counts|' . DB::class . '::table($table)'],
            // Accounts are installation-wide. This is the one origin of the picker and
            // attach queries; SiteUserVisibility narrows it to the actor's reach.
            'packages/admin/src/Support/Users/SiteUserVisibility.php' => ['root|(new $userModel())->newQuery()'],
            // Users have no site column. With permission teams on, SiteUserVisibility narrows the names to
            // people the actor can see in Users; with teams off every role is installation-wide, so the
            // install's own administrators are the people the error page exists to name.
            'packages/admin/src/Filament/Pages/AdminProblemPage.php' => ['administratorNames|$user->newQuery()'],
            // Asks whether the one account the actor was just allowed to delete is still there.
            'packages/admin/src/Filament/Components/Forms/UserSelect.php' => ['setUp|$this->userModel()::query()->whereKey($value)->value(\'name\')', 'userQuery|$this->userModel()::query()->limit(10)'],
            // Role and permission definitions are installation-wide provisioning for
            // the acting guard; they hold no site content.
            'packages/admin/src/Actions/GrantDeclaredPermissionRolesAction.php' => [
                'handle|' . DB::class . '::table($table)->where(\'guard_name\', $guard)->pluck(\'package\', \'permission\')->all()',
                'handle|' . DB::class . '::table($table)->insert([\'package\' => $package, \'permission\' => $permission->key, \'guard_name\' => $guard, \'granted_at\' => now()])',
                'handle|' . DB::class . '::table($table)->where(\'guard_name\', $guard)->pluck(\'granted_at\', \'permission\')->all()',
                'handle|' . Utils::class . '::getPermissionModel()::query()->where(\'guard_name\', $guard)->get()->pluck(\'created_at\', \'name\')->all()',
                'role|' . Utils::class . '::getRoleModel()::query()->where(\'name\', $name)->where(\'guard_name\', $guard)->get()',
                'recordRoleGrant|' . DB::class . '::table($table)->insertOrIgnore([\'permission\' => $permission, \'guard_name\' => $guard, \'role_name\' => $roleName, \'granted_at\' => now()])',
            ],
            'packages/admin/src/Actions/GrantAdministratorPackageDefaultsAction.php' => [
                'handle|' . Utils::class . '::getPermissionModel()::query()->where(\'guard_name\', $guard)->whereIn(\'name\', array_keys($shipped))->get()->pluck(\'created_at\', \'name\')->all()',
                'give|' . DB::class . '::table($recordTable)->where(\'guard_name\', $guard)->where(\'role_name\', $roleName)->pluck(\'permission\')->all()',
                'give|' . DB::class . '::table($recordTable)->insertOrIgnore([\'permission\' => $permission, \'guard_name\' => $guard, \'role_name\' => $roleName, \'granted_at\' => now()])',
                'role|' . Utils::class . '::getRoleModel()::query()->where(\'name\', $name)->where(\'guard_name\', $guard)->get()',
                'give|' . Utils::class . '::getPermissionModel()::query()->where(\'guard_name\', $guard)->whereIn(\'name\', $permissions)->get()->pluck(\'created_at\', \'name\')->all()',
            ],
            'packages/admin/src/Actions/GrantCapellDefaultRolePermissionsAction.php' => [
                'recordGiven|' . DB::class . '::table($table)->insertOrIgnore(array_map(fn(string $name): array => [\'permission\' => $name, \'guard_name\' => $guard, \'role_name\' => $this->roleName($roleKey), \'granted_at\' => now()], $permissionNames))',
                'forgetLostPermissions|' . DB::class . '::table($table)->where(\'guard_name\', $guard)->where(\'role_name\', $role->name)->whereIn(\'permission\', $forgotten)->delete()',
                'recorded|' . DB::class . '::table($table)->where(\'guard_name\', $role->guard_name)->where(\'role_name\', $role->name)->pluck(\'permission\')->map(strval(...))->all()',
            ],
            // Changes to one role definition, read by the upgrade and shown to nobody. The second asks only when the log starts.
            'packages/admin/src/Support/Permissions/RoleChangeHistory.php' => [
                'of|$activity->newQuery()->whereIn(\'subject_type\', array_values(array_unique([$role::class, $role->getMorphClass(), ' . Role::class . '::class])))->where(\'subject_id\', $role->getKey())->orderBy($activity->getKeyName())->cursor()',
                'silentBefore|$activity->newQuery()->orderBy($activity->getKeyName())->first()',
            ],
            'packages/admin/src/Actions/Shield/ResolvePackagePermissionsHeldByRoleAction.php' => [
                'fromPackages|' . DB::class . '::table($table)->where(\'guard_name\', $role->guard_name)->whereIn(\'role_name\', $names)->pluck(\'permission\')->all()',
            ],
            'packages/admin/src/Actions/AssignPermissionsToRole.php' => [
                'grantSuperAdminPermissions|$permissionModel::query()->where(\'guard_name\', $guardName)->whereIn(\'name\', $permissions)->pluck($this->modelKeyName($permissionModel))->all()',
                'grantSuperAdminPermissions|' . Utils::class . "::getRoleModel()::firstOrCreate(['name' => " . Utils::class . '::getSuperAdminName(), \'guard_name\' => $guardName, ' . Utils::class . '::getTenantModelForeignKey() => $tenantId])->permissions()->syncWithoutDetaching($permissionIds)',
                'grantSuperAdminPermissions|' . Utils::class . '::getRoleModel()::firstOrCreate($attributes)->permissions()->syncWithoutDetaching($permissionIds)',
                'createPermissions|' . Utils::class . '::getPermissionModel()::firstOrCreate([\'name\' => $permission, \'guard_name\' => $guardName])->name',
                // Shield tenant enumeration assigns global permissions; it returns
                // no site content and is a system provisioning operation.
                'grantSuperAdminPermissions|$tenantModel::query()->pluck($this->modelKeyName($tenantModel))',
            ],
            'packages/admin/src/Actions/Diagnostics/CheckAdminPanelAccessAction.php' => ['handle|$userModel::query()->limit(250)->get()->all()', 'handle|$roleModel::query()->where(\'name\', $roleName)->where(\'guard_name\', $guard)->pluck($rolePrototype->getKeyName())', 'handle|' . DB::class . '::table($pivotTable)->whereIn(\'role_id\', $roleIds)->where(\'model_type\', $userMorphType)->count()',
                // Inside a host's panel the doctor counts the people given a Capell role, on any site.
                'embeddedAccess|' . RoleAssignment::class . "::query()->whereIn('assignable_type', " . HostUserType::class . '::namesFor($userPrototype))->distinct()->limit(250)->pluck(\'assignable_id\')->all()',
                'embeddedAccess|$userPrototype->newQuery()->whereKey($holders)->get()',
            ],
            // Reads only which site the opened record is on; the answer is dropped unless the person has a role there.
            'packages/admin/src/Support/SitePermissionScopeResolver.php' => [
                'openedRecordSiteId|$model::query()->withoutGlobalScopes()->where($resource::getRecordRouteKeyName() ?? (new $model())->getRouteKeyName(), $key)->first()',
            ],
            // This authorised provisioning transaction locks its selected site, then
            // diffs only configured user morphs. Unrelated model pivots stay intact.
            'packages/admin/src/Actions/Sites/SyncSitePermissionsAction.php' => [
                // Only the people this change has just given a role: review() found them and checked that the actor may give it to them.
                'letIntoTheAdmin|$this->userModelClass()::query()->whereKey($userIds)->get()',
                'synchronise|$site->newQuery()->whereKey($site->getKey())->lockForUpdate()->firstOrFail()',
                'reconcileRows|' . DB::class . '::table($table)->where($teamColumn, $site->getKey())->where(\'model_type\', $row[\'model_type\'])->where(\'model_id\', $row[\'model_id\'])->where(\'role_id\', $row[\'role_id\'])->delete()',
                'reconcileRows|' . DB::class . '::table($table)->insert([...$row, $teamColumn => $site->getKey()])',
                'review|$userModel::query()->whereKey($userIds)->when($lock, fn($query) => $query->lockForUpdate())->get()->keyBy(fn(\Illuminate\Foundation\Auth\User $user): int => (int) $user->getKey())',
                'currentRows|' . DB::class . '::table($this->modelHasRolesTable())->where($this->teamColumn(), $site->getKey())->whereIn(\'model_type\', array_values(array_unique([$userModel, (new $userModel())->getMorphClass()])))->when($onlyUserId !== null, fn($query) => $query->where(\'model_id\', $onlyUserId))->orderBy(\'model_id\')->orderBy(\'role_id\')->orderBy(\'model_type\')->when($lock, fn($query) => $query->lockForUpdate())->get([\'model_id\', \'role_id\', \'model_type\'])->map(fn(object $row): array => [\'model_id\' => (int) $row->model_id, \'role_id\' => (int) $row->role_id, \'model_type\' => (string) $row->model_type])->all()',
            ],
            'packages/admin/src/Support/HeaderNavigation/HeaderNavigationAccessResolver.php' => ['roleIdsForSite|' . DB::class . '::table($modelHasRolesTable)->where(\'model_type\', $actor->getMorphClass())->where(\'model_id\', $actor->getKey())->where(function (\Illuminate\Database\Query\Builder $query) use ($teamColumn, $siteId): void {
    $query->whereNull($teamColumn)->orWhere($teamColumn, $siteId);
})->pluck(\'role_id\')'],
            // User preferences and operation notification recipients are global
            // user data, not CMS records owned by a local site.
            'packages/admin/src/Actions/Notifications/ResolveDefaultPackageOperationRecipientsAction.php' => ['handle|$model->newQuery()->orderBy($model->qualifyColumn($model->getKeyName()))'],
            // Email addresses identify one account across every site, so the invitation
            // duplicate check must see every user.
            'packages/admin/src/Actions/Users/InviteUserAction.php' => [
                'emailIsTaken|$userModel::query()->whereRaw(\'LOWER(email) = ?\', [mb_strtolower(trim($email))])->exists()',
                // Handed straight to SiteUserVisibility::scope(), which keeps only the people the inviter can see.
                'maySeeAccount|$userModel::query()->whereRaw(\'LOWER(email) = ?\', [mb_strtolower(trim($email))])',
            ],
            // Sign-in link tokens belong to an account, not to a site.
            'packages/admin/src/Actions/Auth/IssueAdminLoginLinkAction.php' => ['handle|' . DB::class . '::table(' . AdminLoginLinks::class . '::table())->upsert([[\'user_id\' => $userId, \'token_hash\' => ' . AdminLoginLinks::class . '::hashToken($token), \'password_fingerprint\' => ' . AdminLoginLinks::class . '::passwordFingerprint($user), \'expires_at\' => $expiresAt, \'created_at\' => now()]], [\'user_id\'], [\'token_hash\', \'password_fingerprint\', \'expires_at\', \'created_at\'])'],
            'packages/admin/src/Actions/Auth/RedeemAdminLoginLinkAction.php' => ['handle|' . DB::class . '::table(' . AdminLoginLinks::class . '::table())', 'forget|' . DB::class . '::table(' . AdminLoginLinks::class . '::table())->where(\'user_id\', $userId)->where(\'token_hash\', $tokenHash)->delete()'],
            // Invitation tokens belong to an account, not to a site.
            'packages/admin/src/Support/Users/InvitationPasswordBroker.php' => ['hasPendingInvitation|' . DB::class . '::table(self::table())->where(\'email\', $user->getEmailForPasswordReset())->exists()', 'revoke|' . DB::class . '::table($table)->where(\'email\', $user->getEmailForPasswordReset())->delete()', 'pendingEmailsQuery|' . DB::class . '::table($table)->selectRaw(\'lower(email) as email\')'],
            'packages/admin/src/Actions/Users/ResendUserInvitationAction.php' => [
                // One invited person's own roles and the sites they hold them on, for their email and to check
                // that the sender may give each of them; the policy check on that person comes first.
                'roleRows|' . DB::class . '::table((string) config(\'permission.table_names.model_has_roles\', \'model_has_roles\'))->whereIn(\'model_type\', array_values(array_unique([$user::class, $user->getMorphClass()])))->where(\'model_id\', $user->getKey())',
            ],
            'packages/admin/src/Actions/Users/ResolveAdminLocaleForUserAction.php' => ['handle|$user->newQuery()->whereKey($user->getKey())->value(\'preferred_admin_language_id\')'],
            // The Person filter names only accounts that caused activity the actor can already see:
            // the ids come from SiteAccess::current()->query(Activity::class).
            'packages/admin/src/Filament/Resources/Activities/Tables/ActivitiesTable.php' => ['personOptions|$userModel::query()->whereKey($ids)->orderBy(\'name\')->pluck(\'name\', (new $userModel())->getKeyName())->all()'],
            // Narrows a page query the Pages list has already scoped to the actor's sites; the
            // translation check only reads those pages' own translations.
            'packages/admin/src/Actions/Pages/ScopePagesNeedingAttentionAction.php' => ['handle|$query->orWhereHas(\'translations\', static fn(Illuminate\Contracts\Database\Eloquent\Builder $translation): Illuminate\Contracts\Database\Eloquent\Builder => $translation->where(static fn(Illuminate\Contracts\Database\Eloquent\Builder $meta): Illuminate\Contracts\Database\Eloquent\Builder => $meta->whereNull(\'meta->description\')->orWhere(\'meta->description\', \'\')))'],
            'packages/admin/src/Actions/Users/ResolvePreferredAdminLanguageIdAction.php' => ['handle|$user->newQuery()->whereKey($user->getKey())->value(\'preferred_admin_language_id\')'],
            'packages/marketplace/src/Actions/ResolveMarketplaceInstallAttemptUserAction.php' => ['handle|$user->newQuery()->whereKey($attempt->user_id)->first()'],
            // Language definitions are global metadata, including a host override.
            'packages/admin/src/Filament/Components/Forms/Page/TitleWithSlugInput.php' => ['makeForContext|resolve(' . Language::class . '::class)::query()->find($languageId)'],
            'packages/admin/src/Support/Loader/LanguageLoader.php' => [
                'all|$model::query()->ordered()->get()',
                'getDefault|$model::getDefault()',
                'total|$model::query()->enabled()->count()',
                // The query returns global Language definitions only; no site record, content or usage count is exposed.
                'languages|' . Language::class . ("::query()->whereRelation('sites', " . TableName::class . '::resolve(\'sites\') . \'.id\', $siteId)->enabled()->ordered()->get()'),
            ],
            // Global existence checks prevent deleting still-referenced definitions.
            // Their notification counts are separately scoped through SiteAccess.
            'packages/admin/src/Filament/Concerns/Validate/LanguageValidation.php' => [
                'validateDelete|$record->sites()->exists()',
                'validateDelete|$record->sitesLanguage()->exists()',
            ],
            'packages/admin/src/Filament/Concerns/Validate/LayoutValidation.php' => ['validateDelete|$record->pages()->exists()'],
            'packages/admin/src/Filament/Concerns/Validate/PageValidation.php' => ['validateDelete|$record->canonicalPages()->exists()'],
            'packages/admin/src/Filament/Concerns/Validate/ThemeValidation.php' => ['validateDelete|$record->sites()->exists()'],
            // An unused legacy theme is an installation-wide classification, with
            // no foreign usage count or foreign record exposed to the actor.
            'packages/admin/src/Actions/Themes/ResolveThemeLibraryAction.php' => ['isUnusedLegacyFoundationTheme|$theme->sites()->exists()'],
            // Advisory snapshots and dismissals describe installed software, not sites.
            'packages/admin/src/Filament/Pages/UpgradePage.php' => ['dismissNotice|' . DB::class . ('::table(' . TableName::class . '::resolve(self::UPDATE_NOTICE_DISMISSALS_TABLE))->updateOrInsert([\'user_id\' => $userId, \'notice_id\' => $this->noticeId($notice)], [\'dismissed_until\' => null, \'updated_at\' => now(), \'created_at\' => now()])'), 'dismissedNoticeIds|' . DB::class . ('::table(' . TableName::class . '::resolve(self::UPDATE_NOTICE_DISMISSALS_TABLE))->where(\'user_id\', $userId)->where(function (\Illuminate\Database\Query\Builder $query): void {
    $query->whereNull(\'dismissed_until\')->orWhere(\'dismissed_until\', \'>\', now());
})->pluck(\'notice_id\')->filter(fn(mixed $noticeId): bool => is_string($noticeId) && $noticeId !== \'\')->mapWithKeys(fn(string $noticeId): array => [$noticeId => true])->all()')],
            'packages/admin/src/Filament/Widgets/Dashboard/UpdateAdvisoryFilamentWidget.php' => ['criticalSecurityAdvisories|' . DB::class . ('::table(' . TableName::class . "::resolve(self::UPDATE_ADVISORY_SNAPSHOTS_TABLE))->latest('checked_at')->first()")],
            'packages/admin/src/Actions/Upgrade/ReadLatestUpgradeSnapshotAction.php' => ['handle|' . DB::class . ('::table(' . TableName::class . "::resolve(self::UPDATE_ADVISORY_SNAPSHOTS_TABLE))->latest('checked_at')->first()")],
            'packages/admin/src/Actions/Upgrade/RecordUpgradeSnapshotAction.php' => ['handle|' . DB::class . ('::table(' . TableName::class . '::resolve(self::UPDATE_ADVISORY_SNAPSHOTS_TABLE))->insert([\'source\' => $source, \'checked_at\' => now(), \'capell_version\' => $capellVersion ?? ') . CapellCore::class . "::getInstalledPrettyVersion('capell-app/capell'), 'updates' => " . JsonCodec::class . '::encode($updates), \'advisories\' => ' . JsonCodec::class . '::encode($advisories), \'metadata\' => ' . JsonCodec::class . '::encode($metadata), \'created_at\' => now(), \'updated_at\' => now()])'],
            // pages() here is an extension registry or a helper returning an
            // already SiteAccess-scoped stream, rather than an Eloquent relation.
            'packages/admin/src/Filament/Plugin/CapellAdminPlugin.php' => ['register|' . CapellAdmin::class . '::getAdminSurfaceRegistry()->pages()', 'discoverInstalledPackageFilamentPages|' . CapellAdmin::class . '::getAdminSurfaceRegistry()->pages()'],
            'packages/admin/src/Actions/SyncCapellPermissionsAction.php' => ['handle|' . CapellAdmin::class . '::getAdminSurfaceRegistry()->pages()'],
            // These aggregate operations also serve setup/system callers. They
            // operate only on the supplied record (or newly created replica),
            // while Admin entry points authorise the record before calling them.
            'packages/admin/src/Actions/CreatePageAction.php' => ['handle|$pageModel::create(' . Arr::class . '::except($data, [\'translations\']))'],
            // Asked while an account email is prepared, also with nobody signed in: is this host one of the
            // installation's own active domains? Only the ports of that one host are read, and nothing is shown.
            'packages/admin/src/Support/Auth/AccountLinkAddress.php' => [
                'sitePorts|' . SiteDomain::class . '::query()->enabled()->where(\'domain\', $host)->whereHas(\'site\', static fn(' . Builder::class . ' $site): ' . Builder::class . ' => $site->where(\'status\', true))->pluck(\'port\')->map(static fn(mixed $port): ?int => is_numeric($port) ? (int) $port : null)->all()',
            ],
            // A language route must be unique across every site, so the collision
            // lookup deliberately ignores the editor's site access; the message
            // names the owning site only when the editor can access that site.
            'packages/admin/src/Actions/SetupSiteLanguageAction.php' => ['assertRouteIsFree|' . SiteDomain::class . "::query()->where('routing_identity', \$identity)->with('site')->first()"],
            'packages/admin/src/Filament/Resources/Sites/Pages/CreateSite.php' => ['createSiteDomainsFromState|$this->record->siteDomains()->exists()'],
            // Generic replication also serves system callers. This reload is
            // restricted to the supplied record's key; the Admin action's policy
            // authorises that record before invoking the aggregate operation.
            // The copy action has already authorised the page being copied. Only its own files, and those of its
            // translations, are read, and they are written to the new copy.
            'packages/admin/src/Actions/ReplicatePageAction.php' => [
                'copyMedia|$from->media()->with(\'translations\')->get()',
                'copyMedia|$picture->translations',
                'copyMedia|$own->translations()->save($words->replicate())',
            ],
            'packages/admin/src/Actions/ReplicateModelAction.php' => ['handle|$className::findOrFail($record->getKey())'],
            'packages/admin/src/Actions/CheckTranslationCompletenessAction.php' => ['getDefaultTranslation|$translatable->translations()->getQuery()'],
            'packages/admin/src/Actions/Publishing/BuildPublishReadinessAction.php' => ['blockers|$record->translations()->exists()', 'blockers|$record->pageUrls()->enabled()->exists()', 'blockers|$record->layout()->exists()'],
            // Metadata synchronisation is bounded by the edited media morph/key;
            // the same helper supports non-interactive media setup.
            'packages/admin/src/Actions/Media/UpdateMediaAction.php' => ['syncLocalizedMetadata|' . Translation::class . '::query()->updateOrCreate([\'language_id\' => $languageId, \'translatable_type\' => $media->getMorphClass(), \'translatable_id\' => $media->getKey()], [\'title\' => $translationData[\'title\'] ?? null, \'meta\' => $meta])'],
            // Batch upload details write the default-language translation of
            // media already scoped by scopeMedia and authorised with Gate::allows('update').
            'packages/admin/src/Actions/Media/ApplyMediaBatchMetadataAction.php' => ['handle|$media->translations()->firstOrNew([\'language_id\' => $languageId])'],
            // Private staged media is deliberately deleted by its exact key
            // inside the replacement transaction, before it has a CMS owner.
            'packages/admin/src/Actions/ReplaceMediaFileAction.php' => [
                'handle|$staged->newQuery()->whereKey($staged->getKey())->forceDelete()',
                // The replacement action locks only the supplied, authorised media key; no other media row can be returned.
                'handle|$media->newQuery()->whereKey($media->getKey())->lockForUpdate()->firstOrFail()',
            ],
            // Redirect reconciliation is an aggregate operation; fresh descendant
            // bounds exclude unrelated IDs, and the Admin save authorises its root.
            'packages/admin/src/Actions/Pages/RecordDescendantUrlRedirectsAction.php' => ['handle|$request->page->newQuery()->whereDescendantOf($request->page->getKey())->whereKey(array_keys($acceptedUrls))->get()->filter(fn(\Illuminate\Database\Eloquent\Model $descendant): bool => $descendant instanceof \Capell\Core\Contracts\Pageable)->keyBy(fn(\Illuminate\Database\Eloquent\Model $descendant): int => (int) $descendant->getKey())', 'currentUrls|' . PageUrl::class . '::query()->where(\'pageable_type\', $morphClass)->whereIn(\'pageable_id\', $pageIds)->whereIn(\'language_id\', $languageIds)->where(fn(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder => $query->whereNull(\'type\')->orWhere(\'type\', \'!=\', ' . UrlTypeEnum::class . "::Redirect))->orderBy('id')->toBase()->get(['pageable_id', 'language_id', 'url'])"],
            // The invocation's actor/site and page have already been authorised;
            // this pivot read only acquires transaction locks, returning no content.
            'packages/admin/src/Support/Agent/AgentAdminToolInvocationService.php' => [
                // The settings repository table holds group payloads, not site-owned rows; the group was authorised upstream.
                'lockWriteTargets|' . DB::class . '::table((string) (config(\'settings.repositories.database.table\') ?: \'settings\'))->where(\'group\', (string) ($invocation->payload[\'group\'] ?? \'\'))->lockForUpdate()->get()',
                'lockWriteTargets|' . DB::class . ('::table(' . TableName::class . '::resolve(\'page_term\'))->where(\'page_id\', $pageId)->lockForUpdate()->get()')],
            'packages/admin/src/Actions/Pages/ResolvePageEditorProviderAction.php' => [
                // The caller found these pages through SiteAccess and shows them already; this only completes the same models, and
                // the translations answer whether a page has text of its own. Nothing read here is returned.
                'prepare|' . Collection::class . '::make($pages)->loadMissing([\'blueprint\', \'layout\', \'translations\'])',
            ],
            'packages/admin/src/Filament/Resources/Pages/PageResource.php' => [
                // Filament's parent global-search query is already SiteAccess-scoped; these relations only hydrate the pages it returns.
                'getGlobalSearchEloquentQuery|parent::getGlobalSearchEloquentQuery()->with([\'site:id,uuid,name,default,language_id,admin\', \'translations\', \'blueprint\', \'layout\', \'pageUrls\'])->withCount(\'pageUrls\')->when(static::hasPageHierarchy(), fn(Illuminate\Database\Eloquent\Builder $query): Illuminate\Database\Eloquent\Builder => $query->with(\'ancestors\')->withCount([\'children\' => fn(Illuminate\Database\Eloquent\Builder $query): Illuminate\Database\Eloquent\Builder => ' . SiteAccess::class . '::current()->scope($query)]))',
            ],
            'packages/admin/src/Filament/Resources/Sites/SiteResource.php' => [
                // Filament's parent global-search query is already SiteAccess-scoped; the translations only hydrate the sites it returns.
                "getGlobalSearchEloquentQuery|parent::getGlobalSearchEloquentQuery()->with('translations')",
            ],
            'packages/admin/src/Filament/Resources/Pages/Pages/EditPage.php' => [
                // Filament resolves and authorises this page; its translations belong only to that page morph/key.
                'pageTypeContentStructureUpdated|$this->record->translations',
                // This is the parent-page relation of the page already resolved through PageResource and authorised by Filament.
                'resolvePageRecord|$query->with([\'blueprint\', \'translations.language\'])',
                // Filament's Livewire hydrate hook, not Model::hydrate(): it re-authorises the editor on every update.
                'hydrate|parent::hydrate()',
            ],
            'packages/admin/src/Support/Pages/RecordSaves.php' => [
                // The page this calls it for has authorised this record; only when its own translations were saved, and by whom, is read.
                'since|$record->translations()->get()->all()',
                // The editor or its Publish panel has authorised this record; only the save time of its own translations is read.
                'savedAt|$record->translations()->latest(\'updated_at\')->first()?->getAttribute(\'updated_at\')',
                // The same authorised record; its own translations and the photos on it and them leave as a hash only.
                'state|$stored->translations()->orderBy(\'id\')->get()->all()',
                'state|$owner->media()->orderBy(\'id\')->pluck(\'order_column\', \'uuid\')->all()',
            ],
            'packages/admin/src/Filament/Resources/Pages/Tables/PagesTable.php' => [
                // Orders the scoped pages by the name of their own parent, which each row already shows; no row is added.
                'applyParentSort|$page->newQueryWithoutScopes()->from($page->getTable(), \'parent_page\')->select(\'parent_page.name\')->whereColumn(\'parent_page.id\', $page->qualifyColumn(\'parent_id\'))->limit(1)',
                // The caller supplies the scoped PageResource query; translation predicates stay correlated to those pages.
                'applyNameSearch|$query->whereLike(\'name\', sprintf(\'%%%s%%\', $search))->orWhereHas(\'translations\', fn(Illuminate\Contracts\Database\Eloquent\Builder $query): Illuminate\Contracts\Database\Eloquent\Builder => $query->whereLike(\'title\', sprintf(\'%%%s%%\', $search)))',
                // Only global language names/codes are returned; the site predicate selects definitions without returning site data.
                'getLanguageSearchResults|$query->whereHas(\'sites\', fn(Illuminate\Contracts\Database\Eloquent\Builder $query): Illuminate\Contracts\Database\Eloquent\Builder => $query->where(' . TableName::class . '::resolve(\'sites\') . \'.id\', $activeTabSiteId))',
                // PageResource supplies the SiteAccess-scoped page query; the translation filter stays correlated to each visible page.
                'applyFilterQuery|$query->whereHas(\'translations\', fn(Illuminate\Contracts\Database\Eloquent\Builder $query): Illuminate\Contracts\Database\Eloquent\Builder => $query->where(\'language_id\', (int) $languageId))',
                // PageResource supplies the SiteAccess-scoped page query; the translation filter stays correlated to each visible page.
                'applyMissingTranslationFilterQuery|$query->whereDoesntHave(\'translations\', fn(Illuminate\Contracts\Database\Eloquent\Builder $query): Illuminate\Contracts\Database\Eloquent\Builder => $query->where(\'language_id\', (int) $languageId)->where(fn(Illuminate\Contracts\Database\Eloquent\Builder $query): Illuminate\Contracts\Database\Eloquent\Builder => $query->where(\'title\', \'!=\', \'\')->orWhere(\'content\', \'!=\', \'\')))',
            ],
            'packages/admin/src/Filament/Resources/Sites/Tables/SitesTable.php' => [
                // SiteResource supplies the SiteAccess-scoped query; these counts and eager loads belong to each visible site.
                'configure|$query->with([\'creator\', \'editor\', \'language\', \'translations.language\', \'siteDomains.language\', \'blueprint\', \'theme.blueprint\'])->withCount([\'pages\', \'siteDomains\'])->withoutGlobalScopes([' . SoftDeletingScope::class . '::class])',
                // The filter modifies the scoped SiteResource query; its translation/domain predicates stay correlated to that site.
                'getTableFilters|$query->where(\'language_id\', $data[\'language_id\'])->orWhereHas(\'translations\', fn(Illuminate\Contracts\Database\Eloquent\Builder $query): Illuminate\Contracts\Database\Eloquent\Builder => $query->where(\'language_id\', $data[\'language_id\']))->orWhereHas(\'siteDomains\', fn(Illuminate\Contracts\Database\Eloquent\Builder $query): Illuminate\Contracts\Database\Eloquent\Builder => $query->where(\'language_id\', $data[\'language_id\']))',
            ],
            'packages/admin/src/Actions/Extensions/BuildExtensionOperationsSummaryAction.php' => [
                // Null/global and assigned affected_site_id values are filtered before alerts are read; actor changes invalidate the request cache.
                'healthAlerts|' . ExtensionHealthAlert::class . '::query()->when($siteIds !== null, fn(Illuminate\Database\Eloquent\Builder $query): Illuminate\Database\Eloquent\Builder => $query->where(fn(Illuminate\Database\Eloquent\Builder $query): Illuminate\Database\Eloquent\Builder => $query->whereNull(\'affected_site_id\')->orWhereIn(\'affected_site_id\', $siteIds)))->where(fn(Illuminate\Database\Eloquent\Builder $query) => $query->whereNull(\'expires_at\')->orWhere(\'expires_at\', \'>\', now()))->get()->groupBy(\'composer_name\')',
            ],
            'packages/admin/src/Actions/HeaderNavigation/SearchHeaderNavigationPagesAction.php' => [
                // The caller starts at SiteAccess::forActor; this nested search predicate stays correlated to its visible pages.
                'applySearchConstraint|$query->whereLike(' . TableName::class . '::resolve(\'pages\') . \'.name\', $like)->orWhereHas(\'translations\', fn(Illuminate\Contracts\Database\Eloquent\Builder $query): Illuminate\Contracts\Database\Eloquent\Builder => $query->whereLike(\'title\', $like)->orWhereLike(\'meta->slug\', $like))->orWhereHas(\'pageUrls\', fn(Illuminate\Contracts\Database\Eloquent\Builder $query): Illuminate\Contracts\Database\Eloquent\Builder => $query->whereLike(\'url\', $like))',
            ],
            'packages/admin/src/Actions/Themes/CreateAvailableThemeAction.php' => [
                // The receiver is a validated ThemeDefinitionData from the definition catalogue; assets are path strings, not a relation.
                'createTheme|$definition->assets',
            ],
            'packages/marketplace/src/Jobs/RecordMarketplaceWorkerHeartbeatJob.php' => [
                // The queue's own table, asked only whether this check already waits; no site content, name or count leaves the method.
                'isWaiting|' . DB::class . '::connection(config($connection . \'.connection\'))->table((string) config($connection . \'.table\', \'jobs\'))->where(\'queue\', ' . MarketplaceQueueWorkerCommand::class . "::queueName())->whereNull('reserved_at')->where('payload', 'like', '%' . class_basename(self::class) . '%')->exists()",
            ],
            'packages/marketplace/src/Filament/Widgets/ExtensionHealthAlertsFilamentWidget.php' => [
                // Null/global and assigned affected_site_id values are filtered before the critical-alert limit and read.
                'queryCriticalAlerts|' . ExtensionHealthAlert::class . '::query()->when($siteIds !== null, function (Illuminate\Database\Eloquent\Builder $query) use ($siteIds): void {
    $query->where(fn(Illuminate\Database\Eloquent\Builder $query): Illuminate\Database\Eloquent\Builder => $query->whereNull(\'affected_site_id\')->orWhereIn(\'affected_site_id\', $siteIds));
})->where(\'severity\', ' . ExtensionHealthAlertSeverity::class . '::Critical->value)->where(function (Illuminate\Database\Eloquent\Builder $query): void {
    $query->whereNull(\'expires_at\')->orWhere(\'expires_at\', \'>\', now());
})->where(function (Illuminate\Database\Eloquent\Builder $query) use ($extensionSlug, $composerName): void {
    $query->where(\'extension_slug\', $extensionSlug);
    if (is_string($composerName) && $composerName !== \'\') {
        $query->orWhere(\'composer_name\', $composerName);
    }
})->latest(\'issued_at\')->latest()',
            ],
            'packages/admin/src/Filament/Imports/RedirectImporter.php' => [
                // This is a LanguageSelect query returning global language definitions only; its site predicate exposes no site content or count.
                'getOptionsFormComponents|$query->whereHas(\'sites\', fn(Illuminate\Contracts\Database\Eloquent\Builder $query): Illuminate\Contracts\Database\Eloquent\Builder => $query->where(' . TableName::class . '::resolve(\'sites\') . \'.id\', $siteId))',
            ],
            'packages/admin/src/Filament/Resources/Media/MediaResource.php' => [
                // scopeMedia authorises each media owner before this read; translations are bounded to that exact media morph/key.
                'getEloquentQuery|' . SiteAccess::class . "::current()->scopeMedia(parent::getEloquentQuery())->with(['model', 'translations.language'])",
            ],
            'packages/admin/src/Filament/Resources/PageUrls/Schemas/PageUrlForm.php' => [
                // PageMorphToSelect supplies the SiteAccess-scoped page query; translations stay correlated to each visible page.
                'getFormSchema|$query->whereHas(\'sites\', fn(Illuminate\Contracts\Database\Eloquent\Builder $query): Illuminate\Contracts\Database\Eloquent\Builder => $query->where(' . TableName::class . '::resolve(\'sites\') . \'.id\', $siteId))',
                // PageMorphToSelect supplies the SiteAccess-scoped page query; translations stay correlated to each visible page.
                'getFormSchema|$query->whereHas(\'translations\', fn(Illuminate\Contracts\Database\Eloquent\Builder $query): Illuminate\Contracts\Database\Eloquent\Builder => $query->where(\'language_id\', $get(\'language_id\')))',
            ],
            'packages/admin/src/Filament/Resources/Redirects/Schemas/RedirectForm.php' => [
                // This is a LanguageSelect query returning global language definitions only; its site predicate exposes no site content or count.
                'getFormSchema|$query->whereHas(\'sites\', fn(Illuminate\Contracts\Database\Eloquent\Builder $query): Illuminate\Contracts\Database\Eloquent\Builder => $query->where(' . TableName::class . '::resolve(\'sites\') . \'.id\', $siteId))',
            ],
            'packages/admin/src/Actions/Users/GrantUserSiteAccessAction.php' => [
                // The site is only looked up by id so SyncSitePermissionsAction::grant() can authorise the actor for it; a site the actor cannot manage is refused there and nothing is changed.
                'handle|' . Site::class . '::query()->find((int) $grant[\'site_id\'])',
            ],
            'packages/admin/src/Support/Users/UserListState.php' => [
                // Account keys only, to say who can open no site at all. Scoping either read to the viewer would call
                // someone with a site the viewer cannot see siteless; the Users list has already chosen whom to show.
                'assignmentsOf|' . DB::class . '::connection($model->getConnectionName())->table((string) config(\'permission.table_names.model_has_roles\', \'model_has_roles\'))->whereIn(\'model_type\', array_values(array_unique([$model::class, $model->getMorphClass()])))->select(\'model_id\')',
                'noSiteUserIdsQuery|' . Site::class . "::query()->select('id')",
            ],
            'packages/admin/src/Support/Notifications/NotificationRoles.php' => [
                // Which roles one person holds on any site: a notification leaves the queue with no site selected. Role assignments only, never site content.
                'heldBy|' . RoleAssignment::class . "::query()->whereIn('assignable_type', " . HostUserType::class . '::namesFor($person))->where(\'assignable_id\', (string) $person->getKey())->toBase()->distinct()->pluck(\'template\')->map(static fn(mixed $template): string => (string) $template)->all()',
                // Who holds a role that sends a notification. The accounts found are the recipients and are never shown; each one's own right is asked before anything is sent.
                'holders|' . RoleAssignment::class . "::query()->whereIn('assignable_type', " . HostUserType::class . '::namesFor($person))->whereIn(\'template\', $roleKeys)->distinct()->pluck(\'assignable_id\')',
                'holders|$person->newQuery()->whereKey($ids->all())->orderBy($person->getQualifiedKeyName())->get()',
                // The same two questions where roles are stored as records.
                'assignments|' . DB::class . '::connection($person->getConnectionName())->table((string) config(\'permission.table_names.model_has_roles\', \'model_has_roles\'))->whereIn(\'model_type\', array_values(array_unique([$person::class, $person->getMorphClass()])))',
            ],
            'packages/admin/src/Support/Users/HiddenRoles.php' => [
                // Whether the sign-in role lets one person in: role assignments only, never site content.
                'letIn|' . DB::class . '::table((string) config(\'permission.table_names.model_has_roles\', \'model_has_roles\'))->whereIn(\'model_type\', array_values(array_unique([$person::class, $person->getMorphClass()])))->where(\'model_id\', $person->getKey())->whereIn(\'role_id\', ' . Role::class . "::query()->whereIn('name', self::names())->pluck('id')->all())->when(resolve(" . PermissionRegistrar::class . '::class)->teams, static fn(' . QueryBuilder::class . ' $query): ' . QueryBuilder::class . ' => $query->whereNull((string) config(\'permission.column_names.team_foreign_key\', \'team_id\')))->exists()',
            ],
            // The registered admin pages of Capell and its extensions, read for the names of their permissions.
            'packages/admin/src/Support/Permissions/CapellPermissionNames.php' => ['withExtensions|$surfaces->pages()'],
            'packages/admin/src/Support/Users/RolesHeldElsewhere.php' => [
                // One person's assignments on sites the viewer's SiteAccess query does not return; read only for someone who sees every site.
                'goneSiteRows|' . DB::class . '::table((string) config(\'permission.table_names.model_has_roles\', \'model_has_roles\'))->whereIn(\'model_type\', array_values(array_unique([$person::class, $person->getMorphClass()])))->where(\'model_id\', $person->getKey())->whereNotNull($team)->whereNotIn($team, $sites->clone()->select(\'id\')->toBase())->when($outsideCapell !== [], static fn(' . QueryBuilder::class . ' $rows): ' . QueryBuilder::class . ' => $rows->where(static fn(' . QueryBuilder::class . ' $row): ' . QueryBuilder::class . ' => $row->whereNotIn(\'role_id\', $outsideCapell)->orWhereIn($team, $sites->clone()->onlyTrashed()->select(\'id\')->toBase())))',
            ],
            'packages/admin/src/Support/Users/ListedRoles.php' => [
                // Role assignments of the people the scoped Users list shows; the same method then keeps only the viewer's SiteAccess sites.
                'assignments|' . DB::class . '::connection($person->getConnectionName())->table($pivot)->whereIn($pivot . \'.model_type\', array_values(array_unique([$person::class, $person->getMorphClass()])))',
            ],
            'packages/admin/src/Support/Users/PersonSiteRoles.php' => [
                // One person's role names on the sites the viewer may see: the site ids come from the viewer's SiteAccess query in seenBy().
                'rolesBySite|' . DB::class . '::table($pivot)->join($roles, $roles . \'.id\', \'=\', $pivot . \'.role_id\')->whereIn($pivot . \'.model_type\', array_values(array_unique([$person::class, $person->getMorphClass()])))->where($pivot . \'.model_id\', $person->getKey())->whereIn($pivot . \'.\' . $team, $siteIds)->orderBy($roles . \'.name\')->get([$pivot . \'.\' . $team . \' as site_id\', $roles . \'.id as role_id\', $roles . \'.name as role_name\'])',
            ],
            'packages/admin/src/Support/Users/AccountWideRoles.php' => [
                // Reads and writes only this one person's roles held with no site (team) value, never site content.
                'rows|' . DB::class . '::connection($connection)->table($pivot)->whereIn(\'model_type\', array_values(array_unique([$user::class, $user->getMorphClass()])))->where(\'model_id\', $user->getKey())->when(' . Schema::class . '::connection($connection)->hasColumn($pivot, $team), static fn(' . QueryBuilder::class . ' $query): ' . QueryBuilder::class . ' => $query->whereNull($team))',
                // Reads only role names assigned with no site (team) value; this is the account-wide role list, not site content.
                'namesForUser|' . DB::class . '::table($pivot)->join($roles, $roles . \'.id\', \'=\', $pivot . \'.role_id\')->whereIn($pivot . \'.model_type\', array_values(array_unique([$user::class, $user->getMorphClass()])))->where($pivot . \'.model_id\', $user->getKey())->whereNull($pivot . \'.\' . $team)->pluck($roles . \'.name\')->all()',
                // Account keys holding a role with no site (team) value; the Users list only uses it to narrow its already site-scoped query.
                'holdersQuery|' . DB::class . '::connection($model->getConnectionName())->table($pivot)->join($roles, $roles . \'.id\', \'=\', $pivot . \'.role_id\')->whereIn($pivot . \'.model_type\', array_values(array_unique([$model::class, $model->getMorphClass()])))->whereIn($roles . \'.name\', $roleNames)->select($pivot . \'.model_id\')',
            ],
        ];
    }
}
