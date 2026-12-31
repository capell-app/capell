<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Enums\Install\InstallMode;

final class GeneratedTailwindCssCheck extends AbstractDoctorCheck
{
    protected function id(): string
    {
        return 'core.tailwind.generated';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Critical;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $paths = array_values(array_unique(array_filter([
            resource_path('css/capell/frontend.css'),
            public_path('vendor/capell-frontend/css/frontend.css'),
        ], fn (string $path): bool => $path !== '')));

        foreach ($paths as $path) {
            if (is_file($path)) {
                return new DoctorCheckResultData((string) __('capell-core::doctor.tailwind_css.label'), true, (string) __('capell-core::doctor.tailwind_css.found', ['file' => str_replace(base_path() . DIRECTORY_SEPARATOR, '', $path)]));
            }
        }

        // An embedded install leaves the host's Vite and Tailwind build alone, so the stylesheet is the host's to build.
        if (InstallMode::isEmbedded()) {
            return new DoctorCheckResultData((string) __('capell-core::doctor.tailwind_css.label'), true, (string) __('capell-core::doctor.tailwind_css.embedded'));
        }

        if (! app()->bound('capell.tailwind.generator')) {
            return new DoctorCheckResultData((string) __('capell-core::doctor.tailwind_css.label'), true, (string) __('capell-core::doctor.tailwind_css.no_generator'));
        }

        return new DoctorCheckResultData(
            (string) __('capell-core::doctor.tailwind_css.label'),
            false,
            (string) __('capell-core::doctor.tailwind_css.missing'),
            (string) __('capell-core::doctor.tailwind_css.remediation'),
        );
    }
}
