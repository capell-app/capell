<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class StorageDisksWritableCheck extends AbstractDoctorCheck
{
    protected function id(): string
    {
        return 'core.storage.writable';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Critical;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $assetsDisk = config('capell.assets.disk', 'local');
        $diskNames = array_values(array_unique(array_filter([is_string($assetsDisk) ? $assetsDisk : null], fn (mixed $value): bool => $value !== null)));
        $failed = [];
        $skipped = [];

        foreach ($diskNames as $diskName) {
            $config = config('filesystems.disks', []);
            if (! isset($config[$diskName])) {
                $skipped[] = $diskName;

                continue;
            }

            try {
                $testFile = '.capell-doctor-probe-' . bin2hex(random_bytes(8));
                $disk = Storage::disk($diskName);
                $disk->put($testFile, '');
                $disk->delete($testFile);
            } catch (Throwable) {
                $failed[] = $diskName;
            }
        }

        if ($failed !== []) {
            return new DoctorCheckResultData((string) __('capell-core::doctor.storage_disks.label'), false, (string) __('capell-core::doctor.storage_disks.not_writable', ['disks' => implode(', ', $failed)]), (string) __('capell-core::doctor.storage_disks.remediation'));
        }

        $checked = array_diff($diskNames, $skipped);

        return $skipped !== []
            ? new DoctorCheckResultData((string) __('capell-core::doctor.storage_disks.label'), true, (string) __('capell-core::doctor.storage_disks.checked', ['disks' => $checked !== [] ? implode(', ', $checked) : (string) __('capell-core::doctor.storage_disks.none')]))
            : new DoctorCheckResultData((string) __('capell-core::doctor.storage_disks.label'), true, (string) __('capell-core::doctor.storage_disks.passed'));
    }
}
