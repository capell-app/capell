<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Diagnostics;

use Capell\Core\Actions\Install\CallArtisanCommandAction;
use Capell\Core\Contracts\DoctorCheck;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Data\Diagnostics\DoctorReportData;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Diagnostics\Checks\CommandMemoryCheck;
use Capell\Core\Support\Diagnostics\Checks\ConfigFilesCheck;
use Capell\Core\Support\Diagnostics\Checks\DatabaseBackupBinariesCheck;
use Capell\Core\Support\Diagnostics\Checks\DefaultThemeAndLayoutCheck;
use Capell\Core\Support\Diagnostics\Checks\DeprecationsCheck;
use Capell\Core\Support\Diagnostics\Checks\ExtensionVerificationCheck;
use Capell\Core\Support\Diagnostics\Checks\FoundationVersionAlignmentCheck;
use Capell\Core\Support\Diagnostics\Checks\GeneratedTailwindCssCheck;
use Capell\Core\Support\Diagnostics\Checks\HomepageRouteCheck;
use Capell\Core\Support\Diagnostics\Checks\HostingPlatformCheck;
use Capell\Core\Support\Diagnostics\Checks\HostLoadCheck;
use Capell\Core\Support\Diagnostics\Checks\InstalledPackagesCheck;
use Capell\Core\Support\Diagnostics\Checks\InstalledRuntimeCheck;
use Capell\Core\Support\Diagnostics\Checks\InstallLifecycleCheck;
use Capell\Core\Support\Diagnostics\Checks\ManifestContractsCheck;
use Capell\Core\Support\Diagnostics\Checks\MigrationsCheck;
use Capell\Core\Support\Diagnostics\Checks\MorphMapCheck;
use Capell\Core\Support\Diagnostics\Checks\PackageCacheFreshnessCheck;
use Capell\Core\Support\Diagnostics\Checks\PageTreeCheck;
use Capell\Core\Support\Diagnostics\Checks\PageUrlSiteDomainsCheck;
use Capell\Core\Support\Diagnostics\Checks\QueueWorkerCheck;
use Capell\Core\Support\Diagnostics\Checks\RuntimeRoleCheck;
use Capell\Core\Support\Diagnostics\Checks\RuntimeToolingCheck;
use Capell\Core\Support\Diagnostics\Checks\SecurityPostureCheck;
use Capell\Core\Support\Diagnostics\Checks\SeedDataCheck;
use Capell\Core\Support\Diagnostics\Checks\SharedCacheStoreCheck;
use Capell\Core\Support\Diagnostics\Checks\SlowPagesCheck;
use Capell\Core\Support\Diagnostics\Checks\StorageDisksWritableCheck;
use Capell\Core\Support\Diagnostics\Checks\UploadLimitCheck;
use Capell\Core\Support\Diagnostics\Checks\ViteInputsCheck;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * @method static DoctorReportData run(bool $installSummary = false, bool $includePackageDoctors = true)
 */
final class BuildDoctorReportAction
{
    use AsFake;
    use AsObject;

    /** @var list<class-string<DoctorCheck>> */
    public const array CORE_CHECKS = [
        MigrationsCheck::class,
        InstallLifecycleCheck::class,
        MorphMapCheck::class,
        StorageDisksWritableCheck::class,
        SeedDataCheck::class,
        ConfigFilesCheck::class,
        ManifestContractsCheck::class,
        InstalledPackagesCheck::class,
        PackageCacheFreshnessCheck::class,
        InstalledRuntimeCheck::class,
        ExtensionVerificationCheck::class,
        DeprecationsCheck::class,
        SecurityPostureCheck::class,
        FoundationVersionAlignmentCheck::class,
        ViteInputsCheck::class,
        GeneratedTailwindCssCheck::class,
        HomepageRouteCheck::class,
        DefaultThemeAndLayoutCheck::class,
        PageUrlSiteDomainsCheck::class,
        PageTreeCheck::class,
        RuntimeRoleCheck::class,
        RuntimeToolingCheck::class,
        DatabaseBackupBinariesCheck::class,
        SharedCacheStoreCheck::class,
        HostingPlatformCheck::class,
        QueueWorkerCheck::class,
        HostLoadCheck::class,
        SlowPagesCheck::class,
        UploadLimitCheck::class,
        CommandMemoryCheck::class,
    ];

