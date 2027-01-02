<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Aimeos\Nestedset\Collection as NestedsetCollection;
use Capell\Core\Actions\Media\BringPictureToSiteAction;
use Capell\Core\Actions\SiteDomains\NormalizeSiteDomainInputAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Events\SiteReplicated;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Media\PictureInMedia;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * @method static Site run(Site $source, array<string, mixed> $formData = [])
 */
class SiteReplicatedAction
{
    use AsFake;
    use AsObject;

    /** @var array<int, int> the new site's copy of each picture that it and its pages use from Media, by the number of the original */
    private array $broughtPictures = [];

    /**
     * @param  array<string, mixed>  $formData
     */
    public function handle(Site $source, array $formData = []): Site
    {
        $this->broughtPictures = [];
        $sourceSite = Site::query()->findOrFail((int) $source->getKey());

        $sourceAttributes = $sourceSite->getAttributes();
        $fillableInput = array_intersect_key($formData, array_flip((new Site)->getFillable()));

        if (isset($sourceAttributes['default'])) {
            $fillableInput['default'] = 0;
        }

        $replica = $sourceSite->duplicate(['uuid' => Str::uuid()->toString()]);
        throw_if($replica === null, RuntimeException::class, 'Site could not be duplicated.');

        $replica->fill($fillableInput);

        // Setup and go-live belong to the source site; the copy starts with neither.
        $meta = is_array($replica->meta) ? $replica->meta : [];
        unset($meta['guided_setup']);
        Arr::forget($meta, 'first_run.published_at');
        $replica->meta = $meta;

        if ($sourceSite->timestamps) {
            $replica->created_at = CarbonImmutable::now();
            $replica->updated_at = CarbonImmutable::now();
        }

        $replica->save();
        $this->copyOwnFiles($sourceSite, $replica);
        $this->bringPictures($sourceSite, $replica);

        $replacementPages = $this->replicateRelations($sourceSite, $replica, $formData);

        event(new SiteReplicated($sourceSite, $replica, $formData, $replacementPages));

        return $replica;
    }

    /**
     * What was uploaded to the site itself, such as an older logo, with its file and its words. The pictures in its
     * Media stay behind: those that the site and its pages use are brought along one by one.
     */
    private function copyOwnFiles(Site $source, Site $replica): void
    {
        $uploads = Media::query()
            ->with('translations')
            ->whereMorphedTo('model', $source)
            ->where('collection_name', '!=', PictureInMedia::COLLECTION)
            ->get();

        foreach ($uploads as $upload) {
            $copy = $this->copyOwnFile($upload, $replica);

            if (! $copy instanceof Media) {
                continue;
            }

            foreach ($upload->translations as $words) {
                $copy->translations()->save($words->replicate());
            }
        }

        $replica->unsetRelation('media');
    }

    private function copyOwnFile(Media $upload, Site $replica): ?Media
    {
        // A film on another service has no file here.
        if ($upload->isExternalVideo()) {
            $copy = $upload->replicate();
            $copy->setAttribute('model_id', $replica->getKey());
            $copy->setAttribute('uuid', (string) Str::uuid());
            $copy->save();

            return $copy;
        }

        // An upload that has lost its file has nothing to copy, and must not stop the site.
        if (! Storage::disk($upload->disk)->exists($upload->getPathRelativeToRoot())) {
            return null;
        }

        $copy = $upload->copy($replica, $upload->collection_name, $upload->disk);

        return $copy instanceof Media ? $copy : null;
    }

    /** The logo and the share picture that the source has chosen from its Media. The copy was stored without them. */
    private function bringPictures(Site $source, Site $replica): void
    {
        foreach (PictureInMedia::PLACES_OF_A_SITE as $place) {
            $pictureId = PictureInMedia::namedBy($source, $place);

            if ($pictureId !== null) {
                $this->broughtPictures = BringPictureToSiteAction::run($replica, $pictureId, (int) $source->getKey(), $this->broughtPictures, $place);
            }
        }

        if ($replica->isDirty()) {
            $replica->save();
        }
    }

