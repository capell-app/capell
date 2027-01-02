<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Data\SiteSpec\CapellSiteSpecPageData;
use Capell\Core\Data\SiteSpec\SiteSpecPlanData;
use Capell\Core\Data\SiteSpec\SiteSpecPlanItemData;
use Capell\Core\Enums\SiteSpecPlanAction;
use Capell\Core\EventSourcing\Actions\RecordPageVersionAction;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\EventSourcing\Support\EventSourcedRegistry;
use Capell\Core\EventSourcing\Support\PageVersionContext;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Creator\PageCreator;
use Capell\Core\Support\Media\PictureInMedia;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Core\Support\SiteSpec\SiteSpecApplierRegistry;
use Capell\Core\Support\SiteSpec\SiteSpecAttachedMedia;
use Capell\Core\Support\SiteSpec\SiteSpecHasher;
use Capell\Core\Support\SiteSpec\SiteSpecMediaDownload;
use Capell\Core\Support\SiteSpec\SiteSpecPageContent;
use Capell\Core\Support\SiteSpec\SiteSpecPageDataFactory;
use Capell\Core\Support\SiteSpec\SiteSpecPageSlug;
use Capell\Core\Support\SiteSpec\SiteSpecWrites;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Applies a SiteSpec to a site that already exists: pages are matched by slug and
 * created or updated, theme settings are merged, and package-owned parts run
 * their appliers once per distinct spec. Publication is never changed for a page
 * that exists, and a private spec leaves live pages, their media and package parts
 * alone, so applying one cannot publish private copy. What somebody changed or made
 * on the site since stays, see {@see SiteSpecWrites}. The spec's hash is recorded
 * on the site as the last spec applied, beside the hash of the original import.
 */
final class ApplySiteSpecToSiteAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  bool  $hideDrafts  Marks the pages a private spec creates as hidden from search engines, until the whole
     *                            spec is published. Without it each page is findable as soon as somebody publishes it.
     */
    public function handle(CapellSiteSpecData $spec, Site $site, bool $hideDrafts = true): SiteSpecPlanData
    {
        // Planning runs the same checks as applying, before anything is written.
        PlanSiteSpecAction::run($spec, $site);

        $language = Language::query()->where('code', $spec->language->code)->firstOrFail();
        $hash = SiteSpecHasher::hash($spec);
        $downloads = FetchSiteSpecMediaAction::run($spec->media);

        try {
            // Versions created by an apply are labelled as imports in page history.
            return resolve(PageVersionContext::class)->run(
                PageVersionSource::Import,
                null,
                fn (): SiteSpecPlanData => DB::transaction(fn (): SiteSpecPlanData => $this->apply($spec, $site, $language, $hash, $downloads, $hideDrafts)),
            );
        } finally {
            foreach ($downloads as $download) {
                if (is_file($download->path)) {
                    unlink($download->path);
                }
            }
        }
    }

    /** @param list<SiteSpecMediaDownload> $downloads */
    private function apply(CapellSiteSpecData $spec, Site $site, Language $language, string $hash, array $downloads, bool $hideDrafts): SiteSpecPlanData
    {
        $planner = PlanSiteSpecAction::make();
        $plan = $planner->handle($spec, $site);
        $existing = $planner->existingPagesBySlug($spec, $site);
        $actions = [];

        foreach ($plan->items as $item) {
            $actions[$item->kind . ':' . $item->key] = $item;
        }

        $creator = resolve(PageCreator::class);
        $pagesBySlug = [];
        $writable = [];

        foreach ($spec->pages as $pageSpec) {
            $item = $actions['page:' . $pageSpec->slug];

            if ($item->action === SiteSpecPlanAction::Create) {
                $pagesBySlug[$pageSpec->slug] = $this->createPage($creator, $pageSpec, $spec, $site, $language, $hideDrafts);
                $writable[] = $pageSpec->slug;

                continue;
            }

            $match = $existing[SiteSpecPageSlug::for($pageSpec)];
            $pagesBySlug[$pageSpec->slug] = $match['page'];

            if ($item->action === SiteSpecPlanAction::Update) {
                $this->updatePage($pageSpec, $match['page'], $match['translation'], $item);
                $writable[] = $pageSpec->slug;
            }
        }

        $theme = $site->theme;

        if (($actions['theme:' . ($theme->key ?? '')] ?? null)?->action === SiteSpecPlanAction::Update && $theme !== null) {
            MergeSiteSpecThemeSettingsAction::run($theme, $spec, $actions['theme:' . $theme->key]->changes);
        }

        // Package-owned parts and media run once per distinct spec, and not at all
        // while a private spec is being held back from live pages.
        $runPackageParts = ! $plan->packagePartsHeld && (SiteSpecWrites::writesOverChanges() || ($site->meta['site_spec_applied_hash'] ?? null) !== $hash);

        if ($runPackageParts) {
            foreach ($plan->appliers as $key) {
                resolve(SiteSpecApplierRegistry::class)->apply($key, $spec, $site, $pagesBySlug);
            }
        }

        // The original import hash stays as it was: it is how the import is found again and repaired.
        $site->forceFill(['meta' => array_merge($site->meta ?? [], ['site_spec_applied_hash' => $hash])]);
        $toAttach = $runPackageParts ? $this->downloadsToAttach($spec, $site, $pagesBySlug, $writable, $downloads) : [];
        RememberSiteSpecWritesAction::run($spec, $site, $pagesBySlug, $plan, RememberSiteSpecWritesAction::mediaPlaces($site, $pagesBySlug, $toAttach));
        $site->save();
        RecordImportedPageVersionsAction::run($site);

        // Last, so a failure above leaves no stored files behind to be orphaned by the rollback.
        AttachSiteSpecMediaAction::run($site, $pagesBySlug, $toAttach);

        return $plan;
    }

    /**
     * Only media that is not already attached (the same image, whether it came from this spec's URL or was uploaded on the site), and, for a private spec, only media for
     * pages the spec just created or updated as drafts: its images must not reach a
     * live page, and its site logo must not reach a live site. An image somebody uploaded
     * stays, and so does the empty place of one somebody took away.
     *
     * @param  array<string, Page>  $pagesBySlug
     * @param  list<string>  $writable
     * @param  list<SiteSpecMediaDownload>  $downloads
     * @return list<SiteSpecMediaDownload>
     */
    private function downloadsToAttach(CapellSiteSpecData $spec, Site $site, array $pagesBySlug, array $writable, array $downloads): array
    {
        $private = $spec->initialVisibility === 'private';

        return array_values(array_filter($downloads, function (SiteSpecMediaDownload $download) use ($private, $site, $pagesBySlug, $writable): bool {
            if ($private && ($download->pageSlug === null || ! in_array($download->pageSlug, $writable, true))) {
                return false;
            }

            $owner = $download->pageSlug === null ? $site : ($pagesBySlug[$download->pageSlug] ?? null);

            if ($owner === null) {
                return false;
            }

            // The page uses a picture straight from Media, which an upload of its own would lie behind, unseen.
            if (PictureInMedia::namedBy($owner, $download->collection) !== null) {
                return false;
            }

            $first = $owner->getFirstMedia($download->collection->value);

            if (! $first instanceof Media) {
                return SiteSpecWrites::mayWrite($site, RememberSiteSpecWritesAction::mediaPlace($owner, $download->collection->value), null);
            }

            return ! SiteSpecAttachedMedia::matches($first, $download)
                && ($first->getCustomProperty('capell.site_spec.source_hash') !== null || SiteSpecWrites::mayWrite($site, RememberSiteSpecWritesAction::mediaPlace($owner, $download->collection->value), $first->uuid));
        }));
    }

    private function createPage(PageCreator $creator, CapellSiteSpecPageData $pageSpec, CapellSiteSpecData $spec, Site $site, Language $language, bool $hideDrafts): Page
    {
        $public = $spec->initialVisibility === 'public';
        $data = SiteSpecPageDataFactory::make($pageSpec, $language, false, $public || ! $hideDrafts);

        if (! $public) {
            $data['visible_from'] = PublishSentinel::draftValue()->toDateString();
        }

        $page = $creator->createPage($data, $site, collect([$language]));

        throw_unless($page instanceof Page, RuntimeException::class, sprintf('Site spec page [%s] did not resolve to a Capell page model.', $pageSpec->slug));
        SetupPageUrlsAction::run($page);
        ApplySiteSpecPagePropertiesAction::run($page, $pageSpec->slug, $pageSpec->properties, (int) $language->getKey());

        return $page;
    }

    private function updatePage(CapellSiteSpecPageData $pageSpec, Page $page, Translation $translation, SiteSpecPlanItemData $item): void
    {
        if (in_array('name', $item->changes, true)) {
            $page->update(['name' => $pageSpec->name]);
        }

        if (array_filter($item->changes, static fn (string $field): bool => str_starts_with($field, 'properties.')) !== []) {
            $properties = array_filter($pageSpec->properties, static fn (string $key): bool => in_array('properties.' . $key, $item->changes, true), ARRAY_FILTER_USE_KEY);
            ApplySiteSpecPagePropertiesAction::run($page, $pageSpec->slug, $properties, $translation->language_id);
        }

        if (in_array('content', $item->changes, true)) {
            SiteSpecPageContent::matchContentStructure($page, $pageSpec);
        }

        $translationChanges = array_filter([
            'title' => in_array('title', $item->changes, true) ? $pageSpec->title : null,
            'content' => in_array('content', $item->changes, true) ? SiteSpecPageContent::body($pageSpec) : null,
        ], static fn (string|array|null $value): bool => $value !== null);

        if ($translationChanges !== []) {
            $translation->update($translationChanges);
        }

        // The words are a row of their own, so writing them records no version. One here keeps the version before in reach:
        // History offers a way back to every version but the newest.
        if (resolve(EventSourcedRegistry::class)->isRegistered($page) && ! resolve(RollbackService::class)->isRecorded($page)) {
            RecordPageVersionAction::run($page, PageVersionSource::Import);
        }
    }
}
