<?php

declare(strict_types=1);

namespace Capell\Core\Observers;

use Capell\Core\Actions\Media\KeepPictureOnItsSiteAction;
use Capell\Core\Actions\Media\SyncStandardVideoUsageAction;
use Capell\Core\Actions\SiteDomains\LoadSiteRoutingCandidatesAction;
use Capell\Core\Actions\Sites\FindRetainedSiteRecordsAction;
use Capell\Core\Actions\ValidateStoredViewSelectorsAction;
use Capell\Core\Enums\CacheEnum;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Exceptions\SiteHasRetainedRecordsException;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Cache\AfterSave;
use Capell\Core\Support\CapellCoreHelper;
use Capell\Core\Support\Media\PictureInMedia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;

class SiteObserver
{
    public function saving(Site $site): void
    {
        if ($site->isDirty('blueprint_id')) {
            $site->unsetRelation('blueprint');
        }

        if ($site->isDirty('theme_id')) {
            $site->unsetRelation('theme');
        }

        KeepPictureOnItsSiteAction::run($site, PictureInMedia::PLACES_OF_A_SITE);
        ValidateStoredViewSelectorsAction::run($site);
    }

    public function creating(Site $site): void
    {
        if ($site->uuid === null || $site->uuid === '') {
            $site->uuid = Str::uuid()->toString();
        }

        $blueprintId = $site->getAttribute('blueprint_id');

        if ($blueprintId === null || $blueprintId === 0) {
            $site->blueprint_id = Blueprint::query()->siteType()->default()->value('id');
            throw_unless($site->blueprint_id, InvalidArgumentException::class, 'Unable to create site without a type.');
            $site->unsetRelation('blueprint');
            ValidateStoredViewSelectorsAction::run($site);
        }
    }

    public function created(Site $site): void
    {
        $this->forgetTotal();
    }

    public function deleting(Site $site): void
    {
        if (! $site->isForceDeleting()) {
            return;
        }

        // The database cascades a site's rows away with it, so refuse while a package holds records that must be kept.
        $retained = FindRetainedSiteRecordsAction::run($site);
        throw_if($retained !== [], SiteHasRetainedRecordsException::forRecords($retained));

        SyncStandardVideoUsageAction::run((clone $site)->setAttribute('meta', []), $site->meta);

        $pageIds = Page::withTrashed()
            ->whereBelongsTo($site)
            ->pluck((new Page)->getKeyName());

        Translation::withTrashed()
            ->where(function (Builder $query) use ($pageIds, $site): void {
                $query->where(function (Builder $query) use ($site): void {
                    $query->where('translatable_type', $site->getMorphClass())
                        ->where('translatable_id', $site->getKey());
                })
                    ->orWhere(function (Builder $query) use ($pageIds): void {
                        $query->where('translatable_type', resolve(Page::class)->getMorphClass())
                            ->whereIn('translatable_id', $pageIds);
                    });
            })
            ->forceDelete();

        PageUrl::withTrashed()
            ->whereBelongsTo($site)
            ->forceDelete();

        Page::withTrashed()
            ->whereBelongsTo($site)
            ->orderByDesc('_lft')
            ->get()
            ->each(fn (Page $page): ?bool => $page->forceDelete());

        Layout::withTrashed()
            ->whereBelongsTo($site)
            ->forceDelete();

        SiteDomain::withTrashed()
            ->whereBelongsTo($site)
            ->forceDelete();
    }

    public function saved(Site $site): void
    {
        CapellCoreHelper::flushCache([
            CacheEnum::Site,
            CacheEnum::AllSites,
            CacheEnum::HasDefaultSite,
            CacheEnum::SiteLanguages,
            CacheEnum::LanguageByIdOrSite,
            CacheEnum::RelationExists,
        ]);
        LoadSiteRoutingCandidatesAction::forgetAfterCommit($site->getConnection());

        if ($site->wasRecentlyCreated || $site->wasChanged('meta')) {
            $metaBefore = $site->getOriginal('meta');
            SyncStandardVideoUsageAction::run($site, is_array($metaBefore) ? $metaBefore : null);
        }

        if ($site->wasChanged('theme_id') || ($site->wasChanged('meta')
            && data_get($site->getOriginal('meta'), 'branding') !== data_get($site->meta, 'branding'))) {
            event(new FrontendSurrogateKeysInvalidated(['site-' . $site->getKey()]));
        }
    }

    public function deleted(Site $site): void
    {
        $this->forgetTotal();
        $this->saved($site);
    }

    public function restored(Site $site): void
    {
        $this->saved($site);
    }

    private function forgetTotal(): void
    {
        resolve(AfterSave::class)->once('sites.total', static fn () => Cache::forget(CacheEnum::TotalSites->value));
    }
}