    /**
     * @param  array<string, mixed>  $formData
     * @return array<int|string, Page>
     */
    private function replicateRelations(Site $source, Site $replica, array $formData): array
    {
        $languages = $this->resolveLanguages($source, $formData);

        $languages->each(fn (Language $language) => $this->replicateSiteTranslation($source, $replica, $language));

        $this->replicateDomains($replica, $formData['site_domains'] ?? []);

        $replacementPages = [];

        if (($formData['copy_pages'] ?? null) === true) {
            $replacementPages = $this->replicatePageTree($source, $replica, $languages);
        } elseif (($formData['setup_pages'] ?? null) === true
            && isset($formData['auto_create_pages'])
            && is_array($formData['auto_create_pages'])
            && $formData['auto_create_pages'] !== []
        ) {
            $this->createDefaultPages($replica, $formData['auto_create_pages']);
        }

        return $replacementPages;
    }

    /**
     * @param  array<string, mixed>  $formData
     * @return Collection<int, Language>
     */
    private function resolveLanguages(Site $source, array $formData): Collection
    {
        $ids = [];
        if (isset($formData['language_id'])) {
            $ids[] = $formData['language_id'];
        }

        if (isset($formData['languages'])) {
            $ids = array_merge($ids, (array) $formData['languages']);
        } elseif (! isset($formData['language_id'])) {
            $ids = array_merge($ids, $source->languages->pluck('id')->all());
        }

        $ids = array_unique(array_filter($ids, static fn (mixed $id): bool => $id !== null && $id !== ''));

        return Language::query()->whereIn('id', $ids)->get();
    }

    /**
     * @param  array<int, array<string, mixed>>  $domains
     */
    private function replicateDomains(Site $site, array $domains): void
    {
        $isFirst = true;

        foreach ($domains as $domain) {
            $domainInput = NormalizeSiteDomainInputAction::run((string) ($domain['url'] ?? ''));

            $site->siteDomains()->create([
                'language_id' => $domain['language_id'] ?? null,
                'scheme' => $domainInput->scheme,
                'domain' => $domainInput->host,
                'port' => $domainInput->port,
                'path' => $domainInput->persistencePath(),
                'default' => $isFirst,
            ]);

            $isFirst = false;
        }
    }

    /**
     * @param  Collection<int, Language>  $languages
     * @return array<int|string, Page>
     */
    private function replicatePageTree(Site $source, Site $replica, Collection $languages): array
    {
        $replacementPages = [];

        /** @var Builder<Page> $pagesQuery */
        $pagesQuery = $source->pages()->getQuery();

        $pagesQuery = collect(app()->tagged('capell-admin:page-table-extender'))
            ->reduce(
                fn (Builder $carry, object $extender): Builder => method_exists($extender, 'modifyQuery')
                    ? $extender->modifyQuery($carry)
                    : $carry,
                $pagesQuery,
            );

        $pages = new NestedsetCollection($pagesQuery->with(['translations.language', 'pageUrls'])->orderBy('_lft')->orderBy('id')->get()->all());

        // Every page whose parent is not copied starts a branch, so no page is left behind when the tree numbers are wrong.
        $copied = array_flip($pages->modelKeys());
        $tree = $pages->linkNodes()->reject(fn (Model $page): bool => $page instanceof Page && isset($copied[$page->parent_id ?? 0]));

        foreach ($tree as $page) {
            if (! $page instanceof Page) {
                continue;
            }

            $replacementPages = $this->replicatePage(
                $page,
                $replica,
                $languages,
                $replacementPages,
                fallbackLanguageId: $source->language_id,
            );
        }

        return $replacementPages;
    }

