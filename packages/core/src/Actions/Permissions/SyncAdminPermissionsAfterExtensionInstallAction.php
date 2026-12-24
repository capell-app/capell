<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Permissions;

use Capell\Core\Contracts\AdminPermissionSynchronizer;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Process\ArtisanSubprocessRunner;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

/**
 * After an extension is installed, creates the permission records for its admin resources, pages and widgets and
 * grants them to the super admin. Without it, a super admin without a Gate bypass is refused every screen the
 * extension adds until someone runs capell:admin-sync-permissions. Author, Editor and Administrator receive what the
 * extension declares for them, the first time it is installed only. No other role gains anything.
 *
 * It always runs in a fresh process: a panel this process already booted does not pick up the resources of a provider
 * enabled after it, so an in-process sync would miss exactly the screens the extension adds.
 *
 * A sync that fails is reported and answered with false rather than thrown: the extension itself installed, and a
 * missing permission is worth telling the operator about but never worth undoing a good install for.
 *
 * @method static bool run(?callable $onLine = null)
 */
class SyncAdminPermissionsAfterExtensionInstallAction
{
    use AsFake;
    use AsObject;

    public const string RECOVERY_COMMAND = 'php artisan capell:admin-sync-permissions --mode=extension';

    /**
     * @param  (callable(string): void)|null  $onLine
     * @return bool false when the sync failed; the failure has been reported
     */
    public function handle(?callable $onLine = null): bool
    {
        if (! app()->bound(AdminPermissionSynchronizer::class) || InstallMode::isEmbedded()) {
            return true;
        }

        try {
            $exitCode = resolve(ArtisanSubprocessRunner::class)->run(
                ['capell:admin-sync-permissions', '--mode=extension', '--no-interaction'],
                $onLine ?? static function (string $line): void {},
            );
        } catch (Throwable $throwable) {
            report($throwable);

            return false;
        }

        if ($exitCode !== 0) {
            report(new RuntimeException(sprintf('Admin permission sync after an extension install exited with %d.', $exitCode)));

            return false;
        }

        return true;
    }
}
