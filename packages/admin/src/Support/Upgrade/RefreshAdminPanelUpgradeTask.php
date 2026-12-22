<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Upgrade;

use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Support\AdminRuntimeActivator;
use Capell\Core\Contracts\UpgradeTaskContract;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Enums\Install\InstallMode;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Override;
use RuntimeException;

/**
 * An upgrade can add resources, pages, widgets and permissions, so every upgrade regenerates the
 * Shield permissions, adds new Capell permissions to existing roles without removing custom ones,
 * and rebuilds Filament's cached components and published assets.
 */
final readonly class RefreshAdminPanelUpgradeTask implements UpgradeTaskContract
{
    public function __construct(private AdminRuntimeActivator $runtime) {}

    #[Override]
    public function label(): string
    {
        return __('capell-admin::message.upgrade_refresh_admin_panel');
    }

    #[Override]
    public function run(UpgradeContext $context): bool
    {
        $this->runtime->activate();

        // Never let Shield scaffold policy stubs into app/Policies on upgrade; see SetupCommand::setupAuthentication().
        config()->set('filament-shield.policies.generate', false);

        // An embedded install leaves the host's permission tables alone: Shield would write to them.
        if (! InstallMode::isEmbedded()) {
            $this->call('shield:generate', [
                '--all' => true,
                '--ignore-existing-policies' => true,
                '--exclude' => [],
                '--option' => 'permissions',
                '--panel' => Filament::getCurrentOrDefaultPanel()?->getId(),
            ]);
        }

        $gained = SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade);

        if (is_array($gained) && $gained !== []) {
            $context->addNote(__('capell-admin::message.administrator_permissions_gained', ['permissions' => implode(', ', $gained)]));
        }

        $this->call('filament:clear-cached-components');
        $this->call('filament:cache-components');
        $this->call('filament:assets');

        return true;
    }

    /** @param array<string, mixed> $arguments */
    private function call(string $command, array $arguments = []): void
    {
        $exitCode = Artisan::call($command, $arguments);

        throw_if($exitCode !== 0, RuntimeException::class, trim(Artisan::output()) . ' ' . __('capell-core::message.required_command_failed', [
            'command' => $command,
            'exit_code' => $exitCode,
        ]));
    }
}
