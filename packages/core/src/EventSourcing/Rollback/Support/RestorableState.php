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
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * What a version can bring back to a record, and what the person restoring it should know. A section left out of the
 * state stays as it is.
 *
 * A page and its staged copies share one line of versions. One recorded for another copy brings its words, never that
 * copy's address, place or dates, and it empties nothing. A version without words does not say there were none: a staged
 * copy's words used to be out of reach when its versions were recorded. So it is taken as part of a version as well.
 * One that does not say whose it is may be such a version too, so what it has nothing of does not count as removed.
 *
 * The web address is the one visitors use now, and languages added since are of now too: an older version brings neither
 * back nor takes them away unless the person asks for that. A restore never hides a page that visitors can open.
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
     * @param  array<int, array{old: string, new: string}>  $oldAddresses  per language, the address of now and the one the version had
     * @param  list<int>  $addedLanguageIds  languages the record has and the version does not
     */
    private function __construct(
        public array $state,
        public array $notes,
        public bool $isPartial,
        public bool $mayBeOfStagedCopy,
        public array $oldAddresses = [],
        public array $addedLanguageIds = [],
    ) {}

    /**
     * @param  array<string, mixed>  $recorded  what the version holds
     * @param  array<string, mixed>  $current  what the record holds now
     * @param  ?int  $recordedIn  the workspace of the version: 0 for the page itself, null when it does not say
     * @param  int  $ownWorkspace  the workspace of the record: 0 for the page itself
     * @param  bool  $restoreAddress  also bring back the address of the version
     * @param  bool  $removeAddedLanguages  also remove the languages added since the version
     * @param  bool  $restoreDates  also take the record offline when the dates of the version do
     */
    public static function of(
        array $recorded,
        array $current,
        ?int $recordedIn,
        int $ownWorkspace,
        bool $restoreAddress = false,
        bool $removeAddedLanguages = false,
        bool $restoreDates = false,
    ): self {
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

        $ownAttributes = (array) ($current['attributes'] ?? []);
        $attributes = (array) ($state['attributes'] ?? []);

        if (! $isPartial && ! $restoreDates && self::isVisible($ownAttributes) && ! self::isVisible($attributes)) {
            $state['attributes'] = [...$attributes, ...Arr::only($ownAttributes, ['visible_from', 'visible_until'])];
            $notes[] = RollbackIssueData::warning('version_dates_stay', (string) __('capell::message.version_dates_stay'), 'attributes.visible_from');
        } elseif (! $isPartial && ! self::isVisible($ownAttributes) && self::isVisible($attributes)) {
            $notes[] = RollbackIssueData::warning('version_goes_live', (string) __('capell::message.version_goes_live'), 'attributes.visible_from');
        }

        // A partial version keeps the address and every language of the record already, and so does one without words.
        if ($isPartial) {
            return new self($state, $notes, $isPartial, $mayBeOfStagedCopy);
        }

        $addedLanguageIds = self::addedLanguageIds($recorded, $current);
        $oldAddresses = self::oldAddresses($recorded, $current, $state);
        $placeStays = array_any($notes, static fn (RollbackIssueData $note): bool => $note->code === 'version_place_stays');
        $state = self::withAddressesAndLanguages(
            $state,
            $current,
            $restoreAddress && ! $placeStays ? $oldAddresses : null,
            $removeAddedLanguages ? [] : $addedLanguageIds,
            $removeAddedLanguages ? $addedLanguageIds : [],
        );

        return new self($state, $notes, $isPartial, $mayBeOfStagedCopy, $placeStays ? [] : $oldAddresses, $addedLanguageIds);
    }

    /**
     * @param  array<string, mixed>  $state  what the version brings back
     * @param  array<string, mixed>  $current
     * @param  array<int, array{old: string, new: string}>|null  $oldAddresses  null to keep the address of now
     * @param  list<int>  $kept  languages added since that stay
     * @param  list<int>  $removed  languages added since that go
     * @return array<string, mixed>
     */
    private static function withAddressesAndLanguages(array $state, array $current, ?array $oldAddresses, array $kept, array $removed): array
    {
        $words = (array) ($state['translations'] ?? []);
        $ownWords = (array) ($current['translations'] ?? []);

        if ($oldAddresses === null) {
            $state['attributes'] = [
                ...(array) ($state['attributes'] ?? []),
                ...Arr::only((array) ($current['attributes'] ?? []), ['site_id', 'parent_id', 'order']),
            ];
            $words = $words === [] ? [] : self::wordsAtOwnAddress($words, array_values(array_filter(
                $ownWords,
                static fn (mixed $translation): bool => ! in_array((int) data_get($translation, 'language_id'), $removed, true),
            )));
        } elseif ($words !== []) {
            foreach ($ownWords as $translation) {
                if (in_array((int) data_get($translation, 'language_id'), $kept, true)) {
                    $words[] = $translation;
                }
            }
        }

        if ($words !== []) {
            $state['translations'] = array_values($words);
        }

        $urls = [];

        foreach ((array) ($current['pageUrls'] ?? []) as $url) {
            $languageId = (int) data_get($url, 'language_id');

            if (in_array($languageId, $removed, true)) {
                continue;
            }

            if (isset($oldAddresses[$languageId])) {
                if (data_get($url, 'type') === null) {
                    data_set($url, 'url', $oldAddresses[$languageId]['new']);
                } elseif (data_get($url, 'url') === $oldAddresses[$languageId]['new']) {
                    // A redirect from the address that comes back would send its visitors away from it.
                    continue;
                }
            }

            $urls[] = $url;
        }

        // A version without addresses leaves them alone, unless one has to change or go. Another site has other
        // addresses, which the version brings with it.
        if ((isset($state['pageUrls']) || $removed !== [] || ($oldAddresses ?? []) !== [])
            && ($oldAddresses === null || data_get($state, 'attributes.site_id') === data_get($current, 'attributes.site_id'))) {
            $state['pageUrls'] = $urls;
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $recorded
     * @param  array<string, mixed>  $current
     * @return list<int>
     */
    private static function addedLanguageIds(array $recorded, array $current): array
    {
        if (($recorded['translations'] ?? []) === []) {
            return [];
        }

        return array_values(array_map(intval(...), array_diff(
            array_column((array) ($current['translations'] ?? []), 'language_id'),
            array_column((array) $recorded['translations'], 'language_id'),
        )));
    }

    /**
     * @param  array<string, mixed>  $recorded
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $state
     * @return array<int, array{old: string, new: string}>
     */
    private static function oldAddresses(array $recorded, array $current, array $state): array
    {
        if (data_get($state, 'attributes.site_id') !== data_get($current, 'attributes.site_id')) {
            return [];
        }

        $main = static fn (array $of): array => collect((array) ($of['pageUrls'] ?? []))
            ->filter(static fn (mixed $url): bool => data_get($url, 'type') === null)
            ->mapWithKeys(static fn (mixed $url): array => [(int) data_get($url, 'language_id') => (string) data_get($url, 'url')])
            ->all();
        $then = $main($recorded);
        $changes = [];

        $slugs = static fn (array $of): array => collect((array) ($of['translations'] ?? []))
            ->mapWithKeys(static fn (mixed $translation): array => [(int) data_get($translation, 'language_id') => data_get($translation, 'meta.slug')])
            ->all();
        [$slugsThen, $slugsNow] = [$slugs($recorded), $slugs($current)];

        foreach ($main($current) as $languageId => $url) {
            $old = $then[$languageId] ?? null;
            $slug = $slugsThen[$languageId] ?? null;

            // The first version of a page can be from before its address was made. Its slug says where it was.
            if ($old === null && is_string($slug) && $slug !== '' && $slug !== '/' && $slug !== ($slugsNow[$languageId] ?? null)) {
                $old = Str::beforeLast($url, '/') . '/' . $slug;
            }

            if ($old !== null && $old !== $url) {
                $changes[$languageId] = ['old' => $url, 'new' => $old];
            }
        }

        return $changes;
    }

    /** @param  array<string, mixed>  $attributes */
    private static function isVisible(array $attributes): bool
    {
        $from = $attributes['visible_from'] ?? null;
        $until = $attributes['visible_until'] ?? null;

        return ($from === null || ! CarbonImmutable::parse($from)->isFuture())
            && ($until === null || CarbonImmutable::parse($until)->isFuture());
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
