<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Actions\Backup\RestoreBackupAction;
use Capell\Core\Data\Backup\BackupRestoreResultData;
use Capell\Core\Exceptions\Backup\ScratchRestoreFailedException;
use Illuminate\Console\Command;
use Symfony\Component\Console\Command\Command as CommandAlias;
use Throwable;

final class RestoreBackupCommand extends Command
{
    protected $hidden = true;

    protected $signature = 'capell:backup:restore
        {snapshot : Manifest-backed snapshot identifier}
        {scratch-database : New scratch database name}
        {--media-disk= : Non-live disk for restored media}
        {--media-prefix= : Empty non-live prefix for restored media}
        {--accept-key-mismatch : Restore although the snapshot was taken with a different APP_KEY}';

    protected $description = 'Restore a Capell snapshot into isolated scratch targets and run doctor verification.';

    public function handle(RestoreBackupAction $restoreBackup): int
    {
        try {
            $result = RestoreBackupAction::run(
                snapshotId: (string) $this->argument('snapshot'),
                scratchDatabase: (string) $this->argument('scratch-database'),
                mediaDisk: is_string($this->option('media-disk')) ? $this->option('media-disk') : null,
                mediaPrefix: is_string($this->option('media-prefix')) ? $this->option('media-prefix') : null,
                acceptKeyMismatch: (bool) $this->option('accept-key-mismatch'),
            );
        } catch (ScratchRestoreFailedException $exception) {
            $this->reportScratchFailure($exception);

            return CommandAlias::FAILURE;
        } catch (Throwable $throwable) {
            $this->components->error($throwable->getMessage());

            return CommandAlias::FAILURE;
        }

        $codeIsNewer = $result->doctorStatus === BackupRestoreResultData::CODE_IS_NEWER;
        $filesAreWaiting = $result->doctorStatus === BackupRestoreResultData::FILES_ARE_WAITING;

        $this->components->info($codeIsNewer || $filesAreWaiting ? (string) __('capell-core::backup.restore_data_is_back', ['snapshot' => $result->snapshotId]) : 'Scratch restore verified: ' . $result->snapshotId);
        $this->components->twoColumnDetail('Scratch database', $result->database);
        $this->components->twoColumnDetail('Media files', number_format($result->mediaFiles));

        if ($result->applicationDifferences !== []) {
            $this->components->warn((string) __('capell-core::backup.state_differs_heading'));
            $this->components->bulletList($result->applicationDifferences);
        }

        if ($codeIsNewer) {
            $this->components->warn((string) __('capell-core::backup.restore_code_is_newer'));
            $this->components->bulletList([
                (string) __('capell-core::backup.restore_next_upgrade'),
                (string) __('capell-core::backup.restore_next_go_back'),
            ]);
        }

        if ($filesAreWaiting) {
            $this->components->warn((string) __('capell-core::backup.restore_files_are_waiting'));
            $this->components->bulletList([
                (string) __('capell-core::backup.restore_next_delete_files'),
                (string) __('capell-core::backup.restore_next_run_files'),
            ]);
        }

        if ($codeIsNewer || $filesAreWaiting) {
            // A plain line, because the components shorten a path, and SQLite needs the whole one.
            $this->line('DB_DATABASE=' . $result->database);
        }

        if ($result->checksAfterUpgrade !== []) {
            $this->components->warn((string) __('capell-core::backup.restore_checks_after_upgrade'));
            $this->components->bulletList(array_map(
                static fn (array $check): string => (string) __('capell-core::backup.restore_failed_check', ['label' => $check['label'], 'id' => $check['id'], 'message' => $check['message']]),
                $result->checksAfterUpgrade,
            ));
        }

        return CommandAlias::SUCCESS;
    }

    private function reportScratchFailure(ScratchRestoreFailedException $exception): void
    {
        $failure = $exception->failure;

        $this->components->error($exception->getMessage());

        foreach ($failure->failedChecks as $check) {
            $this->components->bulletList([
                (string) __('capell-core::backup.restore_failed_check', ['label' => $check['label'], 'id' => $check['id'], 'message' => $check['message']]),
                ...($check['remediation'] !== null ? [(string) __('capell-core::backup.restore_failed_check_remedy', ['remedy' => $check['remediation']])] : []),
            ]);
        }

        $this->components->warn((string) __('capell-core::backup.restore_retained_targets'));
        $this->components->twoColumnDetail((string) __('capell-core::backup.restore_retained_database'), $failure->database);

        if ($failure->mediaDisk !== null) {
            $this->components->twoColumnDetail((string) __('capell-core::backup.restore_retained_media'), (string) __('capell-core::backup.restore_retained_media_value', [
                'restored' => $failure->mediaFilesRestored,
                'expected' => $failure->mediaFilesExpected,
                'disk' => $failure->mediaDisk,
                'prefix' => (string) $failure->mediaPrefix,
            ]));
        }

        $this->components->info((string) __('capell-core::backup.restore_retry'));
    }
}