    /**
     * @param  Collection<int, Language>  $languages
     * @param  array<int|string, Page>  $replacementPages
     * @return array<int|string, Page>
     */
    private function replicatePage(
        Page $page,
        Site $site,
        Collection $languages,
        array $replacementPages,
        int $fallbackLanguageId,
        ?Page $parentPage = null,
    ): array {
        $replica = $page->duplicateExcept(['deleted_at', 'deleted_by']);

        $replica->site()->associate($site);

        if ($parentPage instanceof Page) {
            $replica->parent()->associate($parentPage);
        } else {
            $replica->parent_id = null;
        }

        $replica->saveQuietly();

        $replacementPages[$page->id] = $replica;

        $languages->each(function (Language $language) use ($page, $replica): void {
            $this->replicateTranslation($page, $replica, $language);
        });

        $languages->each(function (Language $language) use ($page, $replica, $fallbackLanguageId): void {
            $this->replicatePageUrl($page, $replica, $language, $fallbackLanguageId);
        });

        $pictureId = PictureInMedia::namedBy($page);

        if ($pictureId !== null && $page->site_id !== null) {
            $this->broughtPictures = BringPictureToSiteAction::run($replica, $pictureId, (int) $page->site_id, $this->broughtPictures);
        }

        $replica->save();

        if ($page->children->isNotEmpty()) {
            $page->children->each(function (Page $child) use ($site, $languages, &$replacementPages, $replica, $fallbackLanguageId): void {
                $childReplicaMap = $this->replicatePage(
                    $child,
                    $site,
                    $languages,
                    $replacementPages,
                    fallbackLanguageId: $fallbackLanguageId,
                    parentPage: $replica,
                );

                $replacementPages = $childReplicaMap;
            });
        }

        return $replacementPages;
    }

    /**
     * @template TDeclaringModel of Model
     *
     * @param  Pageable<TDeclaringModel>  $page
     */
    private function replicatePageUrl(Pageable $page, Page $replica, Language $language, int $fallbackLanguageId): void
    {
        $pageUrl = $this->canonicalPageUrl($page, $language->id)
            ?? $this->canonicalPageUrl($page, $fallbackLanguageId)
            ?? $page->pageUrls()->make();

        $urlReplica = PageUrl::query()
            ->where('site_id', $replica->site_id)
            ->where('language_id', $language->id)
            ->where('pageable_type', $replica->getMorphClass())
            ->where('pageable_id', $replica->getKey())
            ->first();

        if (! $urlReplica instanceof PageUrl) {
            /** @var PageUrl $urlReplica */
            $urlReplica = $pageUrl->replicate();
            $urlReplica->language()->associate($language);
            $urlReplica->pageable()->associate($replica);
            $urlReplica->site()->associate($replica->site);
        }

        $urlReplica->fill($pageUrl->only([
            'url',
            'target_url',
            'status_code',
            'is_manual',
            'hit_count',
            'last_hit_at',
            'notes',
            'type',
            'status',
        ]));
        $urlReplica->save();
    }

    /**
     * @template TDeclaringModel of Model
     *
     * @param  Pageable<TDeclaringModel>  $page
     */
    private function canonicalPageUrl(Pageable $page, int $languageId): ?PageUrl
    {
        return $page->pageUrls
            ->where('language_id', $languageId)
            ->whereNull('type')
            ->sortBy('id')
            ->first();
    }

    /**
     * @param  array<int, string>  $pages
     */
    private function createDefaultPages(Site $site, array $pages): void
    {
        if (! app()->bound('capell.admin.create-default-pages-action')) {
            return;
        }

        app()->call(resolve('capell.admin.create-default-pages-action'), [
            'site' => $site,
            'pages' => $pages,
        ]);
    }

    /**
     * @template TDeclaringModel of Model
     *
     * @param  Pageable<TDeclaringModel>  $page
     */
    private function replicateTranslation(Pageable $page, Page $replica, Language $language): void
    {
        if ($replica->translations()->where(['language_id' => $language->id])->first() !== null) {
            return;
        }

        $sourceTranslation = $page->translations->firstWhere('language_id', $language->id)
            ?? $page->translations->first()
            ?? $page->translations()->make();

        /** @var Translation $clone */
        $clone = $sourceTranslation->replicate();
        $clone->language()->associate($language);
        $clone->translatable()->associate($replica);
        $clone->save();
    }

    private function replicateSiteTranslation(Site $source, Site $replica, Language $language): void
    {
        $existing = $source->translations()->firstWhere('language_id', $language->id);

        $attributes = [
            'language_id' => $language->id,
            'translatable_type' => $replica->getMorphClass(),
            'translatable_id' => $replica->id,
        ];

        $values = ['title' => $replica->name];

        if ($existing !== null) {
            $values = array_merge($values, $existing->only(['content', 'meta']));
        }

        $replica->translations()->updateOrCreate($attributes, $values);
    }
}
