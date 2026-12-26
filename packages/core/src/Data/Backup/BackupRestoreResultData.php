<?php

declare(strict_types=1);

namespace Capell\Core\Data\Backup;

use Override;
use Spatie\LaravelData\Data;

final class BackupRestoreResultData extends Data
{
    /** The data is back, and the installed code has migrations it has not run. */
    public const string CODE_IS_NEWER = 'code_is_newer';

    /** The data is back and the versions are those of the backup, but migration files wait that it has not run. */
    public const string FILES_ARE_WAITING = 'files_are_waiting';

    public function __construct(
        public string $snapshotId,
        public string $database,
        public int $mediaFiles,
        public string $doctorStatus,
        /** @var list<string> How the running application differs from the one the snapshot was taken on */
        public array $applicationDifferences = [],
        /** @var list<array{id: string, label: string, message: string, remediation: string|null}> Checks that can pass only after the upgrade */
        public array $checksAfterUpgrade = [],
    ) {}

    /** @return array{snapshot_id: string, database: string, media_files: int, doctor_status: string, application_differences: list<string>, checks_after_upgrade: list<array{id: string, label: string, message: string, remediation: string|null}>} */
    #[Override]
    public function toArray(): array
    {
        return [
            'snapshot_id' => $this->snapshotId,
            'database' => $this->database,
            'media_files' => $this->mediaFiles,
            'doctor_status' => $this->doctorStatus,
            'application_differences' => $this->applicationDifferences,
            'checks_after_upgrade' => $this->checksAfterUpgrade,
        ];
    }
}
