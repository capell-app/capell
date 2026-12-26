<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Publishing;

use Capell\Core\Actions\FirstRun\FindSetupAdviceAction;
use Capell\Core\Models\Page;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Str;

/**
 * What to say before a page goes live that still holds the advice guided setup wrote for its owner. It warns
 * and never stops anybody: the person may want exactly those words.
 */
final class SetupAdviceWarning
{
    /** Enough of the advice to recognise it on the page. */
    private const int QUOTED_LENGTH = 70;

    /** @param  mixed  $words  what the page's editor holds now; the stored words are read without it */
    public static function for(mixed $record, mixed $words = null): ?string
    {
        $advice = $record instanceof Page ? FindSetupAdviceAction::run($record, $words) : null;

        return $advice === null
            ? null
            : (string) __('capell-admin::publish_panel.setup_advice', ['advice' => Str::limit($advice, self::QUOTED_LENGTH, '…', preserveWords: true)]);
    }

    /** @param  iterable<array-key, mixed>  $records */
    public static function forMany(iterable $records): ?string
    {
        if ($records instanceof EloquentCollection) {
            $records->loadMissing('site');
        }

        $names = [];

        foreach ($records as $record) {
            if ($record instanceof Page && FindSetupAdviceAction::run($record) !== null) {
                $names[] = (string) $record->name;
            }
        }

        return $names === []
            ? null
            : (string) __('capell-admin::publish_panel.setup_advice_pages', ['pages' => implode(', ', $names)]);
    }

    /** The warning, when there is one, before the question the dialog asks anyway. */
    public static function before(?string $warning, string $description): string
    {
        return $warning === null ? $description : $warning . ' ' . $description;
    }
}
