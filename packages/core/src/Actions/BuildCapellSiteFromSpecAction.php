<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Actions\Properties\ValidatePromotedPropertyValuesAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Data\SiteSpec\CapellSiteSpecPageData;
use Capell\Core\Events\SiteSpecPrivacyRepairing;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Support\PageVersionContext;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Creator\PageCreator;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Core\Support\SiteSpec\PrivateSiteSpecSourceStore;
use Capell\Core\Support\SiteSpec\SiteSpecApplierRegistry;
use Capell\Core\Support\SiteSpec\SiteSpecHasher;
use Capell\Core\Support\SiteSpec\SiteSpecMediaDownload;
use Capell\Core\Support\SiteSpec\SiteSpecPageDataFactory;
use Capell\Core\Support\SiteSpec\SiteSpecPageSlug;
use Capell\Core\Support\Themes\ThemeInstallDefaultsRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

final class BuildCapellSiteFromSpecAction
{
    use AsFake;
    use AsObject;

    /**
     * The spec's language and theme are shared across every site. Building from a spec reuses an identical
     * row, but refuses to change one that differs unless `$overwriteShared` is set by a caller that is
     * deliberately provisioning those rows.
     *
     * @param  list<string>  $keepPublished
     */
    public function handle(CapellSiteSpecData $spec, bool $repairPrivate = false, array $keepPublished = [], bool $auditPrivate = false, bool $overwriteShared = false): Site
    {
        // Versions created by an import are labelled as such in page history.
        return resolve(PageVersionContext::class)->run(
            PageVersionSource::Import,
            null,
            function () use ($spec, $repairPrivate, $keepPublished, $auditPrivate, $overwriteShared): Site {
                // One build per site name at a time, so the name check and the create cannot interleave.
                $site = Cache::lock('capell:site-spec-build:' . hash('xxh128', mb_strtolower($spec->site->name)), 120)
                    ->block(30, fn (): Site => $this->build($spec, $repairPrivate, $keepPublished, $auditPrivate, $overwriteShared));

                if (! $auditPrivate) {
                    RecordImportedPageVersionsAction::run($site);
                }

                return $site;
            },
        );
    }

    /**
     * @param  list<string>  $keepPublished
     */
    private function build(CapellSiteSpecData $spec, bool $repairPrivate, array $keepPublished, bool $auditPrivate, bool $overwriteShared): Site
    {
        throw_if(($repairPrivate || $auditPrivate) && $spec->initialVisibility !== 'private', RuntimeException::class, 'Privacy audit and repair require the original private spec.');
        $hash = SiteSpecHasher::hash($spec);
        $existing = Site::query()->where('meta->site_spec_hash', $hash)->first();

        if ($existing instanceof Site) {
            if ($auditPrivate) {
                return $existing;
            }

            if ($spec->initialVisibility === 'private' && ($existing->meta['site_spec_privacy_version'] ?? null) !== 2) {
                throw_unless($repairPrivate, RuntimeException::class, (string) __('capell-core::message.site_spec_private_audit_required', ['id' => $existing->id]));
                resolve(PrivateSiteSpecSourceStore::class)->put($hash, $spec);

                return $this->repairPrivateImport($existing, $spec, $keepPublished);
            }

            return $existing;
        }

        throw_if($repairPrivate || $auditPrivate, RuntimeException::class, 'No existing import matches this original spec. No repair was applied.');

        throw_if($spec->initialVisibility === 'public' && ! $spec->acknowledgePublic, RuntimeException::class, 'Public site specs require explicit acknowledgement.');
        AssertSiteSpecCanBeAppliedAction::run($spec);

        $named = $this->siteNamed($spec);

        if ($named instanceof Site) {
            // An edited spec updates the site an earlier spec import created; any other site is refused.
            $this->assertCreatedFromSpec($named, $spec);
            ApplySiteSpecToSiteAction::run($spec, $named);

            return $named->refresh();
        }

        $this->assertSharedRowsUnchanged($spec, $overwriteShared);

        if ($spec->initialVisibility === 'private') {
            resolve(PrivateSiteSpecSourceStore::class)->put($hash, $spec);
        }

        $downloads = FetchSiteSpecMediaAction::run($spec->media);

        try {
            return DB::transaction(function () use ($spec, $hash, $downloads): Site {
                $language = $this->resolveLanguage($spec);
                $theme = $this->buildTheme($spec);

                resolve(ThemeInstallDefaultsRegistry::class)->install($spec->theme->key);

                // Re-checked under the transaction: CreateSiteAction reuses a site by name.
                $raced = $this->siteNamed($spec, lock: true);

                if ($raced instanceof Site) {
                    $this->assertCreatedFromSpec($raced, $spec);

                    throw new RuntimeException((string) __('capell-core::message.site_spec_site_name_raced', ['name' => $spec->site->name, 'id' => $raced->getKey()]));
                }

                $site = CreateSiteAction::run($spec->site->name, null, $language, collect([$language]), $theme);
                $site->meta = array_merge($site->meta ?? [], array_filter([
                    'business_name' => $spec->site->businessName,
                    'organization_type' => $spec->site->organisationType,
                ]), ['site_spec_hash' => $hash], $spec->initialVisibility === 'private' ? ['site_spec_privacy_version' => 2] : []);
                $site->save();

                $creator = resolve(PageCreator::class);
                $pagesBySlug = [];

                foreach ($this->orderedPages($spec) as $index => $page) {
                    $createdPage = $this->createPage($creator, $page, $site, $language, $index === 0, $spec->initialVisibility === 'public');
                    throw_unless($createdPage instanceof Page, RuntimeException::class, sprintf(
                        'Site spec page [%s] did not resolve to a Capell page model.',
                        $page->slug,
                    ));
                    SetupPageUrlsAction::run($createdPage);
                    ApplySiteSpecPagePropertiesAction::run($createdPage, $page->slug, $page->properties, (int) $language->getKey());
                    $pagesBySlug[$page->slug] = $createdPage;
                }

                $appliedSiteSpecKeys = [];

                if ($spec->navigations !== []) {
                    resolve(SiteSpecApplierRegistry::class)->apply('navigation', $spec, $site, $pagesBySlug);
                    $appliedSiteSpecKeys[] = 'navigation';
                }

                foreach (array_keys($spec->packageData) as $key) {
                    if (in_array($key, $appliedSiteSpecKeys, true)) {
                        continue;
                    }

                    resolve(SiteSpecApplierRegistry::class)->apply($key, $spec, $site, $pagesBySlug);
                }

                RememberSiteSpecWritesAction::run($spec, $site, $pagesBySlug, null, RememberSiteSpecWritesAction::mediaPlaces($site, $pagesBySlug, $downloads));
                $site->save();
                AttachSiteSpecMediaAction::run($site, $pagesBySlug, $downloads);

                return $site->refresh();
            });
        } finally {
            $this->deleteDownloads($downloads);
        }
    }

