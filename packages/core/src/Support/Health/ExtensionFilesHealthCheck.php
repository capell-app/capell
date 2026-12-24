<?php

declare(strict_types=1);

namespace Capell\Core\Support\Health;

use Capell\Core\Actions\Extensions\PutExtensionFilesInPlaceAction;
use Capell\Core\Contracts\Health\HealthCheck;
use Capell\Core\Data\Health\HealthCheckResultData;
use Capell\Core\Enums\Health\HealthSeverity;
use Capell\Core\Enums\Health\HealthStatus;
use Capell\Core\Support\Extensions\ExtensionFileList;
use Capell\Core\Support\Process\ArtisanSubprocessRunner;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Throwable;

/** Names every active extension with a public file that is missing or older than the package. */
final readonly class ExtensionFilesHealthCheck implements HealthCheck
{
    public function __construct(private Application $application) {}

    #[Override]
    public function id(): string
    {
        return 'core.extension-files';
    }

    #[Override]
    public function category(): string
    {
        return 'operations';
    }

    #[Override]
    public function timeoutSeconds(): int
    {
        return 20;
    }

    #[Override]
    public function run(): HealthCheckResultData
    {
        $list = $this->application->make(ExtensionFileList::class);

        if ($list->activeExtensions() === []) {
            return $this->result([]);
        }

        $files = $list->noted();

        if ($files === null) {
            $this->noteInFreshProcess();
            $files = $list->noted();
        }

        return $this->result($files === null ? null : $list->outOfDate($files));
    }

    /** Only the console knows what a provider publishes. One run is enough until an extension or a version changes. */
    private function noteInFreshProcess(): void
    {
        try {
            $this->application->make(ArtisanSubprocessRunner::class)->run(
                ['capell:extension-files', '--list', '--no-interaction'],
                static function (): void {},
                (float) $this->timeoutSeconds(),
            );
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    /** @param list<string>|null $extensions null when it could not be found out */
    private function result(?array $extensions): HealthCheckResultData
    {
        $healthy = $extensions === [];

        return new HealthCheckResultData(
            id: $this->id(),
            category: $this->category(),
            status: $healthy ? HealthStatus::Healthy : HealthStatus::Warning,
            severity: $healthy ? HealthSeverity::Info : HealthSeverity::Warning,
            summary: match (true) {
                $healthy => (string) __('capell-core::extensions.files.healthy'),
                $extensions === null => (string) __('capell-core::extensions.files.unknown'),
                default => (string) __('capell-core::extensions.files.out_of_date', ['extensions' => implode(', ', $extensions)]),
            },
            remediation: $healthy ? null : (string) __('capell-core::extensions.files.remediation', ['command' => PutExtensionFilesInPlaceAction::COMMAND]),
            metrics: ['extensions' => $extensions === null ? null : count($extensions)],
        );
    }
}
