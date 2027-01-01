<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Closure;
use Illuminate\Database\Eloquent\Model;
use WeakMap;

/**
 * A list asks its policy about every row. Rows that were read together are asked about together here, so the list runs
 * one query for all of them. A record that was read alone is asked about alone, and nothing outlives the records.
 */
final class AskedTogether
{
    /** @var WeakMap<Model, self>|null */
    private static ?WeakMap $lists = null;

    /** @var array<string, mixed> */
    private array $answers = [];

    /** @param  list<int|string>  $keys */
    private function __construct(private readonly array $keys) {}

    /** @param  iterable<mixed>  $records  one page of a list, as read from the database */
    public static function rows(iterable $records): void
    {
        $models = [];
        $keys = [];

        foreach ($records as $record) {
            $key = $record instanceof Model ? $record->getKey() : null;

            if ($record instanceof Model && (is_int($key) || is_string($key))) {
                $models[] = $record;
                $keys[] = $key;
            }
        }

        self::$lists ??= new WeakMap;
        $list = new self($keys);

        foreach ($models as $model) {
            self::$lists[$model] = $list;
        }
    }

    /**
     * @template TAnswer
     *
     * @param  Closure(list<int|string>): TAnswer  $ask  gets the keys of every row of the list the record is in
     * @return TAnswer
     */
    public static function answer(Model $record, string $question, Closure $ask): mixed
    {
        $list = self::$lists[$record] ?? null;

        if (! $list instanceof self) {
            $key = $record->getKey();

            return $ask(is_int($key) || is_string($key) ? [$key] : []);
        }

        if (! array_key_exists($question, $list->answers)) {
            $list->answers[$question] = $ask($list->keys);
        }

        /** @var TAnswer $answer */
        $answer = $list->answers[$question];

        return $answer;
    }
}