    public function handle(bool $installSummary = false, bool $includePackageDoctors = true): DoctorReportData
    {
        $checks = collect(self::CORE_CHECKS)
            ->map(fn (string $check): DoctorCheckResultData => resolve($check)->check($installSummary))
            ->reject(fn (DoctorCheckResultData $check): bool => $check->id === CommandMemoryCheck::ID && $check->passed);

        $checks = $checks->merge(collect(app()->tagged(DoctorCheck::TAG))
            ->map(fn (DoctorCheck $check): DoctorCheckResultData => $this->blockingWhenFailed($check->check($installSummary))))
            ->keyBy(fn (DoctorCheckResultData $check): string => $check->id)
            ->values();

        if ($installSummary && $includePackageDoctors) {
            $checks = $checks->merge($this->installedPackageDoctorChecks());
        }

        return DoctorReportData::fromChecks($checks);
    }

    /**
     * Package and third-party checks were never allowed to fail quietly: a
     * failure they report stops the doctor whatever severity they declared.
     * Only the core checks decide for themselves which failures are advisory.
     */
    private function blockingWhenFailed(DoctorCheckResultData $check): DoctorCheckResultData
    {
        if ($check->passed || $check->severity === DoctorCheckSeverity::Critical) {
            return $check;
        }

        return new DoctorCheckResultData(
            label: $check->label,
            passed: false,
            message: $check->message,
            remediation: $check->remediation,
            id: $check->id,
            severity: DoctorCheckSeverity::Critical,
            evidence: $check->evidence,
        );
    }

    /** @return Collection<int, DoctorCheckResultData> */
    private function installedPackageDoctorChecks(): Collection
    {
        return CapellCore::getPackages(withoutCore: true)
            ->filter(fn (PackageData $package): bool => $package->isInstalled())
            ->map(fn (PackageData $package): ?string => $package->getDoctorCommand())
            ->filter(fn (?string $command): bool => is_string($command)
                && $command !== ''
                && $command !== 'capell:doctor')
            ->flatMap(fn (string $command): array => $this->runPackageDoctorCommand($command))
            ->values();
    }

    /** @return array<int, DoctorCheckResultData> */
    private function runPackageDoctorCommand(string $command): array
    {
        try {
            $result = CallArtisanCommandAction::run($command, ['--json' => true]);
            $decoded = json_decode((string) $result->output, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $throwable) {
            return [new DoctorCheckResultData(
                label: (string) __('capell-core::doctor.package.label', ['command' => $command]),
                passed: false,
                message: $throwable->getMessage(),
                remediation: (string) __('capell-core::doctor.package.run_remediation', ['command' => $command]),
                id: 'package-doctor.execution-failed',
                severity: DoctorCheckSeverity::Critical,
                evidence: ['command' => $command],
            )];
        }

        if (! is_array($decoded) || ! is_array($decoded['checks'] ?? null)) {
            return [new DoctorCheckResultData(
                label: (string) __('capell-core::doctor.package.label', ['command' => $command]),
                passed: false,
                message: (string) __('capell-core::doctor.package.invalid'),
                remediation: (string) __('capell-core::doctor.package.invalid_remediation', ['command' => $command]),
                id: 'package-doctor.invalid-contract',
                severity: DoctorCheckSeverity::Critical,
                evidence: ['command' => $command],
            )];
        }

        $invalidContract = collect($decoded['checks'])->contains(function (mixed $check): bool {
            if (! is_array($check)) {
                return true;
            }

            $id = $check['id'] ?? null;
            $severity = $check['severity'] ?? null;

            return ! is_string($id)
                || preg_match('/^[a-z0-9]+(?:[.-][a-z0-9]+)*$/', $id) !== 1
                || ! is_string($severity)
                || DoctorCheckSeverity::tryFrom($severity) === null;
        });

        if ($invalidContract) {
            return [new DoctorCheckResultData(
                label: (string) __('capell-core::doctor.package.label', ['command' => $command]),
                passed: false,
                message: (string) __('capell-core::doctor.package.contract'),
                remediation: (string) __('capell-core::doctor.package.contract_remediation', ['command' => $command]),
                id: 'package-doctor.invalid-contract',
                severity: DoctorCheckSeverity::Critical,
                evidence: ['command' => $command],
            )];
        }

        return collect($decoded['checks'])
            ->filter(fn (mixed $check): bool => is_array($check))
            ->map(fn (array $check): DoctorCheckResultData => $this->blockingWhenFailed(new DoctorCheckResultData(
                label: (string) ($check['label'] ?? (string) __('capell-core::doctor.package.label', ['command' => $command])),
                passed: (bool) ($check['passed'] ?? false),
                message: (string) ($check['message'] ?? ''),
                remediation: isset($check['remediation']) ? (string) $check['remediation'] : null,
                id: (string) $check['id'],
                severity: DoctorCheckSeverity::from((string) $check['severity']),
                evidence: is_array($check['evidence'] ?? null) ? $check['evidence'] : [],
            )))
            ->values()
            ->all();
    }
}
