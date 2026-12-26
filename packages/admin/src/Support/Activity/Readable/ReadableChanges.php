<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Activity\Readable;

use Capell\Admin\Contracts\Activity\ReadsPackageChanges;
use Capell\Admin\Data\Activity\ActivityChangedFieldData;
use Capell\Admin\Data\Activity\ReadableChangeData;
use Capell\Admin\Data\Activity\ReadableChangesData;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\Term;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Turns the stored fields that differ between two states of a record into what an editor changed, in the words
 * of the form. A key that was missing and now holds nothing is no change: a form saves every field it shows,
 * also those nobody filled in. What stays goes to the technical details.
 */
final class ReadableChanges
{
    /** What a stored row says about itself rather than about the page. */
    private const array ROW_BOOKKEEPING = ['id', 'workspace_id', 'created_at', 'updated_at', 'created_by', 'updated_by'];

    /** What holds the fields of a record rather than a section of them. */
    private const array NO_SECTION = ['', 'meta', 'admin', 'translations', 'translations.meta'];

    /** The value columns of a stored property, of which a row fills in one. */
    private const array PROPERTY_VALUES = [
        'value_text', 'value_number', 'value_boolean', 'value_datetime', 'currency', 'unit', 'term_id', 'referenced_page_id', 'media_id',
    ];

    public function __construct(
        private readonly ChangedFieldNames $names,
        private readonly ChangedValue $value,
        private readonly ChangedWords $words,
    ) {}

    /**
     * @param  list<ActivityChangedFieldData>  $fields  the parts of a version, or the columns of a record
     * @param  string  $modelClass  the class of the record that changed
     */
    public function from(array $fields, string $modelClass): ReadableChangesData
    {
        $changes = [];
        $technical = [];

        foreach ($fields as $field) {
            [$known, $rest] = $this->field($field, $modelClass);
            $changes = [...$changes, ...$known];
            $technical = [...$technical, ...$rest];
        }

        $order = array_flip(array_keys($this->names->for($modelClass)));
        $settings = $order['name'] ?? 0;

        // Words without a name of their own go before the settings, everything else without one goes last.
        usort($changes, fn (array $first, array $second): int => $this->place($first['path'], $order, $settings) <=> $this->place($second['path'], $order, $settings));

        return new ReadableChangesData(array_column($changes, 'change'), $technical);
    }

    /** Changes when a name, a package that reads its own part, the language of the reader or the number of languages does, so that kept summaries are made anew. */
    public function fingerprint(string $modelClass): string
    {
        $readers = [];

        foreach (app()->tagged(ReadsPackageChanges::TAG) as $reader) {
            $readers[] = $reader::class;
        }

        return substr(hash('xxh128', (string) json_encode([$this->names->for($modelClass), $readers, app()->getLocale()])), 0, 12);
    }

    /**
     * @param  array<string, int>  $order
     */
    private function place(string $path, array $order, int $settings): float
    {
        return $order[$path] ?? ($this->names->isPerLanguage($path) ? $settings - 0.5 : (float) count($order));
    }

    /**
     * @return array{list<array{path: string, change: ReadableChangeData}>, list<ReadableChangeData>}
     */
    private function field(ActivityChangedFieldData $field, string $modelClass): array
    {
        $before = $field->beforeValue;
        $after = $field->afterValue;
        $reader = $this->readerOf($field->path);

        return match (true) {
            $field->path === 'translations' => $this->translations($this->rows($before), $this->rows($after), $modelClass),
            $field->path === 'pageUrls' => $this->addresses($this->rows($before), $this->rows($after), $modelClass),
            $field->path === 'propertyValues' => $this->properties($this->rows($before), $this->rows($after)),
            $field->path === 'terms' => $this->terms($this->rows($before), $this->rows($after)),
            $reader instanceof ReadsPackageChanges => $this->readByPackage($reader, $field->path, $before, $after),
            $field->path === 'attributes' && (is_array($before) || is_array($after)) => $this->values('', $before, $after, $modelClass),
            $this->isPartOfAPackage($before, $after) => $this->packagePart($field->path, $before, $after, $modelClass),
            $modelClass === Translation::class => $this->values('translations.' . $field->path, $before, $after, $modelClass),
            default => $this->values($field->path, $before, $after, $modelClass),
        };
    }

