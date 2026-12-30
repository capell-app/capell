<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Dashboard;

use Capell\Admin\Actions\Pages\ResolvePageEditorProviderAction;
use Capell\Admin\Actions\Users\InviteUserAction;
use Capell\Admin\Data\Dashboard\FirstRunStateData;
use Capell\Admin\Data\Dashboard\FirstRunTaskContextData;
use Capell\Admin\Data\Dashboard\FirstRunTaskData;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\Dashboard\FirstRunTaskRegistry;
use Capell\Admin\Support\EventSourcing\EventSourcedRestoreAccess;
use Capell\Admin\Support\Users\UserListState;
use Capell\Admin\Support\Workspace\AdminWorkspacePreferenceStore;
use Capell\Core\Actions\FirstRun\ResolveGuidedSetupStateAction;
use Capell\Core\Actions\FirstRun\ResolveGuidedSetupTryItStateAction;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\FirstRun\SitePublicationMilestones;
use Capell\Core\Support\Install\InstallSiteName;
use Capell\Core\Support\Permissions\SiteAccess;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * Works out which first-run tasks this install has completed, from the data it
 * already holds, so the checklist ticks itself and can never be out of date.
 *
 * First run is per site. The checklist is about the first site the actor can
 * access that has a home page and has never gone live; when the work-first
 * dashboard is scoped to one site, it is about that site only. A site goes
 * live the first time its home page is public (see SitePublicationMilestones)
 * and stays live even if the home page is unpublished later. With no such
 * site there is no first run.
 *
 * This runs while the dashboard and the sidebar render, so it only reads. A
 * site whose home page is public but whose go-live is not recorded yet counts
 * as live here; recording it belongs to the code that changes the page and to
 * the scheduled reconcile.
 *
 * Packages add tasks through FirstRunTaskContributor; they sit before the
 * publish task. A site guided setup built also gets a last task, bringing an
 * earlier version of a page back, and its list stays after go-live until that
 * is done, so the person sees page history working once.
 */
final class ResolveFirstRunStateAction
{
    use AsFake;
    use AsObject;

    /** @var list<string> */
    private const array BUILT_IN_KEYS = ['site', 'homepage', 'logo', 'team', 'two-factor'];

    /** @var array<int, bool> */
    private array $restoredBySite = [];

    public function handle(Authenticatable $actor): FirstRunStateData
    {
        [$home, $liveSiteIds] = $this->homeOfSiteBeingSetUp($actor);
        $home ??= $this->homeOfSiteAwaitingRestore($actor);
        if (! $home instanceof Page) {
            return FirstRunStateData::notFirstRun();
        }

        $access = SiteAccess::forActor($actor);
        $accessibleSiteIds = $access->query(Site::class)->pluck('id')->map(intval(...))->all();
        $hasLiveSite = array_intersect($accessibleSiteIds, $liveSiteIds) !== [];
        $siteId = (int) $home->site_id;
        $site = $access->query(Site::class)->whereKey($siteId)->first();

        $siteUrl = $site instanceof Site && SiteResource::canEdit($site)
            ? SiteResource::getUrl('edit', ['record' => $site])
            : null;
        $homeUrl = PageResource::canEdit($home)
            ? GetEditPageResourceUrlAction::run($home)
            : null;

        $editors = resolve(ResolvePageEditorProviderAction::class);
        $isEdited = $homeUrl !== null && $editors->handle($home)['edited'];

        $builtIn = [
            $this->task('site', $site instanceof Site && ResolveGuidedSetupStateAction::isSetUp($site) && $site->name !== InstallSiteName::STAND_IN, $siteUrl),
            $this->task('homepage', $isEdited || $this->editedByPerson($access, $home), $homeUrl === null ? null : $editors->editorUrl($home) ?? $homeUrl),
            $this->task('logo', $access->query(Media::class)
                ->where('model_type', (new Site)->getMorphClass())
                ->where('model_id', $siteId)
                ->where('collection_name', MediaCollectionEnum::Logo->value)
                ->exists(), $siteUrl),
            ...$this->teamTasks($actor),
        ];
        // Someone who cannot change the site or edit its home page, a reviewer for example,
        // gets no setup to-dos: a list of jobs they cannot do only hides the work they can.
        $builtIn = array_values(array_filter($builtIn, static fn (FirstRunTaskData $task): bool => $task->complete || $task->url !== null));

        $contributed = resolve(FirstRunTaskRegistry::class)->contributedTasks(
            new FirstRunTaskContextData($actor, $siteId, (int) $home->getKey()),
            [...self::BUILT_IN_KEYS, 'publish', 'view', 'restore'],
        );

        $siteIsLive = in_array($siteId, $liveSiteIds, true) || resolve(SitePublicationMilestones::class)->hasPublished($siteId);
        $tasks = [
            ...$builtIn,
            ...$contributed,
            ...($homeUrl === null ? [] : [$this->task('publish', $siteIsLive, $homeUrl)]),
            ...$this->viewTask($access, $siteId, $siteIsLive, $homeUrl !== null),
            ...($site instanceof Site ? $this->restoreTask($site) : []),
        ];
        if (! array_any($tasks, static fn (FirstRunTaskData $task): bool => ! $task->complete && $task->url !== null)) {
            return FirstRunStateData::notFirstRun();
        }

        return new FirstRunStateData(
            true,
            $tasks,
            $actor instanceof Model && resolve(AdminWorkspacePreferenceStore::class)->firstRunChecklistHidden($actor),
            $hasLiveSite,
            count($accessibleSiteIds) > 1 && $site instanceof Site ? $this->siteName($site) : null,
        );
    }

