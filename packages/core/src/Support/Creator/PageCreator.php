<?php

declare(strict_types=1);

namespace Capell\Core\Support\Creator;

use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Contracts\ModelInterceptors\PageInterceptorInterface;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\PageCreatable;
use Capell\Core\Enums\LayoutEnum;
use Capell\Core\Enums\PageTypeEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Slug\SlugGenerator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PageCreator implements PageCreatable
{
    /**
     * HTTP error statuses seeded with per-status copy on the error page.
     *
     * Mirrors Capell\Frontend\Enums\ErrorPageStatusEnum but kept as a plain
     * list here so core stays free of any frontend dependency.
     *
     * @var array<int, string>
     */
    private const array ERROR_PAGE_STATUSES = ['401', '402', '403', '404', '419', '429', '500', '503'];

    protected LayoutCreator $layoutCreator;

    /**
     * @var class-string<Layout>
     */
    protected string $layoutModel = Layout::class;

    /**
     * @var class-string<Page>
     */
    protected string $pageModel = Page::class;

    protected BlueprintCreator $typeCreator;

    /**
     * @var class-string<Blueprint>
     */
    protected string $typeModel = Blueprint::class;

    public function __construct()
    {
        $this->layoutCreator = resolve(LayoutCreator::class);
        $this->typeCreator = resolve(BlueprintCreator::class);
    }

    public function findErrorPage(Site $site): ?Page
    {
        return $this->pageModel::query()
            ->where('site_id', $site->id)
            ->where('blueprint_id', $this->getPageType(PageTypeEnum::NotFound)->id)
            ->whereNull('parent_id')
            ->first();
    }

    /**
     * @param  Collection<int, Language>|null  $languages
     */
    public function createErrorPage(Site $site, ?Collection $languages = null): Page
    {
        $languages ??= $site->languages;
        $type = $this->getPageType(PageTypeEnum::NotFound);
        $layout = $this->getLayout(LayoutEnum::System);

        $defaults = [
            'layout_id' => $layout->id,
            'site_id' => $site->id,
            'blueprint_id' => $type->id,
            'name' => __('capell::generic.page_not_found'),
            'meta' => [
                'robots' => ['noindex' => true],
            ],
        ];

        return DB::transaction(function () use ($defaults, $languages, $site, $type): Page {
            // Presentation is mutable; the site's system-page type is its identity.
            $existing = $this->findErrorPage($site);
            $defaults = array_replace(
                $defaults,
                $existing?->only(['layout_id', 'name']) ?? [],
            );
            $defaults['meta'] = array_replace_recursive($defaults['meta'], $existing->meta ?? []);

            $page = CapellCore::createOrUpdateModel(
                $this->pageModel,
                [
                    'site_id' => $site->id,
                    'blueprint_id' => $type->id,
                    'parent_id' => null,
                ],
                fn (array $data): array => CapellCore::mergeModelInterceptorData($defaults, $data),
                PageInterceptorInterface::class,
            );

            $languages->each(function (Language $language) use ($page): void {
                $page->translations()->firstOrCreate([
                    'language_id' => $language->id,
                ], [
                    'title' => __('capell::generic.page_not_found', [], $this->localeOf($language)),
                    'content' => __('capell::generic.page_not_found_content', [], $this->localeOf($language)),
                    'meta' => [
                        'slug' => 'not-found',
                        'description' => __('capell::generic.page_not_found_meta_description', [], $this->localeOf($language)),
                        'error_status_copy' => $this->errorStatusCopyDefaults($this->localeOf($language)),
                    ],
                ]);
            });

            SetupPageUrlsAction::run($page);

            return $page;
        });
    }

    /**
     * @param  Collection<int, Language>|null  $languages
     */
    public function createMaintenancePage(Site $site, ?Collection $languages = null): Page
    {
        $languages ??= $site->languages;
        $type = $this->getPageType(PageTypeEnum::Maintenance);
        $layout = $this->getLayout(LayoutEnum::System);

        $defaults = [
            'layout_id' => $layout->id,
            'site_id' => $site->id,
            'blueprint_id' => $type->id,
            'name' => __('capell::generic.maintenance'),
            'meta' => [
                'robots' => ['noindex' => true],
            ],
        ];

        return DB::transaction(function () use ($defaults, $languages, $site, $type): Page {
            // Presentation is mutable; the site's system-page type is its identity.
            $existing = $this->pageModel::query()
                ->where('site_id', $site->id)
                ->where('blueprint_id', $type->id)
                ->whereNull('parent_id')
                ->first();
            $defaults = array_replace(
                $defaults,
                $existing?->only(['layout_id', 'name']) ?? [],
            );
            $defaults['meta'] = array_replace_recursive($defaults['meta'], $existing->meta ?? []);

            $page = CapellCore::createOrUpdateModel(
                $this->pageModel,
                [
                    'site_id' => $site->id,
                    'blueprint_id' => $type->id,
                    'parent_id' => null,
                ],
                fn (array $data): array => CapellCore::mergeModelInterceptorData($defaults, $data),
                PageInterceptorInterface::class,
            );

            $languages->each(function (Language $language) use ($page): void {
                $page->translations()->firstOrCreate([
                    'language_id' => $language->id,
                ], [
                    'title' => __('capell::generic.maintenance', [], $this->localeOf($language)),
                    'content' => __('capell::generic.maintenance_content', [], $this->localeOf($language)),
                    'meta' => [
                        'slug' => 'maintenance',
                        'description' => __('capell::generic.maintenance_meta_description', [], $this->localeOf($language)),
                    ],
                ]);
            });

            SetupPageUrlsAction::run($page);

            return $page;
        });
    }

    /**
     * @param  Collection<int, Language>  $languages
     */
    public function createHomePage(Site $site, Collection $languages): Page
    {
        return DB::transaction(function () use ($languages, $site): Page {
            $page = $this->existingHomePage($site);

            if ($page instanceof Page) {
                $languages = $this->languagesWithoutHome($page, $site, $languages);
            } else {
                $defaults = [
                    'layout_id' => $this->getLayout(LayoutEnum::Home)->id,
                    'site_id' => $site->id,
                    'blueprint_id' => $this->getPageType(PageTypeEnum::Home)->id,
                    'name' => __('capell::generic.home'),
                    'order' => 1,
                ];

                $page = CapellCore::createOrUpdateModel(
                    $this->pageModel,
                    Arr::only($defaults, ['layout_id', 'site_id', 'blueprint_id']),
                    fn (array $data): array => CapellCore::mergeModelInterceptorData($defaults, $data),
                    PageInterceptorInterface::class,
                );
            }

            $languages->each(function (Language $language) use ($page, $site): void {
                $title = $site->name;

                $page->translations()->firstOrCreate([
                    'language_id' => $language->id,
                ], [
                    'title' => $title,
                    'content' => sprintf('<p>Welcome to %s</p>', $title),
                    'meta' => [
                        'slug' => '/',
                        'description' => __('capell::generic.home_meta_description', ['site' => $title], $this->localeOf($language)),
                        'label' => __('capell::generic.home', [], $this->localeOf($language)),
                        'title' => ':site',
                        'hero' => sprintf('<p>Welcome to %s</p>', $title),
                    ],
                ]);
            });

            SetupPageUrlsAction::run($page);

            return $page;
        });
    }

    /**
     * @param  Collection<int, Language>|null  $languages
     */
    public function createWelcomePage(Site $site, ?Collection $languages = null): Page
    {
        $languages ??= $site->languages;
        $type = $this->getPageType(PageTypeEnum::Default);
        $layout = $this->getLayout(LayoutEnum::Default);

        $defaults = [
            'layout_id' => $layout->id,
            'site_id' => $site->id,
            'blueprint_id' => $type->id,
            'name' => __('capell::generic.welcome'),
            'meta' => [
                'robots' => ['noindex' => true],
            ],
        ];

        return DB::transaction(function () use ($defaults, $languages, $layout, $site, $type): Page {
            $page = CapellCore::createOrUpdateModel(
                $this->pageModel,
                [
                    'layout_id' => $layout->id,
                    'site_id' => $site->id,
                    'blueprint_id' => $type->id,
                ],
                fn (array $data): array => CapellCore::mergeModelInterceptorData($defaults, $data),
                PageInterceptorInterface::class,
            );

            $languages->each(function (Language $language) use ($page): void {
                $page->translations()->firstOrCreate([
                    'language_id' => $language->id,
                ], [
                    'title' => __('capell::generic.welcome', [], $this->localeOf($language)),
                    'content' => __('capell::generic.welcome_content', [], $this->localeOf($language)),
                    'meta' => [
                        'slug' => 'welcome',
                        'description' => __('capell::generic.welcome_meta_description', [], $this->localeOf($language)),
                    ],
                ]);
            });

            SetupPageUrlsAction::run($page);

            return $page;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  Collection<int, Language>  $languages
     */
    public function createPage(array $data, Site $site, Collection $languages): Pageable
    {
        $meta = $data['meta'] ?? [];
        $meta['image_id'] = $data['image_id'] ?? ($meta['image_id'] ?? null);

        $defaults = [
            'name' => $data['name'],
            'layout_id' => $data['layout_id'] ?? $this->getLayout($data['layout_key'] ?? LayoutEnum::Default)->id,
            'site_id' => $site->id,
            'blueprint_id' => $data['blueprint_id'] ?? $this->getPageType($data['type_key'] ?? PageTypeEnum::Default)->id,
            'parent_id' => $data['parent_id'] ?? null,
            'meta' => $meta,
            'visible_from' => $data['visible_from'] ?? null,
            'content_structure_override' => $data['content_structure_override'] ?? null,
        ];

        /** @var Page $page */
        $page = DB::transaction(function () use ($data, $defaults, $languages, $site): Page {
            $page = CapellCore::createOrUpdateModel(
                $this->pageModel,
                [
                    'name' => $data['name'],
                    'layout_id' => $defaults['layout_id'],
                    'site_id' => $site->id,
                    'blueprint_id' => $defaults['blueprint_id'],
                    'parent_id' => $defaults['parent_id'],
                ],
                fn (array $data): array => CapellCore::mergeModelInterceptorData($defaults, $data),
                PageInterceptorInterface::class,
            );

            $languages->each(function (Language $language) use ($data, $page): void {
                $translation_data = $data['translations'][$language->code] ?? [];

                $meta = $translation_data['meta'] ?? [];
                $meta['summary'] = $translation_data['summary'] ?? null;

                if (isset($translation_data['link_text'])) {
                    $meta['link_text'] = $translation_data['link_text'];
                }

                if (! isset($meta['slug'])) {
                    $meta['slug'] = $translation_data['slug'] ?? SlugGenerator::slug($data['name']);
                }

                $attributes = [
                    'title' => $translation_data['title'] ?? $data['name'],
                    'content' => $translation_data['content'] ?? null,
                    'meta' => $meta,
                    'language_id' => $language->id,
                ];

                $translation = $page->translations()->firstOrNew(['language_id' => $language->id]);

                $translation->fill($attributes);

                if (isset($data['user_id'])) {
                    $translation->forceFill([
                        'created_by' => $data['user_id'],
                        'updated_by' => $data['user_id'],
                    ]);
                }

                $translation->save();
            });

            return $page;
        });

        return $page;
    }

    protected function getLayout(LayoutEnum|string $key): Layout
    {
        if ($key instanceof LayoutEnum) {
            $key = $key->value;
        }

        $layout = $this->layoutModel::query()->firstWhere('key', $key);

        if ($layout !== null) {
            return $layout;
        }

        return $this->layoutCreator->create($key);
    }

    protected function getPageType(string|PageTypeEnum $key): Blueprint
    {
        $type = $this->typeQuery()->where('key', $key)->pageType()->first();

        if ($type !== null) {
            return $type;
        }

        if ($key instanceof PageTypeEnum) {
            $key = $key->value;
        }

        return $this->typeCreator->createPageType($key);
    }

    /** A visitor reads these words, so they are in the language of the page and not in that of whoever creates it. */
    private function localeOf(Language $language): string
    {
        return filled($language->locale) ? $language->locale : (string) $language->code;
    }

    /**
     * Per-status headline + description defaults keyed by HTTP status.
     *
     * Note: numeric-string status keys are coerced to integer array keys by PHP,
     * so consumers must look them up as integers (e.g. $copy[500]).
     *
     * @return array<int, array{headline: string, description: string}>
     */
    private function errorStatusCopyDefaults(string $locale): array
    {
        $copy = [];

        foreach (self::ERROR_PAGE_STATUSES as $status) {
            $copy[$status] = [
                'headline' => (string) __(sprintf('capell::generic.error_%s_headline', $status), [], $locale),
                'description' => (string) __(sprintf('capell::generic.error_%s_description', $status), [], $locale),
            ];
        }

        return $copy;
    }

    /**
     * @return Builder<Blueprint>
     */
    private function typeQuery(): Builder
    {
        return $this->typeModel::query();
    }

    /** The page at the site's root address is its home page, whatever layout, type and name it was given since. */
    private function existingHomePage(Site $site): ?Page
    {
        $pageIds = $this->rootAddresses($site)
            ->where('pageable_type', (new Page)->getMorphClass())
            ->orderByDesc('status')
            ->orderBy('id')
            ->pluck('pageable_id');

        foreach ($pageIds as $pageId) {
            $page = $this->pageModel::query()->whereKey($pageId)->first();

            if ($page instanceof Page) {
                return $page;
            }
        }

        return $this->pageModel::query()->where('site_id', $site->getKey())->homePage()->orderBy('id')->first();
    }

    /**
     * The languages the home page is still to be written in: neither this page nor another one at the root has them.
     *
     * @param  Collection<int, Language>  $languages
     * @return Collection<int, Language>
     */
    private function languagesWithoutHome(Page $page, Site $site, Collection $languages): Collection
    {
        $taken = $page->translations()->pluck('language_id')
            ->merge($this->rootAddresses($site)->pluck('language_id'))
            ->all();

        return $languages->reject(fn (Language $language): bool => in_array($language->getKey(), $taken, true));
    }

    /** @return Builder<PageUrl> */
    private function rootAddresses(Site $site): Builder
    {
        return PageUrl::query()->where('site_id', $site->getKey())->where('url', '/');
    }
}
