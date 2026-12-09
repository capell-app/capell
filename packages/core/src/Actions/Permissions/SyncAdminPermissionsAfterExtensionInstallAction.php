<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Permissions;

use Capell\Core\Contracts\AdminPermissionSynchronizer;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Process\ArtisanSubprocessRunner;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * After an extension is installed, creates the permission records for its admin resources, pages and widgets and
 * grants them to the super admin only. Without it, a super admin without a Gate bypass is refused every screen the
 * extension adds until someone runs capell:admin-sync-permissions. No other role gains anything.
 *
 * The extension's providers may not have registered their resources on a panel this process already booted, so the
 * sync reloads providers in-process when a panel is booted and otherwise runs in a fresh process, as install does.
 *
 * @method static void run(?callable $onLine = null)
 */
final class SyncAdminPermissionsAfterExtensionInstallAction
{
    use AsFake;
    use AsObject;

    /** @param  (callable(string): void)|null  $onLine */
    public function handle(?callable $onLine = null): void
    {
        if (! app()->bound(AdminPermissionSynchronizer::class) || InstallMode::isEmbedded()) {
            return;
        }

        $synchronizer = resolve(AdminPermissionSynchronizer::class);
        if ($synchronizer->hasBootedPanel()) {
            $synchronizer->syncForExtension();

            return;
        }

        $exitCode = resolve(ArtisanSubprocessRunner::class)->run(
            ['capell:admin-sync-permissions', '--mode=extension', '--no-interaction'],
            $onLine ?? static function (string $line): void {},
        );

        throw_if($exitCode !== 0, RuntimeException::class, 'The extension is installed, but its admin permissions could not be created. Run php artisan capell:admin-sync-permissions --mode=extension.');
    }
}
