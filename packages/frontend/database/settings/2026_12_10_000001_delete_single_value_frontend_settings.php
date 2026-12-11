<?php

declare(strict_types=1);

use Capell\Frontend\Support\Maintenance\MaintenanceManifestStore;
use Illuminate\Support\Facades\Log;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    #[Override]
    public function up(): void
    {
        $this->keepMaintenanceSwitchesInactive();

        // Capell always serves its own 404 and maintenance pages; static generation was never read.
        foreach (['enable_static_generation', 'custom_error_page_enabled', 'custom_maintenance_page_enabled'] as $key) {
            $this->migrator->deleteIfExists('frontend.' . $key);
        }
    }

    /**
     * While custom maintenance pages were off, Capell's site and global maintenance switches did
     * nothing, so a switch left on kept the site online. Now that the pages are always served, turn
     * those switches off so the site visitors see does not change on upgrade.
     */
    private function keepMaintenanceSwitchesInactive(): void
    {
        if (! $this->migrator->exists('frontend.custom_maintenance_page_enabled')) {
            return;
        }

        $stored = null;
        $this->migrator->update('frontend.custom_maintenance_page_enabled', function (mixed $value) use (&$stored): mixed {
            $stored = $value;

            return $value;
        });

        if ($stored !== false) {
            return;
        }

        $store = resolve(MaintenanceManifestStore::class);

        try {
            $manifest = $store->read();
        } catch (Throwable $throwable) {
            Log::warning('Capell could not read the maintenance manifest while retiring custom_maintenance_page_enabled.', ['exception' => $throwable]);

            return;
        }

        $switchedOff = [];

        if (($manifest['global_active'] ?? false) === true) {
            $store->setGlobalActive(false);
            $switchedOff[] = 'global';
        }

        foreach (($manifest['sites'] ?? []) as $siteId => $site) {
            if (is_array($site) && ($site['active'] ?? false) === true && is_numeric($siteId)) {
                $store->setSiteActive((int) $siteId, false);
                $switchedOff[] = 'site ' . $siteId;
            }
        }

        if ($switchedOff !== []) {
            Log::notice('Capell switched off maintenance switches that had no effect while custom maintenance pages were off, so the site stays online.', ['switches' => $switchedOff]);
        }
    }
};
