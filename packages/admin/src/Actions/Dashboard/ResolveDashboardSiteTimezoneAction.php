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
        $chosen = $site->admin['timezone'] ?? null;

        return $this->isZone($chosen) ? $chosen : $this->withoutChoice($site);
    }

    /** The zone of a site whose owner has not chosen one: the configuration's, else the admin's. */
    public function withoutChoice(Site $site): string
    {
        $zones = config('capell-admin.dashboard.work_first.site_timezones', []);
        $zone = is_array($zones) ? ($zones[$site->uuid] ?? FilamentTimezone::get()) : 'UTC';

        return $this->isZone($zone) ? $zone : 'UTC';
    }

    /** @phpstan-assert-if-true string $zone */
    private function isZone(mixed $zone): bool
    {
        return is_string($zone) && in_array($zone, DateTimeZone::listIdentifiers(), true);
    }
}
