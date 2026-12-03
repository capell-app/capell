<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;

/** @experimental */
interface DashboardAudienceWidget
{
    public static function hasRecordedVisits(Authenticatable $actor, string $period, ?int $siteId, ?string $language): bool;
}
