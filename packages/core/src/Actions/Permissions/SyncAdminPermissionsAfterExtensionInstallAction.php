<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Permissions;

use Capell\Core\Contracts\AdminPermissionSynchronizer;
use Capell\Core\Data\Permissions\AddedExtensionsData;
use Capell\Core\Data\Permissions\ExtensionPermissionSyncData;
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
 * added extensions declare for them, the first time each is installed only. No other role gains anything, and no other
 * extension gives anything out.
 *
 * It always runs in a fresh process: a panel this process already booted does not pick up the resources of a provider
 * enabled after it, so an in-process sync would miss exactly the screens the extension adds.
 *
 * A sync that fails is reported and answered with false rather than thrown: the extension itself installed, and a
 * missing permission is worth telling the operator about but never worth undoing a good install for.
 *
 * @method static ExtensionPermissionSyncData run(AddedExtensionsData $added, ?callable $onLine = null)
 */
class SyncAdminPermissionsAfterExtensionInstallAction
{
    use AsFake;
    use AsObject;

    public const string RECOVERY_COMMAND = 'php artisan capell:admin-sync-permissions --mode=extension';

    /** The command that finishes this sync by hand after it failed. */
    public static function recoveryCommand(AddedExtensionsData $added): string
    {
        return implode(' ', [self::RECOVERY_COMMAND, ...$added->toOptions()]);
    }

    /**
     * @param  (callable(string): void)|null  $onLine
     * @return ExtensionPermissionSyncData not synced when the sync failed; the failure has been reported
     */
    public function handle(AddedExtensionsData $added, ?callable $onLine = null): ExtensionPermissionSyncData
    {
        if (! app()->bound(AdminPermissionSynchronizer::class) || InstallMode::isEmbedded()) {
            return new ExtensionPermissionSyncData(synced: true);
        }

        $access = [];

        try {
            $exitCode = resolve(ArtisanSubprocessRunner::class)->run(
                ['capell:admin-sync-permissions', '--mode=extension', ...$added->toOptions(), '--json', '--no-interaction'],
                static function (string $line) use (&$access, $onLine): void {
                    $gained = self::access($line);

                    if ($gained !== null) {
                        $access = $gained;
                    } elseif ($onLine !== null) {
                        $onLine($line);
                    }
                },
            );
        } catch (Throwable $throwable) {
            report($throwable);

            return new ExtensionPermissionSyncData(synced: false);
        }

        if ($exitCode !== 0) {
            report(new RuntimeException(sprintf('Admin permission sync after an extension install exited with %d.', $exitCode)));

            return new ExtensionPermissionSyncData(synced: false);
        }

        return new ExtensionPermissionSyncData(synced: true, access: $access);
    }

    /** @return array<string, list<string>>|null the roles named in the command's JSON line, or null for any other line */
    private static function access(string $line): ?array
    {
        if (! str_starts_with($line, '{"access":')) {
            return null;
        }

        $decoded = json_decode($line, true);
        $access = [];

        foreach (is_array($decoded) && is_array($decoded['access'] ?? null) ? $decoded['access'] : [] as $package => $roles) {
            $access[(string) $package] = array_values(array_filter((array) $roles, is_string(...)));
        }

        return $access;
    }
}
