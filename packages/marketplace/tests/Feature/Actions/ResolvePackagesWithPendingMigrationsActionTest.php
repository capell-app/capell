<?php

declare(strict_types=1);

use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Facades\CapellCore;
use Capell\Marketplace\Actions\ResolvePackagesWithPendingMigrationsAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

it('does not call a package pending for migrations an embedded install never runs', function (InstallMode $mode, bool $pending): void {
    config(['capell.install.mode' => $mode->value]);
    $path = sys_get_temp_dir() . '/capell-pending-package-' . bin2hex(random_bytes(8));
    $migration = '2026_12_10_000030_move_standalone_roles_to_the_three_default_roles';
    File::ensureDirectoryExists($path . '/database/migrations');
    File::put($path . '/database/migrations/' . $migration . '.php', '<?php');
    DB::table('migrations')->where('migration', $migration)->delete();
    CapellCore::forcePackageInstalled('vendor/host-permissions');
    CapellCore::registerPackage('vendor/host-permissions', path: $path);

    try {
        expect(in_array('vendor/host-permissions', ResolvePackagesWithPendingMigrationsAction::run(), true))->toBe($pending);
    } finally {
        File::deleteDirectory($path);
    }
})->with([
    'embedded' => [InstallMode::Embedded, false],
    'standalone' => [InstallMode::Standalone, true],
]);
