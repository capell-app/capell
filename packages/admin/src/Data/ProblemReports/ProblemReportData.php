<?php

declare(strict_types=1);

namespace Capell\Admin\Data\ProblemReports;

use Spatie\LaravelData\Data;

final class ProblemReportData extends Data
{
    public function __construct(
        public readonly string $title,
        public readonly string $body,
    ) {}
}
