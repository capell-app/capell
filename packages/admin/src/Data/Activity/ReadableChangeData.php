<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Activity;

use Spatie\LaravelData\Data;

/**
 * One change in the words of the form: either a sentence that says it all, such as "Hidden from 25 Dec 2026",
 * or the value before and after, in parts of which the changed ones are marked.
 */
final class ReadableChangeData extends Data
{
    /**
     * @param  list<array{text: string, changed: bool}>  $before
     * @param  list<array{text: string, changed: bool}>  $after
     * @param  bool  $sentenceSaysAll  the sentence can stand alone in a summary, without the name of the field
     */
    public function __construct(
        public readonly string $label,
        public readonly array $before = [],
        public readonly array $after = [],
        public readonly ?string $sentence = null,
        public readonly bool $sentenceSaysAll = false,
    ) {}
}