    private function siteNamed(CapellSiteSpecData $spec, bool $lock = false): ?Site
    {
        $query = Site::query()->where('name', $spec->site->name);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * A site an earlier spec import created carries that import's hash. A site
     * without one was made some other way, so the import must not write into it.
     */
    private function assertCreatedFromSpec(Site $site, CapellSiteSpecData $spec): void
    {
        $meta = $site->meta ?? [];
        $fromSpec = is_string($meta['site_spec_hash'] ?? null) || is_string($meta['site_spec_applied_hash'] ?? null);

        throw_unless($fromSpec, RuntimeException::class, (string) __('capell-core::message.site_spec_site_name_taken', [
            'name' => $spec->site->name,
            'id' => $site->getKey(),
        ]));
    }

    /** @param list<SiteSpecMediaDownload> $downloads */
    private function deleteDownloads(array $downloads): void
    {
        foreach ($downloads as $download) {
            if (is_file($download->path)) {
                unlink($download->path);
            }
        }
    }

    /**
     * Creates one spec page. A promoted field checked against its property's
     * rules before the page row is written is reported against the page's
     * `properties`, like every other property error in the import.
     *
     * @return Pageable<covariant Model>
     */
    private function createPage(PageCreator $creator, CapellSiteSpecPageData $page, Site $site, Language $language, bool $first, bool $public): Pageable
    {
        try {
            return $creator->createPage(SiteSpecPageDataFactory::make($page, $language, $first, $public), $site, collect([$language]));
        } catch (ValidationException $validationException) {
            $errors = [];

            foreach ($validationException->errors() as $key => $messages) {
                $errors[str_starts_with((string) $key, ValidatePromotedPropertyValuesAction::ERROR_KEY_PREFIX)
                    ? sprintf('pages.%s.%s', $page->slug, $key)
                    : $key] = $messages;
            }

            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * The language and theme a spec names are rows every site uses. Importing must not rewrite
     * one that already exists with different values, so each difference is listed and nothing is
     * written until the caller has asked to overwrite.
     */
    private function assertSharedRowsUnchanged(CapellSiteSpecData $spec, bool $overwriteShared): void
    {
        if ($overwriteShared) {
            return;
        }

        $differences = [];
        $language = Language::query()->where('code', $spec->language->code)->first();

        if ($language instanceof Language) {
            foreach ($this->keepingADefault($spec->language->statedAttributes(), $spec->language->code) as $field => $value) {
                if ($language->getAttribute($field) !== $value) {
                    $differences[] = sprintf('language [%s] %s: %s -> %s', $spec->language->code, $field, var_export($language->getAttribute($field), true), var_export($value, true));
                }
            }
        }

        // An install has one default language, so a spec that makes its language the default takes it from another row.
        if (($spec->language->statedAttributes()['default'] ?? false) === true) {
            foreach ($this->otherDefaultLanguages($spec->language->code) as $other) {
                $differences[] = sprintf('language [%s] default: true -> false', $other->code);
            }
        }

        $theme = Theme::query()->where('key', $spec->theme->key)->first();

        if ($theme instanceof Theme) {
            foreach (MergeSiteSpecThemeSettingsAction::make()->differences($theme, $spec) as $change) {
                $differences[] = sprintf('theme [%s] %s: %s -> %s', $spec->theme->key, $change->field, var_export($change->before, true), var_export($change->after, true));
            }
        }

        throw_if($differences !== [], RuntimeException::class, (string) __('capell-core::message.site_spec_shared_rows_differ', [
            'differences' => implode('; ', $differences),
        ]));
    }

    private function resolveLanguage(CapellSiteSpecData $spec): Language
    {
        $existing = Language::query()->where('code', $spec->language->code)->first();
        $language = $existing
            ?? CreateDefaultLanguagesAction::run([$spec->language->code])->first()
            ?? throw new RuntimeException(sprintf('Language [%s] could not be resolved.', $spec->language->code));

        // An existing shared row only takes what the author wrote; a row created now also keeps Core's
        // defaults for its code wherever the spec only holds its own English defaults.
        $language->forceFill($this->keepingADefault($existing instanceof Language
            ? $spec->language->statedAttributes()
            : $spec->language->newRowAttributes(), $language->code));

        // The previous default gives way first: the database refuses a second live default.
        if ($language->isDefault()) {
            foreach ($this->otherDefaultLanguages($language->code) as $other) {
                $other->forceFill(['default' => false])->save();
            }
        }

        $language->save();

        return $language->refresh();
    }

    /**
     * An install always keeps one default language, so a stated "default": false is not applied to the
     * row it would leave without one: the install's only default, or a new row on an install with none.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function keepingADefault(array $attributes, string $code): array
    {
        if (($attributes['default'] ?? null) === false && $this->otherDefaultLanguages($code)->isEmpty()) {
            unset($attributes['default']);
        }

        return $attributes;
    }

    /**
     * @return Collection<int, Language>
     */
    private function otherDefaultLanguages(string $code): Collection
    {
        return Language::query()->default()->where('code', '!=', $code)->get();
    }

    /**
     * A theme the install already has keeps its name and layout defaults; the spec only owns the settings
     * it states, which the merge applies. Only a theme the install lacks is created from the key.
     */
    private function buildTheme(CapellSiteSpecData $spec): Theme
    {
        $existing = Theme::query()->where('key', $spec->theme->key)->first();

        return MergeSiteSpecThemeSettingsAction::run(
            $existing instanceof Theme ? $existing : CreateThemeAction::run($spec->theme->key, ucfirst($spec->theme->key)),
            $spec,
        );
    }

    /** @return list<CapellSiteSpecPageData> */
    private function orderedPages(CapellSiteSpecData $spec): array
    {
        return array_values(collect($spec->pages)->sortBy('order')->all());
    }

    /** @param list<string> $keepPublished */
    private function repairPrivateImport(Site $site, CapellSiteSpecData $spec, array $keepPublished): Site
    {
        $slugs = array_map(static fn (CapellSiteSpecPageData $page): string => $page->slug, $spec->pages);
        throw_if(array_diff($keepPublished, $slugs) !== [], RuntimeException::class, 'Every kept page must belong to the original private spec.');

        DB::transaction(function () use ($site, $spec, $keepPublished): void {
            foreach ($this->orderedPages($spec) as $index => $pageSpec) {
                if (in_array($pageSpec->slug, $keepPublished, true)) {
                    continue;
                }

                $slug = SiteSpecPageSlug::for($pageSpec);
                $pages = $site->pages()->whereHas('translations', fn (Builder $query): Builder => $query
                    ->where('language_id', $site->language_id)->where('meta->slug', $slug))->lockForUpdate()->get();
                throw_unless($pages->count() === 1, RuntimeException::class, 'Cannot identify the original imported page: ' . $pageSpec->slug);
                $page = $pages->firstOrFail();

                if ($index !== 0) {
                    // Dates assigned after import, including deliberate publication
                    // and schedules, remain authoritative. Nulls require the audit.
                    if ($page->visible_from === null) {
                        $page->update(['visible_from' => PublishSentinel::draftValue()]);
                    }

                    continue;
                }

                $translation = $page->translations()->where('language_id', $site->language_id)->lockForUpdate()->firstOrFail();
                throw_unless(
                    $translation->title === 'Coming soon'
                    && $translation->content === SiteSpecPageDataFactory::PLACEHOLDER_CONTENT,
                    RuntimeException::class,
                    'The homepage was edited after import; review it and explicitly keep it before repair.',
                );
                $safe = SiteSpecPageDataFactory::make($pageSpec, $site->language, true, false);
                $page->update(['meta' => $safe['meta']]);
                $translation->update(['meta' => array_merge($safe['translations'][$site->language->code]['meta'], [
                    'slug' => $translation->slug, 'summary' => 'This site is being prepared.',
                ])]);
            }
        });

        // Commit publication changes before purging, so readers cannot refill
        // the public cache from the pre-repair database state. Failed purges
        // leave safe database state and no completion marker, allowing retries.
        $site->getConnection()->afterCommit(function () use ($site): void {
            event(new SiteSpecPrivacyRepairing($site));
            $site->refresh()->update(['meta' => array_merge($site->meta ?? [], ['site_spec_privacy_version' => 2])]);
        });

        return $site->refresh();
    }
}
