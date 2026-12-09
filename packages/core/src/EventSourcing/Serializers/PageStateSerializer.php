<?php

declare(strict_types=1);

namespace Capell\Core\EventSourcing\Serializers;

use Capell\Core\Actions\Properties\BuildPropertyValidationRulesAction;
use Capell\Core\Actions\Properties\ResolveEffectiveDefinitionsAction;
use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Data\Properties\EffectivePropertyDefinitionData;
use Capell\Core\Data\Properties\PropertyConstraintsData;
use Capell\Core\Data\Properties\PropertyValueData;
use Capell\Core\EventSourcing\Contracts\EventSourcedStateSerializer;
use Capell\Core\EventSourcing\Contracts\PageStateContributor;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Term;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Properties\PropertyValueEquality;
use Capell\Core\Support\Properties\PropertyValueValidator;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Captures and restores the full owned state of a Page aggregate: page
 * attributes + per-translation content/title/meta + pageUrls + tree position,
 * plus every section contributed by a tagged {@see PageStateContributor}
 * (state owned by optional packages, such as page layouts).
 *
 * The translation content path deliberately mirrors the legacy snapshot system
 * (capture getRawOriginal('content'), restore via forceFill) so an event-sourced
 * rollback reproduces byte-identical content and Phase 6 can retire snapshots.
 *
 * Raw snapshot replay runs event-silent (Model::withoutEvents) so it never
 * re-triggers the recording bridge; general rollback side-effects are driven by
 * the reactor reacting to PageRolledBack. An empty pageUrls snapshot is the
 * deliberate exception: its derived canonical URL is synthesised inline after
 * silent replay through the ordinary, collision-checked PageUrl save path.
 */
final class PageStateSerializer implements EventSourcedStateSerializer
{
    /**
     * Sections the serializer captures itself; contributors cannot claim them.
     *
     * @var list<string>
     */
    public const array CORE_SECTIONS = ['attributes', 'translations', 'pageUrls', 'propertyValues', 'terms'];

