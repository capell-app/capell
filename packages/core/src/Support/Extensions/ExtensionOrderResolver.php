<?php

declare(strict_types=1);

namespace Capell\Core\Support\Extensions;

use Capell\Core\Data\Extensions\ExtensionOrderDiagnosticData;
use LogicException;
use SplMinHeap;

/** @experimental */
final class ExtensionOrderResolver
{
    /** @var list<ExtensionOrderDiagnosticData> */
    private array $diagnostics = [];

    /** @return list<ExtensionOrderDiagnosticData> */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    /**
     * @template T
     *
     * @param  iterable<T>  $items
     * @param  callable(T, int):string  $key
     * @param  callable(T):ExtensionPosition|null  $position
     * @return list<T>
     */
    public function resolve(iterable $items, callable $key, ?callable $position = null): array
    {
        $this->diagnostics = [];
        $values = is_array($items) ? array_values($items) : iterator_to_array($items, false);
        $keys = [];
        foreach ($values as $i => $value) {
            $keys[] = $key($value, $i);
        }

        $index = [];
        foreach ($keys as $i => $itemKey) {
            throw_if($itemKey === '' || isset($index[$itemKey]), LogicException::class, 'Extension keys must be unique and non-empty: ' . $itemKey);

            $index[$itemKey] = $i;
        }

        $edges = array_fill(0, count($values), []);
        $in = array_fill(0, count($values), 0);
        $weights = [];
        foreach ($values as $i => $item) {
            $pos = $position === null ? null : $position($item);
            $weights[$i] = match ($pos?->kind) {
                'first' => PHP_INT_MIN,
                'last' => PHP_INT_MAX,
                default => $pos === null ? 0 : $pos->priority,
            };
            if ($pos === null || $pos->anchor === null || ! isset($index[$pos->anchor])) {
                if ($pos?->anchor !== null) {
                    $this->diagnostics[] = new ExtensionOrderDiagnosticData('missing-anchor', $keys[$i], $pos->anchor);
                }

                continue;
            }

            $j = $index[$pos->anchor];
            $from = $pos->kind === 'before' ? $i : $j;
            $to = $pos->kind === 'before' ? $j : $i;
            $edges[$from][] = $to;
            $in[$to]++;
        }

        // Always hands out the lightest item that waits for nothing, and of equals the one that came first.
        /** @var SplMinHeap<array{int, int}> $ready */
        $ready = new SplMinHeap;
        foreach ($in as $i => $count) {
            if ($count === 0) {
                $ready->insert([$weights[$i], $i]);
            }
        }

        $ordered = [];
        while (! $ready->isEmpty()) {
            [, $i] = $ready->extract();
            $ordered[] = $values[$i];
            foreach ($edges[$i] as $to) {
                if (--$in[$to] === 0) {
                    $ready->insert([$weights[$to], $to]);
                }
            }
        }

        if (count($ordered) !== count($values)) {
            $cycle = [];
            foreach ($values as $i => $value) {
                if ($in[$i] > 0) {
                    $cycle[] = $keys[$i];
                    $ordered[] = $value;
                }
            }

            $this->diagnostics[] = new ExtensionOrderDiagnosticData('cycle', $cycle[0], cycle: $cycle);
        }

        return $ordered;
    }
}
