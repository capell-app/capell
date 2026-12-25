<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Themes;

use Spatie\LaravelData\Data;

final class ThemeChangeNoteData extends Data
{
    /**
     * @param  string  $title  What happens, in one sentence, as plain text
     * @param  list<string>  $lines  What it happens to, one line each, as plain text
     * @param  bool  $remains  Whether it is still so after the change, so that the screen goes on saying it
     */
    public function __construct(
        public string $title,
        public array $lines = [],
        public bool $remains = false,
    ) {}
}
