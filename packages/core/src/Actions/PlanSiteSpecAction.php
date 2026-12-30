<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Actions\FirstRun\ResolveGuidedSetupStateAction;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Data\SiteSpec\CapellSiteSpecPageData;
use Capell\Core\Data\SiteSpec\SiteSpecPlanChangeData;
use Capell\Core\Data\SiteSpec\SiteSpecPlanData;
use Capell\Core\Data\SiteSpec\SiteSpecPlanItemData;
use Capell\Core\Enums\SiteSpecPlanAction;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Core\Support\SiteSpec\SiteSpecPageContent;
use Capell\Core\Support\SiteSpec\SiteSpecPageSlug;
use Capell\Core\Support\SiteSpec\SiteSpecWrites;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * Works out what applying a SiteSpec would do to a site, and writes nothing.
 * Pages are matched by slug. With no site, every page would be created. A page
 * that is live or scheduled is left alone by a private spec, so applying one
 * cannot publish private copy. What somebody changed or made on the site stays:
 * an update is planned only where the site still holds what a spec left there.
 */
final class PlanSiteSpecAction
{
    use AsFake;
    use AsObject;

    public function handle(CapellSiteSpecData $spec, ?Site $site = null): SiteSpecPlanData
    {
        // The plan refuses what apply refuses, so a plan that succeeds can be applied.
        AssertSiteSpecCanBeAppliedAction::run($spec, $site);

        $existing = $site instanceof Site ? $this->existingPagesBySlug($spec, $site) : [];
        $items = [];

        foreach ($spec->pages as $pageSpec) {
            $match = $existing[SiteSpecPageSlug::for($pageSpec)] ?? null;
            $items[] = $this->pageItem($pageSpec, $match['page'] ?? null, $match['translation'] ?? null, $spec->initialVisibility === 'private', $site, $spec);
        }

        $themeItem = $site instanceof Site ? $this->themeItem($spec, $site) : null;

        if ($themeItem instanceof SiteSpecPlanItemData) {
            $items[] = $themeItem;
        }

        $held = $spec->initialVisibility === 'private' && array_filter(
            $items,
            static fn (SiteSpecPlanItemData $item): bool => $item->note === SiteSpecPlanItemData::NOTE_LIVE_PAGE_HELD,
        ) !== [];

        return new SiteSpecPlanData($items, $this->applierKeys($spec), $held);
    }

    /**
     * The site's pages the spec names, found by slug in the spec's language and keyed by that slug.
     * Other pages may share a slug, as a package's archive and author pages do, without being in the way.
     *
     * @return array<string, array{page: Page, translation: Translation}>
     */
    public function existingPagesBySlug(CapellSiteSpecData $spec, Site $site): array
    {
        $language = Language::query()->where('code', $spec->language->code)->first();

        if (! $language instanceof Language) {
            return [];
        }

        $wanted = array_map(SiteSpecPageSlug::for(...), $spec->pages);
        $pages = [];

        foreach ($site->pages()->with('translations')->get() as $page) {
            $translation = $page->translations->firstWhere('language_id', $language->getKey());
            $slug = $translation instanceof Translation ? ($translation->meta['slug'] ?? null) : null;

            if ($translation instanceof Translation && in_array($slug, $wanted, true)) {
                throw_if(isset($pages[$slug]), RuntimeException::class, sprintf('More than one page on this site uses the slug [%s], so the spec cannot tell which to update.', $slug));
                $pages[$slug] = ['page' => $page, 'translation' => $translation];
            }
        }

        return $pages;
    }

