<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

it('offers capell:upgrade as the only upgrade command', function (): void {
    expect(Artisan::all())->toHaveKey('capell:upgrade')
        ->not->toHaveKey('capell:admin-upgrade');
});

it('refreshes admin permissions and Filament caches on every capell:upgrade', function (): void {
    Permission::findOrCreate('custom.client.permission');
    Role::findOrCreate('administrator')->givePermissionTo('custom.client.permission');

    $commands = recordAdminRefreshCommands();

    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])->assertSuccessful();

    $adminRole = Role::findByName('administrator');

    expect($commands->getArrayCopy())->toBe([
        'shield:generate',
        'filament:clear-cached-components',
        'filament:cache-components',
        'filament:assets',
    ])
        ->and(Permission::query()->pluck('name')->all())->toContain(
            CapellPermission::ManageSitePermissions->name(),
            CapellPermission::ManagePageRestrictions->name(),
            CapellPermission::ExportSite->name(),
        )
        ->and($adminRole->hasPermissionTo('custom.client.permission', 'web'))->toBeTrue()
        ->and($adminRole->hasPermissionTo(CapellPermission::ManageSitePermissions->name(), 'web'))->toBeTrue()
        ->and($adminRole->hasPermissionTo(CapellPermission::ExportSite->name(), 'web'))->toBeFalse();

    // The refresh is not a one-off upgrade step: a later upgrade restores a permission removed since.
    Permission::findByName(CapellPermission::ManageSitePermissions->name())->delete();
    $commands->exchangeArray([]);

    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])->assertSuccessful();

    expect($commands->getArrayCopy())->toHaveCount(4)
        ->and(Role::findByName('administrator')->hasPermissionTo(CapellPermission::ManageSitePermissions->name(), 'web'))->toBeTrue();
});

it('fails capell:upgrade at the first admin refresh command that fails', function (): void {
    Artisan::registerCommand(new class extends Command
    {
        protected $signature = 'filament:cache-components';

        public function handle(): int
        {
            $this->error('Component cache is not writable.');

            return 7;
        }
    });

    $commands = recordAdminRefreshCommands(['shield:generate', 'filament:clear-cached-components', 'filament:assets']);

    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])
        ->expectsOutputToContain('Component cache is not writable.')
        ->expectsOutputToContain('One or more upgrade tasks failed.')
        ->assertExitCode(1);

    expect($commands->getArrayCopy())->toBe(['shield:generate', 'filament:clear-cached-components']);
});

/**
 * Stands in for the Shield and Filament commands the admin refresh calls, recording the order they ran in.
 *
 * @param  list<string>  $names
 * @return ArrayObject<int, string>
 */
function recordAdminRefreshCommands(array $names = ['shield:generate', 'filament:clear-cached-components', 'filament:cache-components', 'filament:assets']): ArrayObject
{
    /** @var ArrayObject<int, string> $calls */
    $calls = new ArrayObject;

    foreach ($names as $name) {
        Artisan::registerCommand(new class($name, $calls) extends Command
        {
            /** @param ArrayObject<int, string> $calls */
            public function __construct(string $name, private readonly ArrayObject $calls)
            {
                $this->signature = $name . ' {--all} {--ignore-existing-policies} {--exclude=*} {--option=} {--panel=}';

                parent::__construct();
            }

            public function handle(): int
            {
                $this->calls->append((string) $this->getName());

                return self::SUCCESS;
            }
        });
    }

    return $calls;
}
