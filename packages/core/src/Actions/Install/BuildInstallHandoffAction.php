<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Data\Diagnostics\DoctorWarningSummaryData;
use Capell\Core\Data\Install\InstallHandoffData;
use Capell\Core\Data\Install\InstallRunResultData;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Support\Install\InstallHandoffTips;
use Capell\Core\Support\Install\InstallPlan;
use Capell\Core\Support\Install\InstallRecommendationRepository;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildInstallHandoffAction
{
    use AsFake;
    use AsObject;

    private const string INSTALL_DOCS_URL = 'https://docs.capell.app/getting-started/install/';

    public function __construct(
        private readonly InstallHandoffTips $tips,
        private readonly InstallRecommendationRepository $presets,
    ) {}

    /**
     * @param  list<string>  $warnings
     */
    public function handle(
        InstallInputData $inputData,
        InstallRunResultData $result,
        ?string $adminUrl,
        string $firstPageStatus,
        array $warnings,
        ?string $adminEmail = null,
        bool $addedPages = true,
        ?string $applicationHomeRoute = null,
        ?string $demoUrl = null,
        bool $homeRouteUncertain = false,
    ): InstallHandoffData {
        $doctorStatus = in_array($result->doctorStatus, ['passed', 'qualified_warning'], true)
            ? $result->doctorStatus
            : 'unknown';
        $migrationsCompleted = in_array(InstallPlan::STEP_RUN_MIGRATIONS_POST, $result->completedSteps, true);
        $setupCompleted = in_array(InstallPlan::STEP_MARK_CORE_INSTALLED, $result->completedSteps, true);
        $completed = $migrationsCompleted && $setupCompleted && $doctorStatus !== 'unknown';

        $needsFrontendBuild = (in_array('capell-app/frontend', $result->selectedPackages, true)
            || in_array(InstallPlan::packageAfterInstallStepKey('capell-app/frontend'), $result->completedSteps, true))
            && ! in_array(InstallPlan::STEP_REBUILD_RESOURCES, $result->completedSteps, true);
        if ($needsFrontendBuild) {
            $warnings[] = 'This install did not record a frontend asset build. Run the application package manager install and production build before opening Admin or the public page.';
        }

        $nonDoctorWarningCount = count(array_unique($warnings));
        foreach ($result->doctorWarnings as $warning) {
            $warnings[] = $warning['message'] . ' ' . __('capell-core::health.doctor.handoff_pointer', ['command' => DoctorWarningSummaryData::LIST_COMMAND]);
        }

        $selectedPackages = array_values(collect($result->selectedPackages)
            ->filter(fn (mixed $package): bool => is_string($package) && $package !== '')
            ->unique()
            ->sort()
            ->values()
            ->all());
        $safeAdminUrl = $this->safeHttpUrl($adminUrl);
        $safePublicUrl = $this->safeHttpUrl($inputData->siteUrl) ?? '';
        $safeFirstPageStatus = in_array($firstPageStatus, ['editable', 'present_unverified', 'draft', 'missing'], true)
            ? $firstPageStatus
            : 'unavailable';

        return new InstallHandoffData(
            schemaVersion: 1,
            status: $completed ? 'completed' : 'incomplete',
            selectedPackages: $selectedPackages,
            outcomes: [
                'migrations' => $migrationsCompleted ? 'completed' : 'incomplete',
                'setup' => $setupCompleted ? 'completed' : 'incomplete',
                'doctor' => $doctorStatus,
            ],
            urls: [
                'admin' => $safeAdminUrl,
                'public' => $safePublicUrl,
            ],
            firstPage: ['status' => $safeFirstPageStatus],
            warnings: array_values(collect($warnings)
                ->filter(fn (mixed $warning): bool => is_string($warning) && trim($warning) !== '')
                ->map(fn (string $warning): string => $this->sanitizeWarning($warning))
                ->unique()
                ->values()
                ->all()),
            nextAction: $completed && $needsFrontendBuild
                ? [
                    'label' => 'Install and build frontend assets before opening Admin or the public page',
                    'url' => self::INSTALL_DOCS_URL . '#themes-and-frontend-assets',
                ]
                : ($completed ? [
                    'label' => 'Create and verify your first editable public page',
                    'url' => InstallHandoffTips::FIRST_PAGE_GUIDE_URL,
                ]
                : [
                    'label' => 'Review installation and resolve incomplete checks',
                    'url' => self::INSTALL_DOCS_URL,
                ]),
            publicImpact: [
                'summary' => $completed
                    ? 'Capell completed the selected foundation and extension setup. Public rendering remains application-owned.'
                    : 'Capell installation has not produced a complete verified handoff.',
                'accountConnection' => 'not_required',
                'telemetrySubmission' => 'not_performed',
            ],
            tips: $this->tips->build(
                inputData: $inputData,
                selectedPackages: $selectedPackages,
                completed: $completed,
                needsFrontendBuild: $needsFrontendBuild,
                adminUrl: $safeAdminUrl,
                adminEmail: $adminEmail,
                publicUrl: $safePublicUrl,
                firstPageStatus: $safeFirstPageStatus,
                addedPages: $addedPages,
                applicationHomeRoute: $applicationHomeRoute,
                demoUrl: $demoUrl,
                homeRouteUncertain: $homeRouteUncertain,
            ),
            warningCount: $nonDoctorWarningCount + array_sum(array_column($result->doctorWarnings, 'count')),
            preset: $this->preset($inputData),
            applicationHomeRoute: $applicationHomeRoute,
        );
    }

    /** @return array{key: string, label: string}|null */
    private function preset(InstallInputData $inputData): ?array
    {
        if ($inputData->presetKey === null || $inputData->presetKey === '') {
            return null;
        }

        return [
            'key' => $inputData->presetKey,
            'label' => $this->presets->find($inputData->presetKey)->label ?? $inputData->presetKey,
        ];
    }

    private function safeHttpUrl(?string $url): ?string
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        $parts = parse_url(trim($url));

        if (! is_array($parts)
            || ! is_string($parts['scheme'] ?? null)
            || ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || ! is_string($parts['host'] ?? null)
            || $parts['host'] === ''
        ) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = is_int($parts['port'] ?? null) ? ':' . $parts['port'] : '';
        $path = is_string($parts['path'] ?? null) && $parts['path'] !== '' ? $parts['path'] : '/';

        return sprintf('%s://%s%s%s', $scheme, strtolower($parts['host']), $port, $path);
    }

    private function sanitizeWarning(string $warning): string
    {
        $sanitized = str_replace(
            array_values(array_filter([
                rtrim(base_path(), DIRECTORY_SEPARATOR),
                rtrim(storage_path(), DIRECTORY_SEPARATOR),
                rtrim(config_path(), DIRECTORY_SEPARATOR),
            ])),
            '<application>',
            trim($warning),
        );
        $sanitized = preg_replace(
            '/\b(password|token|secret|api[_-]?key)=([^\s]+)/i',
            '$1=[REDACTED]',
            $sanitized,
        );

        return mb_substr(is_string($sanitized) ? $sanitized : 'Install warning was redacted.', 0, 500);
    }
}