    /**
     * The home page of the first live site guided setup built whose earlier-version restore is still to do,
     * within the work-first dashboard's site scope. Once it is done the list goes, as it does for any other
     * live site. Only sites whose setup recorded the step's page and published are read.
     */
    private function homeOfSiteAwaitingRestore(Authenticatable $actor): ?Page
    {
        $access = SiteAccess::forActor($actor);
        $scopedSiteId = $this->scopedSiteId($actor);
        $sites = $access->query(Site::class)->excludingPreview()
            ->when($scopedSiteId !== null, fn (Builder $query): Builder => $query->whereKey($scopedSiteId))
            ->whereNotNull('meta->guided_setup->try_it_page_uuid')
            ->whereNotNull('meta->guided_setup->published_at')
            ->orderBy('id')
            ->get();

        foreach ($sites as $site) {
            if ($this->restored($site)) {
                continue;
            }

            $home = $access->query(Page::class)->where('site_id', $site->getKey())->homePage()->orderBy('id')->first();

            if ($home instanceof Page) {
                return $home;
            }
        }

        return null;
    }

    /** @return list<FirstRunTaskData> the restore task, for a site guided setup built and a page this person may edit and restore */
    private function restoreTask(Site $site): array
    {
        $page = ResolveGuidedSetupTryItStateAction::page($site);

        // Restoring needs the rollback permission as well as the right to edit, as the History drawer checks.
        if (! $page instanceof Page || ! PageResource::canEdit($page) || ! resolve(EventSourcedRestoreAccess::class)->allowsRestore($page)) {
            return [];
        }

        $url = GetEditPageResourceUrlAction::run($page);
        $url .= (str_contains((string) $url, '?') ? '&' : '?') . 'action=' . EditPage::VERSION_HISTORY_ACTION;

        return [$this->task('restore', $this->restored($site, $page), $url)];
    }

    /** Whether a person brought an earlier version of the step's page back, read once per site for this render. */
    private function restored(Site $site, ?Page $page = null): bool
    {
        return $this->restoredBySite[(int) $site->getKey()] ??= ResolveGuidedSetupTryItStateAction::run($site, null, $page)->restored;
    }

    private function scopedSiteId(Authenticatable $actor): ?int
    {
        // The dashboard's saved scope names the current site.
        return $actor instanceof Model
            ? resolve(AdminWorkspacePreferenceStore::class)->dashboardScope($actor)?->siteId
            : null;
    }

