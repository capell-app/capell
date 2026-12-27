<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;

/**
 * PHP takes files of 2 MB unless its settings say otherwise, and an ordinary phone photo is larger.
 */
final class UploadLimitCheck extends AbstractDoctorCheck
{
    /** Room for a photo as a phone takes it. */
    private const int PHOTO_BYTES = 8 * 1024 * 1024;

    /** @param  array<string, string>|null  $settings  PHP's own settings, unless a test gives others. */
    public function __construct(private readonly ?array $settings = null) {}

    protected function id(): string
    {
        return 'core.uploads.limit';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Warning;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $settings = $this->settings ?? [
            'upload_max_filesize' => (string) ini_get('upload_max_filesize'),
            'post_max_size' => (string) ini_get('post_max_size'),
        ];
        // Zero means that PHP sets no limit. PHP reads 1.5G as 1G with a warning, which must not stop the doctor.
        $limits = array_filter(array_map(static fn (string $value): int => @ini_parse_quantity($value), $settings), static fn (int $bytes): bool => $bytes > 0);
        $limit = $limits === [] ? null : min($limits);
        $evidence = ['settings' => $settings, 'limit_bytes' => $limit];

        // The end of an install is about the install. Site Health and the doctor say this afterwards.
        if ($installSummary || $limit === null || $limit >= self::PHOTO_BYTES) {
            return new DoctorCheckResultData(
                label: (string) __('capell-core::health.upload_limit.label'),
                passed: true,
                message: $limit === null
                    ? (string) __('capell-core::health.upload_limit.no_limit')
                    : (string) __('capell-core::health.upload_limit.limit', ['limit' => $this->megabytes($limit)]),
                severity: $this->severity(),
                evidence: $evidence,
            );
        }

        return new DoctorCheckResultData(
            label: (string) __('capell-core::health.upload_limit.label'),
            passed: false,
            message: (string) __('capell-core::health.upload_limit.small', ['limit' => $this->megabytes($limit)]),
            remediation: (string) __('capell-core::health.upload_limit.small_remediation'),
            severity: $this->severity(),
            evidence: $evidence,
        );
    }

    private function megabytes(int $bytes): string
    {
        return (string) (floor($bytes / 1048576 * 10) / 10);
    }
}
