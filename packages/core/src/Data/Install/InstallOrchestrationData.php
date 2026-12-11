<?php

declare(strict_types=1);

namespace Capell\Core\Data\Install;

use Spatie\LaravelData\Data;

final class InstallOrchestrationData extends Data
{
    public function __construct(
        public readonly bool $outputPlan,
        public readonly bool $runNpmBuild,
        /** @var array<string> */
        public readonly array $cachesToClear,
        public readonly ?string $resumeCommand = null,
        public readonly bool $passwordOmitted = false,
    ) {}
}
