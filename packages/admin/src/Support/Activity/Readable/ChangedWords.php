<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Activity\Readable;

/**
 * Compares two texts word by word, marks the words that differ and cuts what is the same to a few words
 * round each change.
 */
final class ChangedWords
{
    private const int WORDS_ROUND_A_CHANGE = 8;

    private const int LONGEST_CHANGE = 60;

    /** Above this many words the middle part counts as one change: a finer comparison would take too long. */
    private const int LONGEST_COMPARISON = 400;

    private const string SAME = 'same';

    private const string REMOVED = 'removed';

    private const string ADDED = 'added';

    /**
     * @return array{before: list<array{text: string, changed: bool}>, after: list<array{text: string, changed: bool}>}
     */
    public function compare(string $before, string $after): array
    {
        $runs = $this->runs($this->words($before), $this->words($after));
        $parts = [self::REMOVED => [], self::ADDED => []];

        foreach ($runs as $place => $run) {
            if ($run['kind'] !== self::SAME) {
                $parts[$run['kind']][] = ['text' => $this->cut($run['words'], self::LONGEST_CHANGE, 0), 'changed' => true];

                continue;
            }

            $part = ['text' => $this->cut(
                $run['words'],
                $place === 0 && count($runs) > 1 ? 0 : self::WORDS_ROUND_A_CHANGE,
                $place === count($runs) - 1 && $place > 0 ? 0 : self::WORDS_ROUND_A_CHANGE,
            ), 'changed' => false];
            $parts[self::REMOVED][] = $part;
            $parts[self::ADDED][] = $part;
        }

        return ['before' => $parts[self::REMOVED], 'after' => $parts[self::ADDED]];
    }

    /** @return list<string> */
    private function words(string $text): array
    {
        return preg_split('/\s+/u', $text, flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Both texts as one row of runs: words they share, words only the old one has, words only the new one has.
     *
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return list<array{kind: string, words: list<string>}>
     */
    private function runs(array $old, array $new): array
    {
        $shortest = min(count($old), count($new));
        $start = 0;

        while ($start < $shortest && $old[$start] === $new[$start]) {
            $start++;
        }

        $end = 0;

        while ($end < $shortest - $start && $old[count($old) - 1 - $end] === $new[count($new) - 1 - $end]) {
            $end++;
        }

        $steps = [
            ...$this->steps(self::SAME, array_slice($old, 0, $start)),
            ...$this->middle(array_slice($old, $start, count($old) - $start - $end), array_slice($new, $start, count($new) - $start - $end)),
            ...$this->steps(self::SAME, $end === 0 ? [] : array_slice($old, -$end)),
        ];
        $runs = [];

        foreach ($steps as [$kind, $word]) {
            $last = array_key_last($runs);

            if ($last !== null && $runs[$last]['kind'] === $kind) {
                $runs[$last]['words'][] = $word;
            } else {
                $runs[] = ['kind' => $kind, 'words' => [$word]];
            }
        }

        return $runs;
    }

    /**
     * @param  list<string>  $words
     * @return list<array{string, string}>
     */
    private function steps(string $kind, array $words): array
    {
        return array_map(static fn (string $word): array => [$kind, $word], $words);
    }

    /**
     * The part between the first and the last word that differ, along the longest row of words both have.
     *
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return list<array{string, string}>
     */
    private function middle(array $old, array $new): array
    {
        $oldCount = count($old);
        $newCount = count($new);

        if ($oldCount === 0 || $newCount === 0 || max($oldCount, $newCount) > self::LONGEST_COMPARISON) {
            return [...$this->steps(self::REMOVED, $old), ...$this->steps(self::ADDED, $new)];
        }

        $lengths = array_fill(0, $oldCount + 1, array_fill(0, $newCount + 1, 0));

        for ($i = $oldCount - 1; $i >= 0; $i--) {
            for ($j = $newCount - 1; $j >= 0; $j--) {
                $lengths[$i][$j] = $old[$i] === $new[$j]
                    ? $lengths[$i + 1][$j + 1] + 1
                    : max($lengths[$i + 1][$j], $lengths[$i][$j + 1]);
            }
        }

        $steps = [];
        $i = 0;
        $j = 0;

        while ($i < $oldCount && $j < $newCount) {
            if ($old[$i] === $new[$j]) {
                $steps[] = [self::SAME, $old[$i]];
                $i++;
                $j++;
            } elseif ($lengths[$i + 1][$j] >= $lengths[$i][$j + 1]) {
                $steps[] = [self::REMOVED, $old[$i++]];
            } else {
                $steps[] = [self::ADDED, $new[$j++]];
            }
        }

        return [
            ...$steps,
            ...$this->steps(self::REMOVED, array_slice($old, $i)),
            ...$this->steps(self::ADDED, array_slice($new, $j)),
        ];
    }

    /** @param  list<string>  $words */
    private function cut(array $words, int $first, int $last): string
    {
        if (count($words) <= $first + $last + 1) {
            return implode(' ', $words);
        }

        return trim(implode(' ', array_slice($words, 0, $first)) . ' … ' . ($last === 0 ? '' : implode(' ', array_slice($words, -$last))));
    }
}
