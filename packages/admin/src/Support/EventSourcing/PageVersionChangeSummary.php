<?php

declare(strict_types=1);

namespace Capell\Admin\Support\EventSourcing;

use Capell\Admin\Data\Activity\ReadableChangeData;
use Capell\Admin\Data\Activity\ReadableChangesData;
use Illuminate\Support\Str;

/**
 * Turns what one version changed into the line an editor reads in the
 * Versions timeline: "Title and Content changed. Hidden from 25 Dec 2026".
 */
final class PageVersionChangeSummary
{
    private const int MAX_NAMED_FIELDS = 3;

    /**
     * @return array{fields: list<string>, sentences: list<string>}
     */
    public function of(ReadableChangesData $readable): array
    {
        $sentences = array_filter($readable->changes, static fn (ReadableChangeData $change): bool => $change->sentenceSaysAll);
        $fields = array_filter($readable->changes, static fn (ReadableChangeData $change): bool => ! $change->sentenceSaysAll);

        return [
            'fields' => array_values(array_unique(array_map(static fn (ReadableChangeData $change): string => $change->label, $fields))),
            'sentences' => array_values(array_map(static fn (ReadableChangeData $change): string => (string) $change->sentence, $sentences)),
        ];
    }

    /**
     * @param  list<string>  $fields
     * @param  list<string>  $sentences
     */
    public function summary(array $fields, array $sentences = []): string
    {
        if ($fields === [] && $sentences === []) {
            return (string) __('capell-admin::event-sourcing.no_visible_change');
        }

        return implode('. ', [...($fields === [] ? [] : [$this->changedFields($fields)]), ...$sentences]);
    }

    /**
     * @param  list<string>  $fields
     */
    private function changedFields(array $fields): string
    {
        $named = array_slice($fields, 0, self::MAX_NAMED_FIELDS);
        $remaining = count($fields) - count($named);

        if ($remaining > 0) {
            return (string) __('capell-admin::event-sourcing.changed_fields_more', ['fields' => implode(', ', $named), 'count' => $remaining]);
        }

        $list = (string) Str::of(implode(', ', $named))->replaceLast(', ', ' ' . __('capell-admin::event-sourcing.and') . ' ');

        return (string) __('capell-admin::event-sourcing.changed_fields', ['fields' => $list]);
    }
}
