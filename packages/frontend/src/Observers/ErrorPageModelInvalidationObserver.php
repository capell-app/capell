<?php

declare(strict_types=1);

namespace Capell\Frontend\Observers;

use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Media\MediaModel;
use Capell\Core\Support\Media\PictureInMedia;
use Capell\Frontend\Actions\RegenerateSiteErrorPagesAction;
use Capell\Frontend\Support\Error\ErrorPageRegenerationFingerprint;
use Capell\Frontend\Support\Error\ErrorPageRegenerationQueue;
use Capell\Frontend\Support\Error\ErrorPageRegenerationScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Targeted regeneration of a site's static error pages when an
 * error-page-relevant model changes, including third-party Page subclasses.
 * Bridges raw `eloquent.*` events to the RegenerateSiteErrorPagesAction, with
 * a tight relevance gate for accepted models and Translation owners so
 * unrelated saves never trigger regeneration. Never throws out of the observer.
 */
final class ErrorPageModelInvalidationObserver
{
    /**
     * @param  array<int, mixed>  $payload
     */
    public function createdFromEvent(string $eventName, array $payload): void
    {
        $model = $this->modelFromPayload($payload);

        if ($model instanceof Model) {
            $this->handleChange($model, isUpdate: false);
        }
    }

    /**
     * @param  array<int, mixed>  $payload
     */
    public function updatedFromEvent(string $eventName, array $payload): void
    {
        $model = $this->modelFromPayload($payload);

        if ($model instanceof Model) {
            $this->handleChange($model, isUpdate: true);
        }
    }

    /**
     * @param  array<int, mixed>  $payload
     */
    public function deletedFromEvent(string $eventName, array $payload): void
    {
        $model = $this->modelFromPayload($payload);

        if ($model instanceof Model) {
            $this->handleChange($model, isUpdate: false);
        }
    }

    private function handleChange(Model $model, bool $isUpdate): void
    {
        try {
            if ($isUpdate && $this->isTimestampOnlyUpdate($model)) {
                return;
            }

            // Capture ownership before Eloquent syncs originals. Deferring the
            // entire observer loses the former owner at transaction commit.
            $siteIds = $this->isLibraryPicture($model) ? $this->sitesShowing($model) : [$this->resolveSiteId($model)];
            if ($isUpdate && $model instanceof SiteDomain && $model->wasChanged('site_id')) {
                $siteIds[] = $this->integerKey($model->getRawOriginal('site_id'));
            }

            foreach (array_unique($siteIds) as $siteId) {
                if ($siteId === null) {
                    continue;
                }

                if (resolve(ErrorPageRegenerationScope::class)->isGenerating($siteId)) {
                    continue;
                }

                $model->getConnection()->afterCommit(function () use ($siteId): void {
                    try {
                        $this->dispatch($siteId);
                    } catch (Throwable $throwable) {
                        // One failed owner must not suppress the other owner.
                        $this->logFailure($throwable);
                    }
                });
            }
        } catch (Throwable $throwable) {
            // Never block a model save because of error-page regeneration.
            $this->logFailure($throwable);
        }
    }

    /** The stored pages may be out of date now, and nothing else would say so. */
    private function logFailure(Throwable $throwable): void
    {
        Log::warning('capell: error pages were not checked after a change', ['exception' => $throwable]);
    }

    /**
     * Resolve the affected site id from the changed model, or null when the
     * change is not relevant to the site's static error pages.
     */
    private function resolveSiteId(Model $model): ?int
    {
        if ($model instanceof Site) {
            return $this->integerKey($model->getKey());
        }

        if ($model instanceof SiteDomain) {
            return $this->integerKey($model->site_id);
        }

        if ($model instanceof Page) {
            return $model->isErrorPage() ? $this->integerKey($model->site_id) : null;
        }

        if ($model instanceof Translation) {
            return $this->resolveSiteIdFromTranslation($model);
        }

        if ($model instanceof Media) {
            return $this->resolveSiteIdFromLogoMedia($model);
        }

        return null;
    }

    /** A picture from the library of a package belongs to no site, so the sites are asked which pictures they chose. */
    private function isLibraryPicture(Model $model): bool
    {
        return $model::class === MediaModel::class() && ! $model instanceof Media;
    }

    /** @return list<int> */
    private function sitesShowing(Model $picture): array
    {
        $pictureId = $this->integerKey($picture->getKey());
        $siteIds = [];

        foreach (Site::query()->get(['id', 'meta']) as $site) {
            foreach (ErrorPageRegenerationFingerprint::CHOSEN_PICTURES as $place) {
                if ($pictureId !== null && $this->integerKey(data_get($site->meta, $place->value . '_id')) === $pictureId) {
                    $siteIds[] = (int) $site->getKey();
                }
            }
        }

        return array_values(array_unique($siteIds));
    }

    private function resolveSiteIdFromLogoMedia(Media $media): ?int
    {
        if ($media->model_type !== resolve(Site::class)->getMorphClass()) {
            return null;
        }

        if (! in_array($media->collection_name, [
            MediaCollectionEnum::Logo->value,
            MediaCollectionEnum::LogoInverted->value,
        ], true) && ! PictureInMedia::isNamedByItsSite($media)) {
            return null;
        }

        return $this->integerKey($media->model_id);
    }

    private function resolveSiteIdFromTranslation(Translation $translation): ?int
    {
        $owner = $translation->translatable;

        if ($owner instanceof Site) {
            return $this->integerKey($owner->getKey());
        }

        if ($owner instanceof Page) {
            return $owner->isErrorPage() ? $this->integerKey($owner->site_id) : null;
        }

        return null;
    }

    /**
     * Change-driven regeneration is never forced: the action renders only when
     * the site's error-page inputs differ from the ones the current artefacts
     * were built from, so a flood of unrelated writes (public 404s recording
     * not-found visits) cannot each pay for a full re-render.
     */
    private function dispatch(int $siteId): void
    {
        // Without styles nothing could be stored, and loading all that draws a page takes the memory an install needs.
        if (InstallRunState::runsStepsOfInitialInstallation()) {
            return;
        }

        if (app()->runningUnitTests() || app()->runningInConsole()) {
            RegenerateSiteErrorPagesAction::dispatchSync($siteId, false);

            return;
        }

        if (resolve(ErrorPageRegenerationQueue::class)->markQueued($siteId)) {
            RegenerateSiteErrorPagesAction::dispatchAfterResponse($siteId, false);
        }
    }

    /**
     * @param  array<int, mixed>  $payload
     */
    private function modelFromPayload(array $payload): ?Model
    {
        $model = $payload[0] ?? null;

        return $model instanceof Model ? $model : null;
    }

    private function integerKey(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function isTimestampOnlyUpdate(Model $model): bool
    {
        $changedAttributes = array_keys($model->getChanges());

        return $changedAttributes !== []
            && array_diff($changedAttributes, [$model->getUpdatedAtColumn()]) === [];
    }
}