    /**
     * Follows named keys down to the values that differ. A list counts as one value.
     *
     * @return array{list<array{path: string, change: ReadableChangeData}>, list<ReadableChangeData>}
     */
    private function values(string $path, mixed $before, mixed $after, string $modelClass, string $language = ''): array
    {
        if ($this->value->isSame($before, $after)) {
            return [[], []];
        }

        if (! $this->names->isNamed($modelClass, $path) && ($this->hasKeys($before) || $this->hasKeys($after))) {
            $before = is_array($before) ? $before : [];
            $after = is_array($after) ? $after : [];
            $found = [[], []];
            $hasUnnamedField = false;

            foreach (array_keys($before + $after) as $key) {
                $inner = ltrim($path . '.' . $key, '.');
                $inside = $this->values($inner, $before[$key] ?? null, $after[$key] ?? null, $modelClass, $language);
                $found = [[...$found[0], ...$inside[0]], [...$found[1], ...$inside[1]]];
                $hasUnnamedField = $hasUnnamedField || ($inside[0] !== []
                    && ! $this->names->isNamed($modelClass, $inner)
                    && ! $this->hasKeys($before[$key] ?? null)
                    && ! $this->hasKeys($after[$key] ?? null));
            }

            return $hasUnnamedField && ! in_array($path, self::NO_SECTION, true)
                ? $this->section($path, $found, $modelClass, $language)
                : $found;
        }

        $label = $this->names->label($modelClass, $path) . $language;

        if (! $this->isKnown($modelClass, $path, $before, $after)) {
            return [[], [$this->technical($label, $before, $after)]];
        }

        return [[['path' => $path, 'change' => $this->value->isDate($path)
            ? $this->dateChange($label, $path, $after)
            : $this->change($label, $this->value->text($path, $before), $this->value->text($path, $after))]], []];
    }

    /**
     * Of the fields in a section that nobody named, an editor reads only which section it was: "Home url" is
     * nothing they ever filled in. The fields themselves go to the technical details.
     *
     * @param  array{list<array{path: string, change: ReadableChangeData}>, list<ReadableChangeData>}  $found
     * @return array{list<array{path: string, change: ReadableChangeData}>, list<ReadableChangeData>}
     */
    private function section(string $path, array $found, string $modelClass, string $language): array
    {
        [$changes, $technical] = $found;
        $named = array_values(array_filter($changes, fn (array $change): bool => $this->names->isNamed($modelClass, $change['path'])));
        $unnamed = array_values(array_filter($changes, fn (array $change): bool => ! $this->names->isNamed($modelClass, $change['path'])));

        $section = new ReadableChangeData(
            $this->names->label($modelClass, $path) . $language,
            sentence: (string) __('capell-admin::event-sourcing.changed'),
        );

        return [
            [...$named, ['path' => $path, 'change' => $section]],
            [...array_column($unnamed, 'change'), ...$technical],
        ];
    }

    /**
     * Whether an editor would know this change. Without a name that is so for a text, and for a setting that
     * had a value before and has another one now. One that only appeared can be what a form fills in by itself.
     */
    private function isKnown(string $modelClass, string $path, mixed $before, mixed $after): bool
    {
        if ($this->names->isNamed($modelClass, $path)) {
            return true;
        }

        if ($this->names->isTechnical($path)) {
            return false;
        }

        if (! $this->value->isEmpty($before) && ! $this->value->isEmpty($after)) {
            return true;
        }

        return array_any([$before, $after], fn (mixed $value): bool => is_string($value) && preg_match('/\p{L}\s+\p{L}/u', $this->value->text($path, $value)) === 1);
    }

    /**
     * @param  list<array<string, mixed>>  $before
     * @param  list<array<string, mixed>>  $after
     * @return array{list<array{path: string, change: ReadableChangeData}>, list<ReadableChangeData>}
     */
    private function translations(array $before, array $after, string $modelClass): array
    {
        $old = array_column($before, null, 'language_id');
        $new = array_column($after, null, 'language_id');
        $languages = array_keys($old + $new);
        $found = [[], []];

        foreach ($languages as $language) {
            $inside = $this->values(
                'translations',
                Arr::except($old[$language] ?? [], 'language_id'),
                Arr::except($new[$language] ?? [], 'language_id'),
                $modelClass,
                count($languages) > 1 ? $this->languageSuffix($language) : '',
            );
            $found = [[...$found[0], ...$inside[0]], [...$found[1], ...$inside[1]]];
        }

        return $found;
    }

