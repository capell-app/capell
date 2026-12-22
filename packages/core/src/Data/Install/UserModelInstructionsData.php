<?php

declare(strict_types=1);

namespace Capell\Core\Data\Install;

final readonly class UserModelInstructionsData
{
    /** @param list<string> $lines What to run and paste, in order, one entry for each printed line. */
    public function __construct(
        public string $message,
        public array $lines,
    ) {}
}
