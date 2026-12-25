<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Upgrade;

use Capell\Core\Data\VersionAudit;
use Capell\Core\Models\UpgradeLogEntry;
use Capell\Core\Models\UpgradeRun;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

class AuditInstalledVersionsAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, string>  $composerVersions
     */
    public function handle(array $composerVersions): VersionAudit
    {
        /** @var array<string, string> $ledger */
        $ledger = ReadLatestInstalledVersionsAction::run();

        $composerOnly = array_values(array_diff(array_keys($composerVersions), array_keys($ledger)));
        $ledgerOnly = array_values(array_diff(
            array_keys($ledger),
            array_keys($composerVersions),
            config()->array('capell.retired_packages', []),
        ));

        $downgrades = [];
        foreach ($composerVersions as $package => $composerVersion) {
            $ledgerVersion = $ledger[$package] ?? null;
            if ($ledgerVersion === null) {
                continue;
            }

            if (! $this->isComparableVersion($ledgerVersion)) {
                continue;
            }

            if ($this->isComparableVersion($composerVersion)) {
                if (version_compare($composerVersion, $ledgerVersion) < 0) {
                    $downgrades[$package] = ['from' => $ledgerVersion, 'to' => $composerVersion];
                }

                continue;
            }

            if (str_contains($composerVersion, 'dev')) {
                $downgrades[$package] = ['from' => $ledgerVersion, 'to' => $composerVersion];
            }
        }

        return new VersionAudit(
            composerOnly: $composerOnly,
            ledgerOnly: $ledgerOnly,
            downgrades: $downgrades,
            hasHistory: $this->hasUpgradeHistory(),
        );
    }

    /**
     * A site that was never upgraded has an empty upgrade log and no upgrade that started. An upgrade that stopped
     * part-way, or ran only its migrations or only its steps, records no version either: that site has a history
     * whose versions are missing, and the audit must go on saying so.
     */
    private function hasUpgradeHistory(): bool
    {
        if (UpgradeLogEntry::query()->exists()) {
            return true;
        }

        try {
            return UpgradeRun::query()->where('dry_run', false)->whereNotNull('started_at')->exists();
        } catch (Throwable) {
            // A site from before upgrade runs were recorded has no such table, and so no run to find.
            return false;
        }
    }

    private function isComparableVersion(string $version): bool
    {
        // Composer reports an unversioned root package as 1.0.0+no-version-set; that is a placeholder, not a release.
        if (str_contains($version, '+no-version-set')) {
            return false;
        }

        return preg_match('/^v?\d+(\.\d+)*/i', $version) === 1;
    }
}
