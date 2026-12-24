<?php

declare(strict_types=1);

namespace Capell\Admin\Console\Commands;

use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Support\AdminRuntimeActivator;
use Illuminate\Console\Command;

class SyncPermissionsCommand extends Command
{
    protected $description = 'Sync Capell admin permissions against the registered Filament panel resources, pages and widgets';

    protected $hidden = true;

    protected $signature = 'capell:admin-sync-permissions
        {--mode=install : Permission sync mode (install, upgrade, or extension: records, the super admin grant and what a new extension declares for the default roles)}';

    public function handle(): int
    {
        $requested = strtolower(trim((string) $this->option('mode')));
        $modes = [
            'install' => PermissionSyncMode::Install,
            'upgrade' => PermissionSyncMode::Upgrade,
            'extension' => PermissionSyncMode::Extension,
        ];

        // An unknown mode is refused rather than read as install: install also seeds the default roles, so a mistyped
        // extension sync would hand them more than the extension declares.
        if (! array_key_exists($requested, $modes)) {
            $this->error(sprintf('Unknown --mode "%s". Use one of: %s.', $requested, implode(', ', array_keys($modes))));

            return static::FAILURE;
        }

        resolve(AdminRuntimeActivator::class)->activate();

        $gained = SyncCapellPermissionsAction::run($modes[$requested]);

        if (is_array($gained) && $gained !== []) {
            $this->line(__('capell-admin::message.administrator_permissions_gained', ['permissions' => implode(', ', $gained)]));
        }

        $this->info('Capell admin permissions synced.');

        return static::SUCCESS;
    }
}
