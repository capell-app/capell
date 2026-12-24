<?php

declare(strict_types=1);

namespace Capell\Admin\Console\Commands;

use Capell\Admin\Actions\Extensions\DescribeExtensionAccessAction;
use Capell\Admin\Actions\SyncAddedExtensionPermissionsAction;
use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Support\AdminRuntimeActivator;
use Capell\Core\Data\Permissions\AddedExtensionsData;
use Capell\Core\Support\Json\JsonCodec;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SyncPermissionsCommand extends Command
{
    protected $description = 'Sync Capell admin permissions against the registered Filament panel resources, pages and widgets';

    protected $hidden = true;

    protected $signature = 'capell:admin-sync-permissions
        {--mode=install : Permission sync mode (install, upgrade, or extension: records, the super admin grant and what the added extensions declare for the default roles)}
        {--added=* : With --mode=extension, an extension just added and the Unix time its install began, as package:time. Only these give the default roles anything}
        {--json : With --mode=extension, also print who gained access as one line of JSON}';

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

        if ($modes[$requested] === PermissionSyncMode::Extension) {
            return $this->syncAddedExtensions();
        }

        $gained = SyncCapellPermissionsAction::run($modes[$requested]);

        if (is_array($gained) && $gained !== []) {
            $this->line(__('capell-admin::message.administrator_permissions_gained', ['permissions' => implode(', ', $gained)]));
        }

        $this->info('Capell admin permissions synced.');

        return static::SUCCESS;
    }

    private function syncAddedExtensions(): int
    {
        try {
            $added = AddedExtensionsData::fromOptions(array_values(array_filter((array) $this->option('added'), is_string(...))));
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->error($invalidArgumentException->getMessage());

            return static::FAILURE;
        }

        $access = SyncAddedExtensionPermissionsAction::run($added);
        $sentence = DescribeExtensionAccessAction::run($access);

        if ($sentence !== null) {
            $this->line($sentence);
        }

        if ($this->option('json')) {
            $this->line(JsonCodec::encode(['access' => (object) $access]));
        }

        $this->info('Capell admin permissions synced.');

        return static::SUCCESS;
    }
}
