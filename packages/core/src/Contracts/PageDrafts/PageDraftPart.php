<?php

declare(strict_types=1);

namespace Capell\Core\Contracts\PageDrafts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * One kind of change a page's draft can hold, such as the page form or the page's layout. The package that shows
 * the editor for it keeps the change in the draft and puts it live here. Tag an implementation with {@see self::TAG}.
 *
 * All parts of a draft go live in one transaction, or none of them.
 */
interface PageDraftPart
{
    public const string TAG = 'capell.page-draft-parts';

    /** Where the part is in the draft. Two packages cannot use the same key. */
    public function key(): string;

    /** What this part changes, for people: "Page details", "Layout". */
    public function name(): string;

    /**
     * What this part would replace that somebody changed on the live page after the draft was started. Read the live
     * rows with a lock: this runs in the publishing transaction, where an ordinary read may show an older state.
     *
     * @param  array<array-key, mixed>  $part
     * @return array<string, string> its name for people, under a key that is another one when it changes again
     */
    public function changedSince(Model $record, array $part): array;

    /**
     * The names of other pages that will show something this part changes.
     *
     * @param  array<array-key, mixed>  $part
     * @return list<string>
     */
    public function otherPages(Model $record, array $part): array;

    /**
     * Writes the part to the live record. Runs inside the transaction that publishes the draft, and may run again
     * when the database asks for that. Throw when any of it cannot be written: then nothing goes live.
     *
     * @param  array<array-key, mixed>  $part
     */
    public function publish(Model $record, array $part, Authenticatable $actor): void;
}
