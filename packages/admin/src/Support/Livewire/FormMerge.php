<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Illuminate\Support\Str;

/**
 * Puts what one person changed in a form on top of what somebody else saved after the form was opened.
 *
 * Each field is compared with what it held when the form was opened. A field only one of them changed keeps that
 * change. A field both of them changed is a conflict, which only a person can settle.
 *
 * A list, a text with its formatting and a file are one field each: half of one and half of another is nobody's.
 */
final class FormMerge
{
    /** How a repeater names the rows that are records of their own, such as the addresses of a site. */
    private const string RECORD = 'record-';

    /**
     * @param  array<array-key, mixed>  $data  the newest version with this person's changes in it
     * @param  list<string>  $conflicts  the fields both changed, such as "meta.phone"
     */
    private function __construct(
        public readonly array $data,
        public readonly array $conflicts,
    ) {}

    /**
     * A short mark for each field that holds something, to compare with later.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function remember(array $data): array
    {
        $fields = [];

        foreach ($data as $field => $value) {
            $mark = self::mark($value);

            if ($mark !== null) {
                $fields[$field] = $mark;
            }
        }

        return $fields;
    }

    /**
     * @param  array<array-key, mixed>  $opened  what remember() gave when the form was opened
     * @param  array<array-key, mixed>  $mine  the form as it is on this person's screen
     * @param  array<array-key, mixed>  $newest  the form as it would open now
     */
    public static function of(array $opened, array $mine, array $newest): self
    {
        $conflicts = [];
        $data = self::fields($opened, $mine, $newest, '', $conflicts);

        return new self($data, $conflicts);
    }

    /**
     * @param  array<array-key, mixed>  $opened
     * @param  array<array-key, mixed>  $mine
     * @param  array<array-key, mixed>  $newest
     * @param  list<string>  $conflicts
     * @return array<array-key, mixed>
     */
    private static function fields(array $opened, array $mine, array $newest, string $path, array &$conflicts): array
    {
        $merged = [];
        $names = self::isMoved($opened, $mine) ? [...array_keys($mine), ...array_keys($newest)] : [...array_keys($newest), ...array_keys($mine)];

        foreach (array_unique($names) as $name) {
            $place = $path . $name;
            [$before, $my, $new] = [$opened[$name] ?? null, self::mark($mine[$name] ?? null), self::mark($newest[$name] ?? null)];

            if (self::isSame($my, $new) || self::isSame($new, $before)) {
                $source = $mine;
            } elseif (self::isSame($my, $before)) {
                $source = $newest;
            } elseif (self::hasFields($name, $before, $mine[$name] ?? null, $newest[$name] ?? null) && ! self::isMovedByBoth((array) $before, (array) $my, (array) $new)) {
                $merged[$name] = self::fields((array) $before, (array) ($mine[$name] ?? []), (array) ($newest[$name] ?? []), $place . '.', $conflicts);

                continue;
            } else {
                $conflicts[] = $place;
                $source = $mine;
            }

            if (array_key_exists($name, $source)) {
                $merged[$name] = $source[$name];
            } elseif (! self::isRow($name)) {
                // An empty field is missing on one side at times. A row that is missing was deleted.
                $merged[$name] = null;
            }
        }

        return $merged;
    }

    /** Whether both changed a group of fields, and not one field. */
    private static function hasFields(int|string $name, mixed $before, mixed $mine, mixed $newest): bool
    {
        if (! is_array($mine ?? []) || ! is_array($newest ?? []) || ! is_array($before ?? [])) {
            return false;
        }

        // A row one of them deleted and the other changed.
        if (self::isRow($name) && ($mine === null || $newest === null)) {
            return false;
        }

        if (self::hasRecords($mine ?? []) || self::hasRecords($newest ?? [])) {
            return true;
        }

        return array_all([$mine, $newest], static fn (mixed $group): bool => blank($group) || self::isGroup($group));
    }

    private static function mark(mixed $value): mixed
    {
        if (self::isGroup($value)) {
            return self::remember($value) ?: null;
        }

        $content = self::plain(FormContent::of($value));

        return $content === null ? null : substr(hash('xxh128', json_encode($content, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)), 0, 12);
    }

    /** The browser gives back a number as text, and an emptied field as empty text or an empty list. */
    private static function plain(mixed $value): mixed
    {
        if (is_array($value)) {
            $kept = array_filter(array_map(self::plain(...), $value), static fn (mixed $item): bool => $item !== null);

            return $kept === [] ? null : (self::hasNamelessRows($value) ? array_values($kept) : $kept);
        }

        return $value === '' ? null : (is_int($value) || is_float($value) ? (string) $value : $value);
    }

    /** @phpstan-assert-if-true non-empty-array<array-key, mixed> $value */
    private static function isGroup(mixed $value): bool
    {
        return is_array($value) && $value !== [] && ($value['type'] ?? null) !== 'doc'
            && (self::hasRecords($value) || self::hasFormEach($value) || array_all(array_keys($value), static fn (int|string $key): bool => is_string($key) && ! Str::isUuid($key)));
    }

    /**
     * One small form for each record, by its number, such as the words of a video for each language. A list counts
     * from nought.
     *
     * @param  non-empty-array<array-key, mixed>  $value
     */
    private static function hasFormEach(array $value): bool
    {
        return array_all($value, static fn (mixed $form, int|string $key): bool => is_int($key) && $key > 0
            && is_array($form) && $form !== [] && array_all(array_keys($form), static fn (int|string $field): bool => is_string($field)));
    }

    /** @param  array<array-key, mixed>  $value */
    private static function hasNamelessRows(array $value): bool
    {
        return array_all(array_keys($value), static fn (int|string $key): bool => is_int($key) || Str::isUuid($key));
    }

    /** @param  array<array-key, mixed>  $value */
    private static function hasRecords(array $value): bool
    {
        return array_any(array_keys($value), self::isRecord(...));
    }

    private static function isRecord(int|string $key): bool
    {
        return is_string($key) && str_starts_with($key, self::RECORD);
    }

    private static function isRow(int|string $key): bool
    {
        if (self::isRecord($key)) {
            return true;
        }

        return Str::isUuid($key);
    }

    /**
     * Whether the records both hold stand in another order.
     *
     * @param  array<array-key, mixed>  $one
     * @param  array<array-key, mixed>  $other
     */
    private static function isMoved(array $one, array $other): bool
    {
        $records = static fn (array $rows, array $in): array => array_values(array_filter(array_keys(array_intersect_key($rows, $in)), self::isRecord(...)));

        return $records($one, $other) !== $records($other, $one);
    }

    /**
     * Whether each of them gave the rows an order of their own.
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $mine
     * @param  array<array-key, mixed>  $newest
     */
    private static function isMovedByBoth(array $before, array $mine, array $newest): bool
    {
        return self::isMoved($before, $mine) && self::isMoved($before, $newest) && self::isMoved($mine, $newest);
    }

    private static function isSame(mixed $one, mixed $other): bool
    {
        if (! is_array($one) || ! is_array($other)) {
            return $one === $other;
        }

        return count($one) === count($other) && ! self::isMoved($one, $other)
            && array_all($one, static fn (mixed $mark, int|string $field): bool => array_key_exists($field, $other) && self::isSame($mark, $other[$field]));
    }
}
