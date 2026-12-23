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
        $chosen = is_array($site->admin) ? ($site->admin['timezone'] ?? null) : null;

        return is_string($chosen) && in_array($chosen, DateTimeZone::listIdentifiers(), true) ? $chosen : $this->unlessChosen($site);
    }

    /** The zone of a site whose owner has not chosen one. */
    public function unlessChosen(?Site $site): string
    {
        $zones = config('capell-admin.dashboard.work_first.site_timezones', []);
        $zone = is_array($zones) ? ($zones[$site->uuid ?? ''] ?? FilamentTimezone::get()) : 'UTC';

        return is_string($zone) && in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC';
    }
}
