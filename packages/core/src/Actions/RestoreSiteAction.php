<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Actions\Media\RestoreMediaWithOwnerAction;
use Capell\Core\Actions\SiteDomains\AssertSiteDomainClaimAllowedAction;
use Capell\Core\Actions\SiteDomains\WithSiteDomainClaimLockAction;
use Capell\Core\Enums\CacheEnum;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Exceptions\PageRestoreCancelledException;
use Capell\Core\Exceptions\PageUrlCollisionException;
use Capell\Core\Models\DeletionBatch;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\CapellCoreHelper;
use Capell\Core\Support\PageTree\PageTreeLock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static bool run(Site $site)
 */
final class RestoreSiteAction
{
    use AsFake;
    use AsObject;

    public function handle(Site $site): bool
    {
        try {
            return $this->restoreOrSayWhy($site);
        } catch (PageRestoreCancelledException) {
            return false;
        }
    }

    /**
     * For a screen: the refusal says why, where handle() answers only no.
     *
     * @throws PageRestoreCancelledException
     */
    public function restoreOrSayWhy(Site $site): bool
    {
        return WithSiteDomainClaimLockAction::run($site->getConnection(), fn (): bool => PageTreeLock::run($site->getConnection(), function () use ($site): bool {
            $current = $site->newQuery()->onlyTrashed()->whereKey($site->getKey())->lockForUpdate()->first();
            if (! $current instanceof Site) {
                // Somebody else may have brought it back a moment ago.
                return $site->newQuery()->whereKey($site->getKey())->exists();
            }

            $site = $current;
            $batch = DeletionBatch::on($site->getConnectionName())
                ->with('records')
                ->where('root_type', Site::class)
                ->where('root_id', $site->getKey())
                ->open()
                ->latest()
                ->lockForUpdate()->first();

            // Legacy deletions can leave active domain rows behind. Re-enabling
            // the site re-enables those claims, even without a deletion batch.
            foreach (SiteDomain::on($site->getConnectionName())->where('site_id', $site->getKey())->lockForUpdate()->get() as $domain) {
                AssertSiteDomainClaimAllowedAction::run($domain);
            }

            if (! $batch instanceof DeletionBatch) {
                return (bool) $site->restore();
            }

            $domainIds = $batch->records->where('model_type', SiteDomain::class)->pluck('model_id');
            $domains = SiteDomain::on($site->getConnectionName())->onlyTrashed()->whereKey($domainIds)->lockForUpdate()->get();
            foreach ($domains as $domain) {
                AssertSiteDomainClaimAllowedAction::run($domain);
            }

            $ids = $batch->records->where('model_type', Page::class)->pluck('model_id')->map(intval(...))->all();
            $pages = Page::on($site->getConnectionName())->onlyTrashed()->whereKey($ids)->orderBy('_lft')->lockForUpdate()->get();
            foreach ($pages as $page) {
                $cascade = CollectPageRestoreCascadeIdsAction::run($page, lockForUpdate: true);
                if (array_diff($cascade, $ids) !== []) {
                    throw PageRestoreCancelledException::membersChanged();
                }
            }

            RestorePageTypesAction::run($pages->pluck('blueprint_id'));
            if (! CanRestorePageMembersAction::run($pages)) {
                throw PageRestoreCancelledException::membersNotRestorable();
            }

            AssertPageRestoreUrlsAvailableAction::run($pages);
            $urlIds = $batch->records->where('model_type', PageUrl::class)->pluck('model_id')->all();
            $urls = PageUrl::on($site->getConnectionName())->onlyTrashed()->whereKey($urlIds)->lockForUpdate()->get();
            $conflict = FindPageUrlRestorationConflictAction::run($urls);
            if ($conflict instanceof PageUrl) {
                throw new PageUrlCollisionException($conflict->url, $conflict->site_id, $conflict->language_id);
            }

            $this->restoreModels(Site::class, collect([$site->getKey()]));
            $this->restoreBatchRecords($batch, Layout::class);
            foreach ($pages as $page) {
                if ($page->fresh()?->trashed() !== true) {
                    continue;
                }

                if ($page->restoreForSite()) {
                    continue;
                }

                throw PageRestoreCancelledException::membersNotRestorable();
            }

            $currentPages = Page::on($site->getConnectionName())->withTrashed()->whereKey($ids)->lockForUpdate()->get();
            if ($currentPages->count() !== count($ids) || ! CanRestorePageMembersAction::run($currentPages)) {
                throw PageRestoreCancelledException::membersNotRestorable();
            }

            foreach ($domains as $domain) {
                if (! $domain->restore()) {
                    throw PageRestoreCancelledException::membersNotRestorable();
                }
            }

            $this->restoreBatchRecords($batch, PageUrl::class);
            $site->getConnection()->afterCommit(fn () => $this->flushRestoredBatchSideEffects($site));

            $batch->newQuery()->whereKey($batch->getKey())->update(['restored_at' => now()]);

            return true;
        }));
    }

    private function restoreBatchRecords(DeletionBatch $batch, string $modelType): void
    {
        if (! is_subclass_of($modelType, Model::class)) {
            return;
        }

        $modelIds = $batch->records
            ->where('model_type', $modelType)
            ->pluck('model_id')
            ->unique()
            ->values();

        /** @var class-string<Model> $modelType */
        $this->restoreModels($modelType, $modelIds);
    }

    /**
     * @param  class-string<Model>  $modelType
     * @param  Collection<int, int|string>  $modelIds
     */
    private function restoreModels(string $modelType, Collection $modelIds): void
    {
        if ($modelIds->isEmpty()) {
            return;
        }

        // Restoring by query raises no model events, so a logo or photo that went to the trash meanwhile comes back here.
        match ($modelType) {
            Layout::class => RestoreMediaWithOwnerAction::run(Layout::withTrashed()->whereKey($modelIds->all())),
            Site::class => RestoreMediaWithOwnerAction::run(Site::withTrashed()->whereKey($modelIds->all())),
            default => null,
        };

        match ($modelType) {
            Layout::class => Layout::withTrashed()->whereKey($modelIds->all())->restore(),
            PageUrl::class => PageUrl::withTrashed()->whereKey($modelIds->all())->restore(),
            Site::class => Site::withTrashed()->whereKey($modelIds->all())->restore(),
            default => null,
        };
    }

    private function flushRestoredBatchSideEffects(Site $site): void
    {
        CapellCoreHelper::flushCache([
            CacheEnum::FirstPageByTypeForSite,
            CacheEnum::RelationExists,
            CacheEnum::Site,
            CacheEnum::SiteLanguages,
            CacheEnum::LanguageByIdOrSite,
        ]);

        event(new FrontendSurrogateKeysInvalidated(['site-' . $site->getKey()]));

    }
}