    private function pageItem(CapellSiteSpecPageData $pageSpec, ?Page $page, ?Translation $translation, bool $privateSpec, ?Site $site, CapellSiteSpecData $spec): SiteSpecPlanItemData
    {
        $proposed = ['name' => $pageSpec->name, 'title' => $pageSpec->title, 'content' => SiteSpecPageContent::comparable(SiteSpecPageContent::body($pageSpec))];

        if (! $page instanceof Page || ! $translation instanceof Translation) {
            return new SiteSpecPlanItemData('page', $pageSpec->slug, SiteSpecPlanAction::Create, differences: array_map(
                static fn (string $field, string $after): SiteSpecPlanChangeData => new SiteSpecPlanChangeData($field, null, $after),
                array_keys($proposed),
                array_values($proposed),
            ));
        }

        // The body is compared after the sanitising an apply would do, so content that
        // differs only in markup the import would strip is not rewritten. Blocks compare
        // with their keys sorted, as a spec file writes them. A block body never matches
        // an HTML spec.
        $current = [
            'name' => $page->name,
            'title' => $translation->title,
            'content' => SiteSpecPageContent::comparable($translation->content),
        ];
        $differences = [];
        $kept = [];
        // Nobody wrote the words an install leaves on its home page.
        $installWords = $site instanceof Site && ResolveGuidedSetupStateAction::holdsInstallWords($site, $page);
        $mayWrite = static fn (string $field, mixed $stored): bool => ! $site instanceof Site || $installWords
            || SiteSpecWrites::mayWrite($site, RememberSiteSpecWritesAction::pagePlace($page, $translation, $field), $stored);

        foreach ($proposed as $field => $after) {
            if ($current[$field] !== $after) {
                $differences[] = new SiteSpecPlanChangeData($field, $current[$field], $after);

                if (! $mayWrite($field, $current[$field])) {
                    $kept[] = $field;
                }
            }
        }

        $language = Language::query()->where('code', $spec->language->code)->first();

        foreach (ApplySiteSpecPagePropertiesAction::make()->differences($page, $pageSpec->slug, $pageSpec->properties, $language?->getKey()) as $key => $difference) {
            $differences[] = new SiteSpecPlanChangeData('properties.' . $key, $difference['before'], $difference['after']);

            if (! $mayWrite('properties.' . $key, $difference['stored'])) {
                $kept[] = 'properties.' . $key;
            }
        }

        $changes = array_map(static fn (SiteSpecPlanChangeData $difference): string => $difference->field, $differences);

        if ($changes === []) {
            return new SiteSpecPlanItemData('page', $pageSpec->slug, SiteSpecPlanAction::Skip);
        }

        // A private spec must not push its copy onto a page that is live or scheduled.
        if ($privateSpec && ! PublishSentinel::isDraftValue($page->visible_from)) {
            // Guided setup writes the person's home page over the placeholder when they publish.
            if ($site instanceof Site && Page::query()->homePage()->whereKey($page->getKey())->exists() && ResolveGuidedSetupStateAction::isPlaceholderHome($site, $page)) {
                return new SiteSpecPlanItemData('page', $pageSpec->slug, SiteSpecPlanAction::Skip, $changes, SiteSpecPlanItemData::NOTE_PLACEHOLDER_HOME_KEPT, $differences);
            }

            return new SiteSpecPlanItemData('page', $pageSpec->slug, SiteSpecPlanAction::Skip, $changes, SiteSpecPlanItemData::NOTE_LIVE_PAGE_HELD, $differences);
        }

        return $this->leavingAlone('page', $pageSpec->slug, $differences, $kept);
    }

    /**
     * @param  list<SiteSpecPlanChangeData>  $differences
     * @param  list<string>  $kept
     */
    private function leavingAlone(string $kind, string $key, array $differences, array $kept): SiteSpecPlanItemData
    {
        $written = array_values(array_filter($differences, static fn (SiteSpecPlanChangeData $difference): bool => ! in_array($difference->field, $kept, true)));

        if ($written === []) {
            return new SiteSpecPlanItemData($kind, $key, SiteSpecPlanAction::Skip, $kept, $kept === [] ? null : SiteSpecPlanItemData::NOTE_EDITED_HERE_KEPT, $differences, $kept);
        }

        return new SiteSpecPlanItemData(
            $kind,
            $key,
            SiteSpecPlanAction::Update,
            array_map(static fn (SiteSpecPlanChangeData $difference): string => $difference->field, $written),
            differences: $written,
            kept: $kept,
        );
    }

    private function themeItem(CapellSiteSpecData $spec, Site $site): ?SiteSpecPlanItemData
    {
        $theme = $site->theme;

        if ($theme === null || $theme->key !== $spec->theme->key) {
            return null;
        }

        $differences = MergeSiteSpecThemeSettingsAction::make()->differences($theme, $spec);

        $kept = array_values(array_filter(
            array_map(static fn (SiteSpecPlanChangeData $difference): ?string => SiteSpecWrites::mayWrite($site, RememberSiteSpecWritesAction::themePlace($theme, $difference->field), $difference->before) ? null : $difference->field, $differences),
        ));

        return $this->leavingAlone('theme', $theme->key, $differences, $kept);
    }

    /** @return list<string> */
    private function applierKeys(CapellSiteSpecData $spec): array
    {
        $keys = $spec->navigations === [] ? [] : ['navigation'];

        foreach (array_keys($spec->packageData) as $key) {
            if (! in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }
}
