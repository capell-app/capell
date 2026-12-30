<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Data\SiteSpec\SiteSpecPlanData;
use Capell\Core\Data\SiteSpec\SiteSpecPlanItemData;
use Capell\Core\Enums\SiteSpecPlanAction;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\SiteSpec\SiteSpecMediaDownload;
use Capell\Core\Support\SiteSpec\SiteSpecPageContent;
use Capell\Core\Support\SiteSpec\SiteSpecWrites;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Notes on the site what a SiteSpec has just left on its pages, theme and images, so the next apply can tell what
 * somebody changed since. Without a plan, as after the first import, everything the spec names is noted as it is.
 *
 * @method static void run(CapellSiteSpecData $spec, Site $site, array<string, Page> $pagesBySlug, ?SiteSpecPlanData $plan = null, list<string> $attached = [])
 */
final class RememberSiteSpecWritesAction
{
    use AsFake;
    use AsObject;

    public static function pagePlace(Page $page, Translation $translation, string $field): string
    {
        return sprintf('page:%s:%s:%s', $page->getKey(), $translation->getKey(), $field);
    }

    public static function themePlace(Theme $theme, string $field): string
    {
        return sprintf('theme:%s:%s', $theme->key, $field);
    }

    public static function mediaPlace(Site|Page $owner, string $collection): string
    {
        return $owner instanceof Page ? sprintf('media:page:%s:%s', $owner->getKey(), $collection) : 'media:site:' . $collection;
    }

    /** Notes the words of one page as a spec's, for a writer that has just put them there. */
    public static function rememberWords(Site $site, Page $page, Translation $translation): void
    {
        foreach (self::words($page, $translation) as $field => $value) {
            SiteSpecWrites::remember($site, self::pagePlace($page, $translation, $field), $value);
        }
    }

    /**
     * @param  array<string, Page>  $pagesBySlug
     * @param  list<SiteSpecMediaDownload>  $downloads
     * @return list<string>
     */
    public static function mediaPlaces(Site $site, array $pagesBySlug, array $downloads): array
    {
        return array_map(static fn (SiteSpecMediaDownload $download): string => self::mediaPlace(
            $download->pageSlug === null ? $site : $pagesBySlug[$download->pageSlug],
            $download->collection->value,
        ), $downloads);
    }

    /**
     * @param  array<string, Page>  $pagesBySlug
     * @param  list<string>  $attached  The places, named by {@see self::mediaPlace()}, that hold the spec's image now.
     */
    public function handle(CapellSiteSpecData $spec, Site $site, array $pagesBySlug, ?SiteSpecPlanData $plan = null, array $attached = []): void
    {
        $leftAlone = [];

        foreach ($plan instanceof SiteSpecPlanData ? $plan->items : [] as $item) {
            $leftAlone[$item->kind . ':' . $item->key] = $this->fieldsLeftAlone($item);
        }

        $language = Language::query()->where('code', $spec->language->code)->first();

        foreach ($spec->pages as $pageSpec) {
            $page = ($pagesBySlug[$pageSpec->slug] ?? null)?->fresh();
            $translation = $page?->translations()->where('language_id', $language?->getKey())->first();
            if (! $page instanceof Page) {
                continue;
            }

            if (! $translation instanceof Translation) {
                continue;
            }

            $stored = self::words($page, $translation);

            foreach (ApplySiteSpecPagePropertiesAction::make()->stored($page, $pageSpec->slug, $pageSpec->properties, $translation->language_id) as $key => $columns) {
                $stored['properties.' . $key] = $columns;
            }

            foreach (array_diff_key($stored, array_flip($leftAlone['page:' . $pageSpec->slug] ?? [])) as $field => $value) {
                SiteSpecWrites::remember($site, self::pagePlace($page, $translation, $field), $value);
            }
        }

        $theme = $site->theme?->fresh();

        if ($theme instanceof Theme && $theme->key === $spec->theme->key) {
            foreach (array_diff_key(MergeSiteSpecThemeSettingsAction::make()->stored($theme, $spec), array_flip($leftAlone['theme:' . $theme->key] ?? [])) as $field => $value) {
                SiteSpecWrites::remember($site, self::themePlace($theme, $field), $value);
            }
        }

        // The image itself says that a spec attached it. This says that one was here, so an image somebody removed stays away.
        foreach ($attached as $place) {
            SiteSpecWrites::remember($site, $place, true);
        }
    }

    /** @return array{name: string, title: string|null, content: string} */
    private static function words(Page $page, Translation $translation): array
    {
        return ['name' => $page->name, 'title' => $translation->title, 'content' => SiteSpecPageContent::comparable($translation->content)];
    }

    /** @return list<string> */
    private function fieldsLeftAlone(SiteSpecPlanItemData $item): array
    {
        return $item->action === SiteSpecPlanAction::Skip ? $item->changes : $item->kept;
    }
}
