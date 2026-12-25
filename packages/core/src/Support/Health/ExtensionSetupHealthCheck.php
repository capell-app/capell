<?php

declare(strict_types=1);

namespace Capell\Core\Support\Health;

use Capell\Core\Actions\Extensions\InstallAndSetUpExtensionAction;
use Capell\Core\Contracts\Health\HealthCheck;
use Capell\Core\Data\Health\HealthCheckResultData;
use Capell\Core\Enums\Health\HealthSeverity;
use Capell\Core\Enums\Health\HealthStatus;
use Capell\Core\Support\Extensions\ExtensionLifecycleRepository;
use Override;

/** Names every active extension whose setup did not finish, so that something it needs can be missing. */
final readonly class ExtensionSetupHealthCheck implements HealthCheck
{
    public function __construct(private ExtensionLifecycleRepository $lifecycle) {}

    #[Override]
    public function id(): string
    {
        return 'core.extension-setup';
    }

    #[Override]
    public function category(): string
    {
        return 'operations';
    }

    #[Override]
    public function timeoutSeconds(): int
    {
        return 10;
    }

    #[Override]
    public function run(): HealthCheckResultData
    {
        $extensions = $this->lifecycle->enabledWithSetupPending();
        $healthy = $extensions === [];

        return new HealthCheckResultData(
            id: $this->id(),
            category: $this->category(),
            status: $healthy ? HealthStatus::Healthy : HealthStatus::Warning,
            severity: $healthy ? HealthSeverity::Info : HealthSeverity::Warning,
            summary: $healthy
                ? (string) __('capell-core::extensions.setup.healthy')
                : (string) __('capell-core::extensions.setup.unfinished', ['extensions' => implode(', ', $extensions)]),
            remediation: $healthy ? null : (string) __('capell-core::extensions.setup.remediation', [
                'commands' => implode(' && ', array_map(InstallAndSetUpExtensionAction::command(...), $extensions)),
            ]),
            metrics: ['extensions' => count($extensions)],
        );
    }
}