    /**
     * @return array<string, mixed>
     */
    public function capture(Model $model): array
    {
        $page = $this->asPage($model);
        // Force a fresh load (not loadMissing): capture runs after a write, so
        // the database is the source of truth — a stale or empty in-memory
        // relation must never be snapshotted.
        $page->load(['translations', 'pageUrls']);

        $state = [
            'attributes' => [
                'name' => $page->name,
                'blueprint_id' => $page->blueprint_id,
                'layout_id' => $page->layout_id,
                'site_id' => $page->site_id,
                'parent_id' => $page->parent_id,
                'order' => $page->order,
                'meta' => $page->meta,
                'admin' => $page->admin,
                'visible_from' => $page->visible_from?->toIso8601String(),
                'visible_until' => $page->visible_until?->toIso8601String(),
                // Per-page HTML↔Blocks authoring mode. Captured so a rollback
                // across a mode switch restores the mode too, not just content.
                'content_structure_override' => $page->getAttributeFromArray('content_structure_override'),
            ],
            'translations' => $page->translations
                ->map(static fn (Translation $translation): array => [
                    'language_id' => $translation->language_id,
                    'title' => $translation->title,
                    'content' => $translation->getRawOriginal('content'),
                    'meta' => $translation->meta,
                ])
                ->values()
                ->all(),
            'pageUrls' => $page->pageUrls
                ->map(static fn (PageUrl $pageUrl): array => [
                    'language_id' => $pageUrl->language_id,
                    'site_id' => $pageUrl->site_id,
                    'url' => $pageUrl->url,
                    'target_url' => $pageUrl->target_url,
                    'status_code' => $pageUrl->getRawOriginal('status_code'),
                    'type' => $pageUrl->getRawOriginal('type'),
                    'is_manual' => (bool) $pageUrl->is_manual,
                    'status' => (bool) $pageUrl->status,
                    'notes' => $pageUrl->notes,
                    // Analytics columns: captured so a url recreated from
                    // scratch on rollback can restore its historical counts
                    // rather than resetting to zero. Existing rows keep their
                    // live counts untouched on restore (see restorePageUrls).
                    'hit_count' => (int) $pageUrl->hit_count,
                    'last_hit_at' => $pageUrl->last_hit_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
            // Property values are single-copy, exactly like the
            // page's own title/content above — no separate draft/published
            // projection exists to snapshot, so the current row set IS the
            // state to capture. Loaded fresh (not loadMissing) for the same
            // reason as translations/pageUrls above.
            'propertyValues' => $page->propertyValues()->get()
                ->map(static fn (PagePropertyValue $value): array => [
                    'property_definition_id' => $value->property_definition_id,
                    'translation_id' => $value->translation_id,
                    'position' => $value->position,
                    'value_text' => $value->value_text,
                    'value_number' => $value->getRawOriginal('value_number'),
                    'value_boolean' => $value->value_boolean,
                    'value_datetime' => $value->value_datetime?->toIso8601String(),
                    'currency' => $value->currency,
                    'unit' => $value->unit,
                    'term_id' => $value->term_id,
                    'referenced_page_id' => $value->referenced_page_id,
                    'media_id' => $value->media_id,
                ])
                ->values()
                ->all(),
            // Taxonomy assignments, in assignment order. Term records are
            // shared across pages and are not owned by the page.
            'terms' => DB::table($page->terms()->getTable())
                ->where($page->terms()->getForeignPivotKeyName(), $page->getKey())
                ->orderBy('position')
                ->orderBy($page->terms()->getRelatedPivotKeyName())
                ->get([$page->terms()->getRelatedPivotKeyName() . ' as term_id', 'position'])
                ->map(static fn (object $assignment): array => [
                    'term_id' => (int) $assignment->term_id,
                    'position' => (int) $assignment->position,
                ])
                ->values()
                ->all(),
        ];

        foreach ($this->contributors() as $key => $contributor) {
            $state[$key] = $contributor->capture($page);
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function restore(Model $model, array $state): void
    {
        $page = $this->asPage($model);

        // Written with model events off, so the guards on those events never see it.
        PageReviewGuard::refuseUnreviewedRestore($page, $state);

        try {
            $this->restoreInTransaction($page, $state);
        } catch (Throwable $throwable) {
            // The transaction rolled back; drop the attributes forced onto the
            // in-memory page so callers do not see state that was never saved.
            $page->refresh();

            throw $throwable;
        }
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function restoreInTransaction(Page $page, array $state): void
    {
        DB::transaction(function () use ($page, $state): void {
            Model::withoutEvents(function () use ($page, $state): void {
                $this->restoreAttributes($page, $state['attributes'] ?? []);
                $this->restoreTranslations($page, $state['translations'] ?? []);
                $this->restorePageUrls($page, $state['pageUrls'] ?? []);

                // Sections added to the snapshot after a revision was recorded
                // are absent from it; leave that state as it is rather than
                // wipe it.
                if (array_key_exists('propertyValues', $state)) {
                    $this->restorePropertyValues($page, $state['propertyValues'] ?? []);
                }

                if (array_key_exists('terms', $state)) {
                    $this->restoreTerms($page, $state['terms'] ?? []);
                }

                foreach ($this->contributors() as $key => $contributor) {
                    if (array_key_exists($key, $state) && is_array($state[$key])) {
                        $contributor->restore($page, $state[$key]);
                    }
                }
            });

            // The PageSaved bridge can record the initial authoring revision
            // before the Translation saved listener has created its derived
            // canonical PageUrl. Rebuild it after event-silent replay so the
            // normal PageUrl saving observer still rejects live collisions.
            if (($state['pageUrls'] ?? []) === []) {
                SetupPageUrlsAction::run($page, updateDescendants: false);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function restoreAttributes(Page $page, array $attributes): void
    {
        $page->forceFill([
            'name' => $attributes['name'] ?? $page->name,
            'blueprint_id' => $attributes['blueprint_id'] ?? $page->blueprint_id,
            'layout_id' => $attributes['layout_id'] ?? $page->layout_id,
            'site_id' => $attributes['site_id'] ?? $page->site_id,
            'parent_id' => $attributes['parent_id'] ?? null,
            'order' => $attributes['order'] ?? null,
            'meta' => $attributes['meta'] ?? null,
            'admin' => $attributes['admin'] ?? null,
            'visible_from' => $attributes['visible_from'] ?? null,
            'visible_until' => $attributes['visible_until'] ?? null,
            'content_structure_override' => $attributes['content_structure_override'] ?? null,
        ])->saveQuietly();
    }

    /**
     * @param  list<array<string, mixed>>  $translations
     */
    private function restoreTranslations(Page $page, array $translations): void
    {
        /** @var Collection<int, Translation> $existing */
        $existing = $page->translations()->withTrashed()->get()->keyBy('language_id');
        $targetLanguageIds = [];

        foreach ($translations as $data) {
            $languageId = $data['language_id'] ?? null;
            $targetLanguageIds[] = $languageId;

            $translation = $existing->get($languageId) ?? $page->translations()->make([
                'language_id' => $languageId,
            ]);

            if ($translation->trashed()) {
                $translation->restore();
            }

            $translation->forceFill([
                'language_id' => $languageId,
                'title' => $data['title'] ?? null,
                'content' => $data['content'] ?? null,
                'meta' => $data['meta'] ?? null,
            ])->saveQuietly();
        }

        $page->translations()
            ->whereNotIn('language_id', $this->withoutNull($targetLanguageIds))
            ->get()
            ->each(static fn (Translation $translation): mixed => $translation->delete());
    }

    /**
     * @param  list<array<string, mixed>>  $pageUrls
     */
    private function restorePageUrls(Page $page, array $pageUrls): void
    {
        /** @var Collection<string, PageUrl> $existing */
        $existing = $page->pageUrls()
            ->withTrashed()
            ->get()
            ->keyBy(fn (PageUrl $pageUrl): string => $this->pageUrlIdentity([
                'site_id' => $pageUrl->site_id,
                'language_id' => $pageUrl->language_id,
                'url' => $pageUrl->url,
            ]));
        $targetIdentities = [];

        foreach ($pageUrls as $data) {
            $url = $data['url'] ?? null;
            $identity = $this->pageUrlIdentity([
                'site_id' => $data['site_id'] ?? $page->site_id,
                'language_id' => $data['language_id'] ?? null,
                'url' => $url,
            ]);
            $targetIdentities[] = $identity;

            $existingUrl = $existing->get($identity);
            $pageUrl = $existingUrl ?? $page->pageUrls()->make();

            if ($pageUrl->trashed()) {
                $pageUrl->restore();
            }

            $pageUrl->forceFill([
                'language_id' => $data['language_id'] ?? null,
                'site_id' => $data['site_id'] ?? $page->site_id,
                'url' => $url,
                'target_url' => $data['target_url'] ?? null,
                'status_code' => $data['status_code'] ?? null,
                'type' => $data['type'] ?? null,
                'is_manual' => (bool) ($data['is_manual'] ?? false),
                'status' => (bool) ($data['status'] ?? true),
                'notes' => $data['notes'] ?? null,
            ]);

            // Never overwrite an existing (or revived) row's accumulated
            // analytics — a rollback restores content, not visit history. Only
            // a url recreated from scratch seeds its captured historical counts.
            if ($existingUrl === null) {
                $pageUrl->forceFill([
                    'hit_count' => (int) ($data['hit_count'] ?? 0),
                    'last_hit_at' => $data['last_hit_at'] ?? null,
                ]);
            }

            $pageUrl->saveQuietly();
        }

        $page->pageUrls()
            ->get()
            ->reject(fn (PageUrl $pageUrl): bool => in_array(
                $this->pageUrlIdentity([
                    'site_id' => $pageUrl->site_id,
                    'language_id' => $pageUrl->language_id,
                    'url' => $pageUrl->url,
                ]),
                $targetIdentities,
                true,
            ))
            ->each(static fn (PageUrl $pageUrl): mixed => $pageUrl->delete());
    }

    /**
     * @param  array{site_id: mixed, language_id: mixed, url: mixed}  $attributes
     */
    private function pageUrlIdentity(array $attributes): string
    {
        return json_encode([
            $attributes['site_id'],
            $attributes['language_id'],
            $attributes['url'],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Unlike pageUrls (which preserve accumulated analytics across a
     * rollback), property values carry no state worth preserving outside the
     * captured snapshot itself — a straight delete-and-recreate reproduces
     * the target state exactly, byte-identical, the same guarantee the class
     * docblock promises for translation content.
     *
     * Restored values are checked against the rules that apply now, before
     * anything is written: a rollback can bring back a unique value another
     * page has since taken, or one that breaks a rule added later. They follow
     * the rule for unchanged values ({@see PropertyValueValidator::enforcesUntouchedValues()}):
     * enforced outside production, reported in production. A refusal rolls
     * the whole restore back.
     *
     * @param  list<array<string, mixed>>  $propertyValues
     */
    private function restorePropertyValues(Page $page, array $propertyValues): void
    {
        $this->assertRestorablePropertyValues($page, $propertyValues);

        $page->propertyValues()->delete();

        foreach ($propertyValues as $data) {
            $page->propertyValues()->create([
                'site_id' => $page->site_id,
                'property_definition_id' => $data['property_definition_id'] ?? null,
                'translation_id' => $data['translation_id'] ?? null,
                'position' => $data['position'] ?? 0,
                'value_text' => $data['value_text'] ?? null,
                'value_number' => $data['value_number'] ?? null,
                'value_boolean' => $data['value_boolean'] ?? null,
                'value_datetime' => $data['value_datetime'] ?? null,
                'currency' => $data['currency'] ?? null,
                'unit' => $data['unit'] ?? null,
                'term_id' => $data['term_id'] ?? null,
                'referenced_page_id' => $data['referenced_page_id'] ?? null,
                'media_id' => $data['media_id'] ?? null,
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $propertyValues
     */
    private function assertRestorablePropertyValues(Page $page, array $propertyValues): void
    {
        if ($propertyValues === []) {
            return;
        }

        $definitions = ResolveEffectiveDefinitionsAction::run($page)
            ->filter(static fn (EffectivePropertyDefinitionData $definition): bool => $definition->constraints instanceof PropertyConstraintsData)
            ->keyBy('definitionId');

        if ($definitions->isEmpty()) {
            return;
        }

        $validator = resolve(PropertyValueValidator::class);
        $seen = [];

        foreach ($propertyValues as $data) {
            $definition = $definitions->get((int) ($data['property_definition_id'] ?? 0));

            if (! $definition instanceof EffectivePropertyDefinitionData) {
                continue;
            }

            $row = (new PagePropertyValue)->forceFill(Arr::only($data, [
                'translation_id', 'position', 'value_text', 'value_number', 'value_boolean', 'value_datetime',
                'currency', 'unit', 'term_id', 'referenced_page_id', 'media_id',
            ]));
            $value = PropertyValueData::fromPageValue($row, $definition->key, $definition->type);

            $validator->assertOrReportUntouchedConstraints(
                $definition,
                $value->value,
                (int) $page->site_id,
                (int) $page->id,
                $definition->key,
            );

            $this->assertRestoredValueNotRepeated($page, $definition, $value, $seen);
        }
    }

    /**
     * A unique-per-site property cannot hold one value at two of the page's
     * entries; a snapshot that does follows the same rule as every other
     * restored value (enforced outside production, reported in it).
     *
     * @param  array<string, true>  $seen
     */
    private function assertRestoredValueNotRepeated(Page $page, EffectivePropertyDefinitionData $definition, PropertyValueData $value, array &$seen): void
    {
        $column = BuildPropertyValidationRulesAction::uniqueColumn($definition->type);
        $held = $column === null ? null : $value->toColumns()[$column];

        if ($definition->constraints?->uniquePerSite !== true || $held === null) {
            return;
        }

        $identity = implode('|', [$definition->definitionId, $value->translationId ?? '', PropertyValueEquality::identity($column, $held)]);

        if (! isset($seen[$identity])) {
            $seen[$identity] = true;

            return;
        }

        if (PropertyValueValidator::enforcesUntouchedValues()) {
            throw ValidationException::withMessages([
                $definition->key => __('capell-core::properties.constraints.repeated_in_page', [
                    'property' => Str::headline($definition->key),
                ]),
            ]);
        }

        Log::warning('A restored property value repeats another entry on the same page; the restore was not blocked.', [
            'property' => $definition->key,
            'site_id' => $page->site_id,
            'page_id' => $page->id,
        ]);
    }

    /**
     * Terms that no longer exist are skipped: the assignment cannot be
     * restored, and the referential-integrity validator reports the loss.
     *
     * @param  list<array<string, mixed>>  $terms
     */
    private function restoreTerms(Page $page, array $terms): void
    {
        $termIds = array_values(array_filter(
            array_map(static fn (array $term): mixed => $term['term_id'] ?? null, $terms),
            static fn (mixed $termId): bool => $termId !== null,
        ));
        $existing = Term::query()->whereKey($termIds)->pluck('id')->all();
        $assignments = [];

        foreach ($terms as $term) {
            $termId = $term['term_id'] ?? null;

            if ($termId === null) {
                continue;
            }

            if (! in_array($termId, $existing, false)) {
                continue;
            }

            $assignments[$termId] = ['position' => $term['position'] ?? 0];
        }

        $page->terms()->sync($assignments);
    }

    /**
     * Drop only null entries from a key list — not every falsy value. A
     * language_id of 0 or an empty-string url is a real key that must still
     * participate in the whereNotIn reconciliation.
     *
     * @param  list<mixed>  $values
     * @return list<mixed>
     */
    private function withoutNull(array $values): array
    {
        return array_values(array_filter(
            $values,
            static fn (mixed $value): bool => $value !== null,
        ));
    }

    /**
     * @return array<string, PageStateContributor>
     */
    private function contributors(): array
    {
        $contributors = [];

        foreach (app()->tagged(PageStateContributor::TAG) as $contributor) {
            if (! $contributor instanceof PageStateContributor) {
                continue;
            }

            $key = $contributor->key();

            if ($key === '' || in_array($key, self::CORE_SECTIONS, true) || array_key_exists($key, $contributors)) {
                throw new LogicException(sprintf(
                    'Page state contributor %s cannot use the snapshot section "%s": it is empty, a core section or already contributed.',
                    $contributor::class,
                    $key,
                ));
            }

            $contributors[$key] = $contributor;
        }

        return $contributors;
    }

    private function asPage(Model $model): Page
    {
        if (! $model instanceof Page) {
            throw new InvalidArgumentException(sprintf(
                'PageStateSerializer can only serialise %s, got %s.',
                Page::class,
                $model::class,
            ));
        }

        return $model;
    }
}