    private function siteName(Site $site): ?string
    {
        $name = $site->name;

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    /**
     * @return array{0: Page|null, 1: list<int>} the home page of the site being set up, and
     *                                           the sites that are live, recorded or not
     */
    private function homeOfSiteBeingSetUp(Authenticatable $actor): array
    {
        $published = resolve(SitePublicationMilestones::class)->publishedSiteIds();
        $scopedSiteId = $this->scopedSiteId($actor);

        $homes = SiteAccess::forActor($actor)->query(Page::class)->homePage()
            ->when($scopedSiteId !== null, fn (Builder $query): Builder => $query->where('site_id', $scopedSiteId))
            ->when($published !== [], fn (Builder $query): Builder => $query->whereNotIn('site_id', $published))
            ->with('site')
            ->orderBy('id')
            ->get();

        // A home page can go public without a publication transition (a scheduled
        // time passing, an import), so its site may be live before that is recorded.
        // A first install's placeholder home page is public from the start, so until a
        // person edits it, it is not a sign that anyone has published the site.
        $now = CarbonImmutable::now();
        $live = [];
        foreach ($homes as $home) {
            if (SitePublicationMilestones::isLiveHome($home, $now)) {
                $live[(int) $home->site_id] = true;
            }
        }

        return [
            $homes->first(fn (Page $home): bool => ! isset($live[(int) $home->site_id])),
            [...$published, ...array_keys($live)],
        ];
    }

    private function task(string $key, bool $complete, ?string $url): FirstRunTaskData
    {
        [$title, $consequence, $actionLabel] = match ($key) {
            'site' => [
                (string) __('capell-admin::dashboard.first_run_task_site_title'),
                (string) __('capell-admin::dashboard.first_run_task_site_consequence'),
                (string) __('capell-admin::dashboard.first_run_task_site_action'),
            ],
            'homepage' => [
                (string) __('capell-admin::dashboard.first_run_task_homepage_title'),
                (string) __('capell-admin::dashboard.first_run_task_homepage_consequence'),
                (string) __('capell-admin::dashboard.first_run_task_homepage_action'),
            ],
            'logo' => [
                (string) __('capell-admin::dashboard.first_run_task_logo_title'),
                (string) __('capell-admin::dashboard.first_run_task_logo_consequence'),
                (string) __('capell-admin::dashboard.first_run_task_logo_action'),
            ],
            'team' => [
                (string) __('capell-admin::dashboard.first_run_task_team_title'),
                (string) __('capell-admin::dashboard.first_run_task_team_consequence'),
                (string) __('capell-admin::dashboard.first_run_task_team_action'),
            ],
            'two-factor' => [
                (string) __('capell-admin::dashboard.first_run_task_two_factor_title'),
                (string) __('capell-admin::dashboard.first_run_task_two_factor_consequence'),
                (string) __('capell-admin::dashboard.first_run_task_two_factor_action'),
            ],
            'view' => [
                (string) __('capell-admin::dashboard.first_run_task_view_title'),
                (string) __('capell-admin::dashboard.first_run_task_view_consequence'),
                (string) __('capell-admin::dashboard.first_run_task_view_action'),
            ],
            'publish' => [
                (string) __('capell-admin::dashboard.first_run_task_publish_title'),
                (string) __('capell-admin::dashboard.first_run_task_publish_consequence'),
                (string) __('capell-admin::dashboard.first_run_task_publish_action'),
            ],
            'restore' => [
                (string) __('capell-admin::dashboard.first_run_task_restore_title'),
                (string) __('capell-admin::dashboard.first_run_task_restore_consequence'),
                (string) __('capell-admin::dashboard.first_run_task_restore_action'),
            ],
            default => throw new InvalidArgumentException('Unknown first-run task: ' . $key),
        };

        return new FirstRunTaskData(
            key: $key,
            title: $title,
            consequence: $consequence,
            actionLabel: $actionLabel,
            complete: $complete,
            url: $url,
        );
    }

    /** A person has saved the page; imports, seeding and console runs have no actor. */
    private function editedByPerson(SiteAccess $access, Page $home): bool
    {
        return $access->query(PageRevision::class)
            ->where('page_uuid', $home->uuid)
            ->whereNotNull('actor_id')
            ->where('is_rollback', false)
            ->where(fn (Builder $query): Builder => $query->whereNull('source')->orWhere('source', PageVersionSource::Edit->value))
            ->exists();
    }

    /**
     * Invite your team and turn on two-factor. Each needs the person to be able to do it, so a
     * reviewer without those rights sees neither, and two-factor only counts where the install records it.
     *
     * @return list<FirstRunTaskData>
     */
    private function teamTasks(Authenticatable $actor): array
    {
        if (! $actor instanceof Model || ! $actor instanceof User) {
            return [];
        }

        $tasks = [];
        // Where Capell cannot tell admin access from roles, it cannot tell whether a team exists, so it asks nothing.
        if (UserResource::canViewAny() && InviteUserAction::hasGrantablePreset($actor) && UserListState::adminAccessUserIds($actor) !== null) {
            $tasks[] = $this->task('team', $this->hasTeammate($actor), $this->usersUrl());
        }

        $panel = Filament::getCurrentOrDefaultPanel();
        if ($panel instanceof Panel && $panel->hasMultiFactorAuthentication() && UserListState::tracksTwoFactor($actor)) {
            $tasks[] = $this->task('two-factor', UserListState::hasTwoFactor($actor), $panel->getProfileUrl());
        }

        return $tasks;
    }

    /** Whether someone else can already open the admin: customers and other accounts in the users table do not count. */
    private function hasTeammate(Model $actor): bool
    {
        return array_diff_key(UserListState::adminAccessUserIds($actor) ?? [], [(string) $actor->getKey() => true]) !== [];
    }

    /** The Users screen, or nothing where this admin does not host one (embedded mode). */
    private function usersUrl(): ?string
    {
        try {
            return UserResource::getUrl('index');
        } catch (RouteNotFoundException) {
            return null;
        }
    }

    /**
     * Looking at the site, offered once it has a public address and until it goes live. Nothing records
     * whether the person looked, so it is never shown as done.
     *
     * @return list<FirstRunTaskData>
     */
    private function viewTask(SiteAccess $access, int $siteId, bool $siteIsLive, bool $mayManage): array
    {
        // Someone who cannot edit the site gets no setup to-dos, so this one is not theirs either.
        if (! $mayManage || $siteIsLive) {
            return [];
        }

        $domain = $access->query(SiteDomain::class)
            ->where('site_id', $siteId)
            ->where('status', true)
            ->orderByDesc('default')
            ->orderBy('id')
            ->get()
            ->first(fn (SiteDomain $domain): bool => ! $this->isLocalHost((string) $domain->domain));

        return $domain instanceof SiteDomain ? [$this->task('view', false, $domain->full_url)] : [];
    }

    private function isLocalHost(string $host): bool
    {
        $host = strtolower(trim($host));

        return $host === ''
            || in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.local');
    }
}
