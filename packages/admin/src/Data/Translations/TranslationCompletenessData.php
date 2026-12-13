<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Translations;

use Spatie\LaravelData\Data;

final class TranslationCompletenessData extends Data
{
    /** @param list<string> $missingPaths */
    public function __construct(
        public readonly ?int $percentage,
        public readonly array $missingPaths,
    ) {}
}
