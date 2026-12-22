<?php

declare(strict_types=1);

namespace Capell\Frontend\Listeners;

use Capell\Core\Facades\CapellCore;
use Capell\Frontend\Actions\RefreshStoredPublicPagesAction;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Events\SettingsSaved;
use Spatie\LaravelSettings\Settings;
use Throwable;

/**
 * A package names the settings its public output depends on in capell.json, under
 * performance.cacheSafety.invalidationSources. Saving one of them refreshes the stored pages;
 * any other settings class leaves them alone.
 */
final class RefreshPublicPagesAfterPackageSettingsSaved
{
    public function handle(SettingsSaved $event): void
    {
        if (! $this->changesPublicPages($event->settings)) {
            return;
        }

        DB::afterCommit(static function (): void {
            try {
                RefreshStoredPublicPagesAction::run();
            } catch (Throwable $throwable) {
                // The setting is already saved, so the person saving it must not see an error page.
                report($throwable);
            }
        });
    }

    private function changesPublicPages(Settings $settings): bool
    {
        foreach (CapellCore::getInstalledPackages() as $package) {
            foreach ($package->performanceBudget->cacheSafety->invalidationSources ?? [] as $source) {
                if (is_string($source['settings'] ?? null) && $settings instanceof $source['settings']) {
                    return true;
                }
            }
        }

        return false;
    }
}