    /**
     * The address of the page in each language, and the redirects to it.
     *
     * @param  list<array<string, mixed>>  $before
     * @param  list<array<string, mixed>>  $after
     * @return array{list<array{path: string, change: ReadableChangeData}>, list<ReadableChangeData>}
     */
    private function addresses(array $before, array $after, string $modelClass): array
    {
        $languages = array_unique([...array_column($before, 'language_id'), ...array_column($after, 'language_id')]);
        $label = $this->names->label($modelClass, 'pageUrls');
        $changes = [];

        foreach ($languages as $language) {
            $suffix = count($languages) > 1 ? $this->languageSuffix($language) : '';
            [$oldAddress, $oldRedirects] = $this->addressesOf($before, $language);
            [$newAddress, $newRedirects] = $this->addressesOf($after, $language);

            if ($oldAddress !== $newAddress) {
                $changes[] = ['path' => 'pageUrls', 'change' => $this->change($label . $suffix, $oldAddress, $newAddress)];
            }

            if ($oldRedirects !== $newRedirects) {
                $changes[] = ['path' => 'pageUrls', 'change' => $this->change(__('capell-admin::event-sourcing.redirects') . $suffix, $oldRedirects, $newRedirects)];
            }
        }

        // The rest of an address, such as the code of a redirect, or whether it was typed.
        $technical = $changes !== [] || $this->value->isSame($this->addressSettings($before), $this->addressSettings($after))
            ? []
            : [$this->technical($label, $this->addressSettings($before), $this->addressSettings($after))];

        return [$changes, $technical];
    }

    /**
     * @param  list<array<string, mixed>>  $addresses
     * @return array{string, string}
     */
    private function addressesOf(array $addresses, mixed $language): array
    {
        $found = ['', ''];

        foreach ([false, true] as $place => $isRedirect) {
            $urls = array_column(array_filter(
                $addresses,
                static fn (array $address): bool => ($address['language_id'] ?? null) === $language
                    && (($address['type'] ?? null) === UrlTypeEnum::Redirect->value) === $isRedirect,
            ), 'url');
            sort($urls);
            $found[$place] = implode(', ', $urls);
        }

        return $found;
    }

    /**
     * An address is stored without a type or as an alias, and both are the address of the page.
     *
     * @param  list<array<string, mixed>>  $addresses
     * @return list<array<string, mixed>>
     */
    private function addressSettings(array $addresses): array
    {
        return array_map(static fn (array $address): array => [
            ...$address,
            'type' => ($address['type'] ?? null) === UrlTypeEnum::Alias->value ? null : $address['type'] ?? null,
        ], $addresses);
    }

    /**
     * @param  list<array<string, mixed>>  $before
     * @param  list<array<string, mixed>>  $after
     * @return array{list<array{path: string, change: ReadableChangeData}>, list<ReadableChangeData>}
     */
    private function properties(array $before, array $after): array
    {
        $old = $this->propertiesByName($before);
        $new = $this->propertiesByName($after);
        $changes = [];

        foreach (array_keys($old + $new) as $name) {
            if (($old[$name] ?? '') !== ($new[$name] ?? '')) {
                $changes[] = ['path' => 'propertyValues', 'change' => $this->change($name, $old[$name] ?? '', $new[$name] ?? '')];
            }
        }

        return [$changes, []];
    }

    /**
     * @param  list<array<string, mixed>>  $values
     * @return array<string, string>
     */
    private function propertiesByName(array $values): array
    {
        if ($values === []) {
            return [];
        }

        $keys = PropertyDefinition::query()->whereKey(array_unique(array_column($values, 'property_definition_id')))->pluck('key', 'id');
        $languages = array_unique(array_filter(array_column($values, 'translation_id')));
        $named = [];

        foreach ($values as $value) {
            $name = Str::headline((string) $keys->get($value['property_definition_id'] ?? 0, __('capell-admin::event-sourcing.removed_property')))
                . (count($languages) > 1 && isset($value['translation_id']) ? ' #' . (array_search($value['translation_id'], array_values($languages), true) + 1) : '');
            $text = implode(' ', array_filter(array_map(
                fn (string $column): string => match ($column) {
                    'referenced_page_id' => $this->value->text('parent_id', $value[$column] ?? null),
                    'media_id' => $this->value->text('image_id', $value[$column] ?? null),
                    'term_id' => $this->termNames([(int) ($value[$column] ?? 0)]),
                    'value_datetime' => $this->value->date($value[$column] ?? null),
                    default => $this->value->text($column, $value[$column] ?? null),
                },
                self::PROPERTY_VALUES,
            ), static fn (string $part): bool => $part !== ''));
            $named[$name] = isset($named[$name]) ? $named[$name] . ', ' . $text : $text;
        }

        return $named;
    }

