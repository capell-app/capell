<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Support\Install\ViteInputsHelper;
use Capell\Core\Support\Json\JsonCodec;
use Capell\Core\Support\Packages\PackageInstallRoot;
use Throwable;

final class ViteInputsCheck extends AbstractDoctorCheck
{
    protected function id(): string
    {
        return 'core.assets.vite-inputs';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Critical;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $manifestPath = base_path('bootstrap/cache/capell-vite-inputs.json');

        if (! is_file($manifestPath)) {
            return new DoctorCheckResultData((string) __('capell-core::doctor.vite.label'), true, (string) __('capell-core::doctor.vite.none'));
        }

        try {
            $manifest = JsonCodec::decodeArray((string) file_get_contents($manifestPath));
        } catch (Throwable) {
            $manifest = null;
        }

        if (! is_array($manifest) || ! is_array($manifest['inputs'] ?? null)) {
            return new DoctorCheckResultData((string) __('capell-core::doctor.vite.label'), false, (string) __('capell-core::doctor.vite.invalid'), (string) __('capell-core::doctor.vite.invalid_remediation'));
        }

        if ($manifest['inputs'] === []) {
            return new DoctorCheckResultData((string) __('capell-core::doctor.vite.label'), true, (string) __('capell-core::doctor.vite.empty'));
        }

        $viteConfigPath = collect(['vite.config.js', 'vite.config.mjs', 'vite.config.ts'])
            ->map(static fn (string $file): string => base_path($file))
            ->first(static fn (string $file): bool => is_file($file));

        if (! is_string($viteConfigPath) || ! ViteInputsHelper::isUsed((string) file_get_contents($viteConfigPath))) {
            return new DoctorCheckResultData(
                (string) __('capell-core::doctor.vite.label'),
                false,
                (string) __('capell-core::doctor.vite.not_included'),
                sprintf(
                    "Import capellViteInputs from './%s' and spread ...capellViteInputs() into the Laravel Vite input array.",
                    PackageInstallRoot::relativeToApplication('capell-app/frontend', 'resources/js/capell-vite-inputs.js'),
                ),
            );
        }

        return new DoctorCheckResultData((string) __('capell-core::doctor.vite.label'), true, (string) __('capell-core::doctor.vite.passed', ['count' => count($manifest['inputs'])]));
    }
}
