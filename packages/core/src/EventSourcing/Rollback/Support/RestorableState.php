<?php

declare(strict_types=1);

namespace Capell\Core\EventSourcing\Rollback\Support;

use Capell\Core\EventSourcing\Rollback\RollbackIssueData;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\Term;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Support\Arr;

/**
 * What a version can bring back to a record, and what the person restoring it should know. A section left out of the
 * state stays as it is.
 *
 * A page and its staged copies share one line of versions. One recorded for another copy brings its words, never that
 * copy's address, place or dates, and it empties nothing. A version without words does not say there were none: a staged
 * copy's words used to be out of reach when its versions were recorded. So it is taken as part of a version as well.
 * One that does not say whose it is may be such a version too, so what it has nothing of does not count as removed.
 */
final readonly class RestorableState
{
    /** Where a record is, which with the slug of its words makes its address, and when visitors see it. */
    private const array OWN_ATTRIBUTES = ['site_id', 'parent_id', 'order', 'visible_from', 'visible_until'];

    /**
     * @param  array<string, mixed>  $state
     * @param  list<RollbackIssueData>  $notes
     * @param  bool  $isPartial  the version is of another copy or has no words, so the record would not be as it was then
     * @param  bool  $mayBeOfStagedCopy  the version does not say whose it is, so its words may never have been published
     */
    private function __construct(
        public array $state,
        public array $notes,
        public bool $isPartial,
        public bool $mayBeOfStagedCopy,
    ) {}

    /**
     * @param  array<string, mixed>  $recorded  what the version holds
     * @param  array<string, mixed>  $current  what the record holds now
     * @param  ?int  $recordedIn  the workspace of the version: 0 for the page itself, null when it does not say
     * @param  int  $ownWorkspace  the workspace of the record: 0 for the page itself
     */
    public static function of(array $recorded, array $current, ?int $recordedIn, int $ownWorkspace): self
    {
        $hasWords = ! self::lacks($recorded, $current, 'translations');
        // Versions did not always say whose they are. Most of those are of the page itself, so they count as such.
        $isPartial = ($recordedIn ?? 0) !== $ownWorkspace || ! $hasWords;
        $mayBeOfStagedCopy = ! $isPartial && $recordedIn === null && PageReviewGuard::handler() !== null;
        $state = match (true) {
            $isPartial => self::partOf($recorded, $current, $hasWords),
            $mayBeOfStagedCopy => self::withoutEmptySections($recorded),
            default => $recorded,
        };
        $notes = [];

        if ($mayBeOfStagedCopy) {
            $notes[] = RollbackIssueData::warning('version_of_unknown_copy', (string) __('capell::message.version_of_unknown_copy'), 'translations');
        }

        if (! $hasWords) {
            $notes[] = RollbackIssueData::warning('version_without_words', (string) __('capell::message.version_without_words'), 'translations');
        } elseif ($isPartial) {
            $notes[] = RollbackIssueData::warning('version_of_another_copy', (string) ($ownWorkspace === 0
                ? __('capell::message.version_of_staged_copy')
                : __('capell::message.version_of_another_copy')), 'attributes');
        } elseif (self::lacks($recorded, $current, 'pageUrls')) {
            unset($state['pageUrls']);
            $notes[] = RollbackIssueData::warning('version_without_addresses', (string) __('capell::message.version_without_addresses'), 'pageUrls');
        }

        $attributes = (array) ($state['attributes'] ?? []);
        $ownAttributes = (array) ($current['attributes'] ?? []);

        // In the bin or deleted for good: the words still come back, and the record stays where it is.
        if (self::namesMissing(Layout::class, $attributes['layout_id'] ?? null, $ownAttributes['layout_id'] ?? null)) {
            $state['attributes'] = [...$attributes, 'layout_id' => $ownAttributes['layout_id'] ?? null];
            $notes[] = RollbackIssueData::warning('version_layout_stays', (string) __('capell::message.version_layout_stays'), 'attributes.layout_id');
        }

        if (! $isPartial && self::namesMissing(Page::class, $attributes['parent_id'] ?? null, $ownAttributes['parent_id'] ?? null)) {
            $state['attributes'] = [...(array) $state['attributes'], ...Arr::only($ownAttributes, ['parent_id', 'order'])];
            $state['translations'] = self::wordsAtOwnAddress((array) ($state['translations'] ?? []), (array) ($current['translations'] ?? []));
            unset($state['pageUrls']);
            $notes[] = RollbackIssueData::warning('version_place_stays', (string) __('capell::message.version_place_stays'), 'attributes.parent_id');
        }

        if ($isPartial ? self::hasValuesForOneLanguage($recorded, $current) : self::namesLostTranslation($recorded)) {
            unset($state['propertyValues']);
            $values = $recorded['propertyValues'] ?? [];

            if ($values !== [] && $values !== ($current['propertyValues'] ?? [])) {
                $notes[] = RollbackIssueData::warning('version_property_values_stay', (string) __('capell::message.version_property_values_stay'), 'propertyValues');
            }
        } elseif (self::namesLostReference($recorded)) {
            // The database refuses such a value, and with it everything else the version brings back.
            unset($state['propertyValues']);
            $notes[] = RollbackIssueData::warning('version_property_values_gone', (string) __('capell::message.version_property_values_gone'), 'propertyValues');
        }

        return new self($state, $notes, $isPartial, $mayBeOfStagedCopy);
    }

    /**
     * @param  array<string, mixed>  $recorded
     * @param  array<string, mixed>  $current
     * @return array<string, mixed>
     */
    private static function partOf(array $recorded, array $current, bool $hasWords): array
    {
        $state = self::withoutEmptySections(Arr::except($recorded, ['pageUrls']));
        // Words are written in one editing mode, so that stays with them.
        $own = $hasWords ? self::OWN_ATTRIBUTES : [...self::OWN_ATTRIBUTES, 'content_structure_override'];

        $state['attributes'] = [
            ...(array) ($state['attributes'] ?? []),
            ...Arr::only((array) ($current['attributes'] ?? []), $own),
        ];

        if ($hasWords) {
            $state['translations'] = self::wordsAtOwnAddress((array) ($state['translations'] ?? []), (array) ($current['translations'] ?? []));
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private static function withoutEmptySections(array $state): array
    {
        return array_filter($state, static fn (mixed $section): bool => $section !== []);
    }

    /**
     * The other copy's words under the slugs the record has, beside the languages only the record has.
     *
     * @param  array<array-key, mixed>  $words
     * @param  array<array-key, mixed>  $ownWords
     * @return list<mixed>
     */
    private static function wordsAtOwnAddress(array $words, array $ownWords): array
    {
        $own = Arr::keyBy($ownWords, 'language_id');

        foreach ($words as $index => $translation) {
            $languageId = data_get($translation, 'language_id');

            if (isset($own[$languageId])) {
                data_set($words[$index], 'meta.slug', data_get($own[$languageId], 'meta.slug'));
                unset($own[$languageId]);
            }
        }

        return [...array_values($words), ...array_values($own)];
    }

    /** @param  class-string<Layout|Page>  $model */
    private static function namesMissing(string $model, mixed $id, mixed $ownId): bool
    {
        return $id !== null && $id !== $ownId && ! $model::query()->whereKey($id)->exists();
    }

    /**
     * Whether the record has something the version does not.
     *
     * @param  array<string, mixed>  $recorded
     * @param  array<string, mixed>  $current
     */
    private static function lacks(array $recorded, array $current, string $section): bool
    {
        return ($recorded[$section] ?? []) === [] && ($current[$section] ?? []) !== [];
    }

    /**
     * A property value for one language belongs to a translation, and each copy has its own.
     *
     * @param  array<string, mixed>  $recorded
     * @param  array<string, mixed>  $current
     */
    private static function hasValuesForOneLanguage(array $recorded, array $current): bool
    {
        if (self::translationIds($recorded) !== []) {
            return true;
        }

        return self::translationIds($current) !== [];
    }

    /**
     * Publishing a staged copy puts its translations in place of those of the page, which are gone then.
     *
     * @param  array<string, mixed>  $recorded
     */
    private static function namesLostTranslation(array $recorded): bool
    {
        $ids = self::translationIds($recorded);

        return $ids !== [] && Translation::query()->withoutGlobalScopes()->whereKey($ids)->count() < count($ids);
    }

    /**
     * A property, term, page or picture that was deleted for good cannot be named again. One in the bin still has its row.
     *
     * @param  array<string, mixed>  $recorded
     */
    private static function namesLostReference(array $recorded): bool
    {
        $values = (array) ($recorded['propertyValues'] ?? []);

        foreach ([
            'property_definition_id' => PropertyDefinition::class,
            'term_id' => Term::class,
            'referenced_page_id' => Page::class,
            'media_id' => Media::class,
        ] as $column => $model) {
            $ids = array_values(array_unique(array_filter(array_column($values, $column))));

            if ($ids !== [] && $model::query()->withoutGlobalScopes()->whereKey($ids)->count() < count($ids)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    private static function translationIds(array $state): array
    {
        return array_values(array_unique(array_filter(array_column((array) ($state['propertyValues'] ?? []), 'translation_id'))));
    }
}
