<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Dashboard;

use Capell\Core\Models\Site;
use DateTimeZone;
use Filament\Support\Facades\FilamentTimezone;

final class ResolveDashboardSiteTimezoneAction
{
    public function handle(Site $site): string
    {
        $zones = config('capell-admin.dashboard.work_first.site_timezones', []);
        $zone = is_array($zones) ? ($zones[$site->uuid] ?? FilamentTimezone::get()) : 'UTC';

        return is_string($zone) && in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC';
    }
}