    /**
     * @param  list<array<string, mixed>>  $before
     * @param  list<array<string, mixed>>  $after
     * @return array{list<array{path: string, change: ReadableChangeData}>, list<ReadableChangeData>}
     */
    private function terms(array $before, array $after): array
    {
        $old = $this->termNames(array_column($before, 'term_id'));
        $new = $this->termNames(array_column($after, 'term_id'));

        // The same ones in the same order: only the numbers that keep that order moved.
        if ($old === $new) {
            return [[], []];
        }

        return [[['path' => 'terms', 'change' => $this->change((string) __('capell-admin::event-sourcing.terms'), $old, $new)]], []];
    }

    /** @param  array<int, mixed>  $keys */
    private function termNames(array $keys): string
    {
        $keys = array_filter($keys);

        if ($keys === []) {
            return '';
        }

        $names = SiteAccess::current()->query(Term::class)->whereKey($keys)->pluck('name', 'id');

        return implode(', ', array_map(static fn (mixed $key): string => (string) $names->get($key, __('capell-admin::event-sourcing.record_not_available')), $keys));
    }

    /**
     * What a package keeps beside the page, such as its widgets, is a list of stored rows. That it changed is
     * worth saying. The rows themselves are not.
     *
     * @return array{list<array{path: string, change: ReadableChangeData}>, list<ReadableChangeData>}
     */
    private function packagePart(string $path, mixed $before, mixed $after, string $modelClass): array
    {
        $old = array_map(static fn (array $row): array => Arr::except($row, self::ROW_BOOKKEEPING), $this->rows($before));
        $new = array_map(static fn (array $row): array => Arr::except($row, self::ROW_BOOKKEEPING), $this->rows($after));

        if ($this->value->isSame($old, $new)) {
            return [[], []];
        }

        $label = $this->names->label($modelClass, $path);

        return [
            [['path' => $path, 'change' => new ReadableChangeData($label, sentence: (string) __('capell-admin::event-sourcing.changed'))]],
            [$this->technical($label, $old, $new)],
        ];
    }

    private function readerOf(string $section): ?ReadsPackageChanges
    {
        foreach (app()->tagged(ReadsPackageChanges::TAG) as $reader) {
            if ($reader instanceof ReadsPackageChanges && $reader->section() === $section) {
                return $reader;
            }
        }

        return null;
    }

    /** @return array{list<array{path: string, change: ReadableChangeData}>, list<ReadableChangeData>} */
    private function readByPackage(ReadsPackageChanges $reader, string $path, mixed $before, mixed $after): array
    {
        $read = $reader->changes($before, $after);

        return [
            array_map(static fn (ReadableChangeData $change): array => ['path' => $path, 'change' => $change], $read->changes),
            $read->technical,
        ];
    }

    private function isPartOfAPackage(mixed $before, mixed $after): bool
    {
        $rows = [...(is_array($before) ? $before : []), ...(is_array($after) ? $after : [])];

        return $rows !== [] && array_is_list($rows) && array_all($rows, $this->hasKeys(...));
    }

    private function dateChange(string $label, string $path, mixed $after): ReadableChangeData
    {
        $date = $this->value->date($after);
        $sentence = match (true) {
            $path === 'visible_from' && $date === '' => __('capell-admin::event-sourcing.not_published'),
            $path === 'visible_from' => __('capell-admin::event-sourcing.published_from', ['date' => $date]),
            $date === '' => __('capell-admin::event-sourcing.no_end_date'),
            default => __('capell-admin::event-sourcing.hidden_from', ['date' => $date]),
        };

        return new ReadableChangeData($label, sentence: (string) $sentence, sentenceSaysAll: true);
    }

    private function change(string $label, string $before, string $after): ReadableChangeData
    {
        // The words are the same, so the difference is in what the text shows besides them.
        if ($before === $after) {
            return new ReadableChangeData($label, sentence: (string) ($before === ''
                ? __('capell-admin::event-sourcing.changed')
                : __('capell-admin::event-sourcing.formatting_changed')));
        }

        return new ReadableChangeData($label, ...$this->words->compare($before, $after));
    }

    private function technical(string $label, mixed $before, mixed $after): ReadableChangeData
    {
        $part = static fn (string $text): array => $text === '' ? [] : [['text' => $text, 'changed' => false]];

        return new ReadableChangeData($label, $part($this->value->raw($before)), $part($this->value->raw($after)));
    }

    private function languageSuffix(mixed $language): string
    {
        $name = $this->value->text('language_id', $language);

        return $name === '' ? '' : ' (' . $name . ')';
    }

    private function hasKeys(mixed $value): bool
    {
        return is_array($value) && $value !== [] && ! array_is_list($value);
    }

    /** @return list<array<string, mixed>> */
    private function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }
}
