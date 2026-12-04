<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Dashboard;

use Capell\Admin\Enums\DashboardAlertStateEnum;
use Spatie\LaravelData\Data;

/** One measured thing on a status card, such as "3 failed jobs". */
final class DashboardAlertSignalData extends Data
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly int $count,
        public readonly DashboardAlertStateEnum $state,
    ) {}
}
