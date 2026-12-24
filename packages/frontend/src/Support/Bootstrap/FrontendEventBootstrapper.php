<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Bootstrap;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Events\PageDeleted;
use Capell\Core\Events\PageSaved;
use Capell\Core\Events\PageUrlChanged;
use Capell\Core\Events\SiteSpecPrivacyRepairing;
use Capell\Core\Events\SiteSpecPublished;
use Capell\Core\Events\StoredCopiesOutdated;
use Capell\Core\Models\BlueprintPropertySet;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\PropertySet;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Taxonomy;
use Capell\Core\Models\Term;
use Capell\Core\Models\TermPropertyValue;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\PublicRead\PublicReadWithdrawalSteps;
use Capell\Frontend\Actions\RefreshStoredPublicPagesAction;
use Capell\Frontend\Events\FrontendContextResolved;
use Capell\Frontend\Listeners\FlushSiteOutputAfterSiteSpecPublished;
use Capell\Frontend\Listeners\OnFrontendContextResolved;
use Capell\Frontend\Listeners\PurgeCdnCacheOnPageChangeListener;
use Capell\Frontend\Listeners\RefreshPublicPagesAfterPackageSettingsSaved;
use Capell\Frontend\Listeners\RemediatePrivateSiteSpecOutput;
use Capell\Frontend\Observers\ErrorPageModelInvalidationObserver;
use Capell\Frontend\Support\Agent\AgentPropertyCacheObserver;
use Capell\Frontend\Support\Cache\FrontendCacheInvalidationObserver;
use Capell\Frontend\Support\Cache\PreChangeInvalidationObserver;
use Capell\Frontend\Support\PublicRead\FrontendPublicReadWithdrawalSteps;
use Capell\Frontend\Support\Render\PublicRenderDataContributorRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Spatie\LaravelSettings\Events\SettingsSaved;

final class FrontendEventBootstrapper
{
    private bool $booted = false;

    /** @var array<class-string<Model>, true> */
    private array $observedCacheModels = [];

    /** @var array<class-string<Model>, true> */
    private array $observedPreChangeModels = [];

    public function boot(): void
    {
        if ($this->booted) {
            $this->registerCacheInvalidationObservers();

            return;
        }

        $this->booted = true;

        Event::listen(FrontendContextResolved::class, [OnFrontendContextResolved::class, 'handle']);
        Event::listen(PageSaved::class, [PurgeCdnCacheOnPageChangeListener::class, 'handleSaved']);
        Event::listen(SiteSpecPrivacyRepairing::class, [RemediatePrivateSiteSpecOutput::class, 'handle']);
        Event::listen(SiteSpecPublished::class, FlushSiteOutputAfterSiteSpecPublished::class);
        Event::listen(SettingsSaved::class, RefreshPublicPagesAfterPackageSettingsSaved::class);
        Event::listen(StoredCopiesOutdated::class, static fn (): mixed => RefreshStoredPublicPagesAction::run());
        // Each output this package keeps is withdrawn by a durable Core step.
        app()->afterResolving(PublicReadWithdrawalSteps::class, FrontendPublicReadWithdrawalSteps::register(...));

        if (app()->resolved(PublicReadWithdrawalSteps::class)) {
            FrontendPublicReadWithdrawalSteps::register(resolve(PublicReadWithdrawalSteps::class));
        }

        Event::listen(PageDeleted::class, [PurgeCdnCacheOnPageChangeListener::class, 'handleDeleted']);
        Event::listen(PageUrlChanged::class, [PurgeCdnCacheOnPageChangeListener::class, 'handlePageUrlChanged']);
        Event::listen(FrontendSurrogateKeysInvalidated::class, [PurgeCdnCacheOnPageChangeListener::class, 'handleSurrogateKeys']);

        // Eloquent observer events are scoped to the concrete model class.
        // Wildcards preserve invalidation for supported third-party Page
        // subclasses, while the observer bounds accepted models and owners.
        Event::listen('eloquent.created: *', [ErrorPageModelInvalidationObserver::class, 'createdFromEvent']);
        Event::listen('eloquent.updated: *', [ErrorPageModelInvalidationObserver::class, 'updatedFromEvent']);
        Event::listen('eloquent.deleted: *', [ErrorPageModelInvalidationObserver::class, 'deletedFromEvent']);

        foreach ([
            Translation::class,
            PageUrl::class,
            PagePropertyValue::class,
            TermPropertyValue::class,
            PropertyDefinition::class,
            PropertySet::class,
            BlueprintPropertySet::class,
            Taxonomy::class,
            Term::class,
        ] as $propertyModel) {
            $propertyModel::observe(AgentPropertyCacheObserver::class);
        }

        $this->registerCacheInvalidationObservers();
    }

    public function refresh(): void
    {
        if ($this->booted) {
            $this->registerCacheInvalidationObservers();
        }
    }

    private function registerCacheInvalidationObservers(): void
    {
        $models = array_unique([
            Language::class,
            Layout::class,
            Media::class,
            PageUrl::class,
            Site::class,
            SiteDomain::class,
            Theme::class,
            Translation::class,
            ...resolve(PublicRenderDataContributorRegistry::class)->cacheDependencyModelTypes(),
        ]);

        foreach ($models as $model) {
            if (isset($this->observedCacheModels[$model])) {
                continue;
            }

            $model::observe(FrontendCacheInvalidationObserver::class);
            $this->observedCacheModels[$model] = true;
        }

        // Pages and translations record what an update or delete removes before it is
        // written, so after-commit invalidation plans from the old state.
        foreach (array_unique([Page::class, Translation::class, ...$models]) as $model) {
            if (isset($this->observedPreChangeModels[$model])) {
                continue;
            }

            if ($model !== Translation::class && ! is_a($model, Pageable::class, true)) {
                continue;
            }

            $model::observe(PreChangeInvalidationObserver::class);
            $this->observedPreChangeModels[$model] = true;
        }
    }
}
