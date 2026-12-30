<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\CreateAdditionalInstallUsersAction;
use Capell\Core\Actions\Install\PublishVendorMigrationsAction;
use Capell\Core\Data\NewUserData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\Patches\EmbeddedPanelPluginPatch;
use Capell\Core\Support\Patching\PatchStatus;
use Capell\Core\Tests\Support\Install\HostUsersTable;
use Capell\Core\Tests\Support\Install\RecordingInstallProgressReporter;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\OwnedApplicationPaths;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * `capell:install --panel=<id>` refuses anything that would reach past the host's panel provider and .env:
 * an unknown panel or account, a theme, demo or --force, a provider it cannot patch safely, and a
 * database that already holds a standalone install. A refusal changes no host file.
 */
function embeddedHostProvider(string $class = 'BackofficePanelProvider', string $id = 'backoffice', string $plugin = ''): string
{
    $path = app_path('Providers/Filament/' . $class . '.php');
    File::ensureDirectoryExists(dirname($path));
    $import = $plugin === '' ? '' : "use Capell\\Admin\\Filament\\Plugin\\CapellAdminPlugin;\n";
    File::put($path, <<<PHP
<?php

declare(strict_types=1);

namespace App\\Providers\\Filament;

{$import}use Filament\\Panel;
use Filament\\PanelProvider;

class {$class} extends PanelProvider
{
    public function panel(Panel \$panel): Panel
    {
        return \$panel
            ->id('{$id}')
            ->path('{$id}'){$plugin};
    }
}
PHP);

    return $path;
}

/** @param array<string, mixed> $options */
function runEmbeddedInstall(array $options): array
{
    $output = new BufferedOutput;
    $exit = Artisan::call('capell:install', [...$options, '--no-interaction' => true], $output);

    return [$exit, $output->fetch()];
}

beforeEach(function (): void {
    $this->workspace = new OwnedApplicationPaths(app());
    File::put(base_path('.env'), "APP_NAME=Acme\n");
    InstallRunState::completeInitialInstallation();
    InstallRunState::clearStoppedStep();
    Site::query()->delete();
    User::factory()->createOne(['email' => 'owner@acme.test']);
});

afterEach(function (): void {
    $this->workspace->restore();
    InstallRunState::clearStoppedStep();
    config(['capell.install.mode' => 'standalone']);
});

it('refuses an option the embedded install leaves to the host and changes no file', function (array $options, ?string $option): void {
    $provider = embeddedHostProvider();
    $before = File::get($provider);

    [$exit, $output] = runEmbeddedInstall(['--panel' => 'backoffice', '--admin-email' => 'owner@acme.test', ...$options]);

    $message = $option === null
        ? __('capell-core::install.embedded.force_refused')
        : __('capell-core::install.embedded.option_refused', ['option' => $option]);

    expect($exit)->toBe(1)
        ->and($output)->toContain((string) $message)
        ->and(File::get($provider))->toBe($before)
        ->and(File::get(base_path('.env')))->toBe("APP_NAME=Acme\n");
})->with([
    'force' => [['--force' => true], null],
    'demo' => [['--demo' => true], '--demo'],
    'theme' => [['--theme' => 'aurora'], '--theme'],
    'packages' => [['--packages' => 'capell-app/core,capell-app/frontend'], '--packages'],
]);

it('refuses a panel it cannot find, naming the panels it can', function (): void {
    embeddedHostProvider();

    [$exit, $output] = runEmbeddedInstall(['--panel' => 'shop', '--admin-email' => 'owner@acme.test']);

    expect($exit)->toBe(1)
        ->and($output)->toContain((string) __('capell-core::install.embedded.panel_unknown', ['panel' => 'shop', 'panels' => 'backoffice']))
        ->and(File::get(base_path('.env')))->toBe("APP_NAME=Acme\n");
});

it('refuses a panel ID two providers share rather than picking one', function (): void {
    $first = embeddedHostProvider('BackofficePanelProvider');
    $second = embeddedHostProvider('StaffPanelProvider');

    [$exit] = runEmbeddedInstall(['--panel' => 'backoffice', '--admin-email' => 'owner@acme.test']);

    expect($exit)->toBe(1)
        ->and(File::get($first))->not->toContain('CapellAdminPlugin')
        ->and(File::get($second))->not->toContain('CapellAdminPlugin');
});

it('refuses without an existing account to give the Administrator role', function (array $options, string $message): void {
    $provider = embeddedHostProvider();
    $before = File::get($provider);

    [$exit, $output] = runEmbeddedInstall(['--panel' => 'backoffice', ...$options]);

    expect($exit)->toBe(1)
        ->and($output)->toContain((string) __($message, ['email' => 'nobody@acme.test']))
        ->and(File::get($provider))->toBe($before)
        ->and(User::query()->where('email', 'nobody@acme.test')->exists())->toBeFalse();
})->with([
    'missing' => [[], 'capell-core::install.embedded.admin_email_required'],
    'unknown' => [['--admin-email' => 'nobody@acme.test'], 'capell-core::install.embedded.admin_email_unknown'],
]);

it('refuses where the accounts of the host have UUID keys, also when only the plan is asked for', function (array $options): void {
    $provider = embeddedHostProvider();
    $before = File::get($provider);

    [$exit, $output] = HostUsersTable::keyedBy(
        static fn (Blueprint $table): mixed => $table->uuid('id')->primary(),
        static fn (): array => runEmbeddedInstall(['--panel' => 'backoffice', '--admin-email' => 'owner@acme.test', ...$options]),
    );

    expect($exit)->toBe(1)
        ->and($output)->toContain((string) __('capell-core::install.user_key.not_a_number'))
        ->and(File::get($provider))->toBe($before)
        ->and(File::get(base_path('.env')))->toBe("APP_NAME=Acme\n");
})->with([
    'install' => [[]],
    'plan' => [['--plan' => true]],
]);

it('refuses a provider that already adds the standalone plugin', function (): void {
    $provider = embeddedHostProvider(plugin: "\n            ->plugin(CapellAdminPlugin::make())");
    $before = File::get($provider);

    [$exit, $output] = runEmbeddedInstall(['--panel' => 'backoffice', '--admin-email' => 'owner@acme.test']);

    expect($exit)->toBe(1)
        ->and($output)->toContain((string) __('capell-core::install.embedded.patch_customised'))
        ->and(File::get($provider))->toBe($before)
        ->and(File::get(base_path('.env')))->toBe("APP_NAME=Acme\n");
});

it('refuses to turn a standalone install into an embedded one', function (): void {
    $provider = embeddedHostProvider();
    Site::factory()->default()->createOne();

    [$exit, $output] = runEmbeddedInstall(['--panel' => 'backoffice', '--admin-email' => 'owner@acme.test']);

    expect($exit)->toBe(1)
        ->and($output)->toContain((string) __('capell-core::install.embedded.standalone_installed', ['panel' => 'backoffice']))
        ->and(File::get($provider))->not->toContain('CapellAdminPlugin');
});

it('refuses while the configuration is cached, before it writes the mode or the plugin line', function (): void {
    $provider = embeddedHostProvider();
    $before = File::get($provider);
    // Only ever the owned copy's cache: a cached config in the shared skeleton would reach other tests.
    expect(app()->getCachedConfigPath())->toStartWith($this->workspace->root);
    File::ensureDirectoryExists(dirname(app()->getCachedConfigPath()));
    File::put(app()->getCachedConfigPath(), "<?php\n\nreturn [];\n");

    try {
        [$exit, $output] = runEmbeddedInstall(['--panel' => 'backoffice', '--admin-email' => 'owner@acme.test']);
    } finally {
        File::delete(app()->getCachedConfigPath());
    }

    expect($exit)->toBe(1)
        ->and($output)->toContain((string) __('capell-core::install.embedded.config_cached'))
        ->and(File::get($provider))->toBe($before)
        ->and(File::get(base_path('.env')))->toBe("APP_NAME=Acme\n");
});

it('prints the files and tables an embedded install would change, and changes nothing', function (): void {
    $provider = embeddedHostProvider();
    $before = File::get($provider);

    [$exit, $output] = runEmbeddedInstall(['--panel' => 'backoffice', '--admin-email' => 'owner@acme.test', '--plan' => true]);

    expect($exit)->toBe(0)
        ->and($output)->toContain((string) __('capell-core::install.embedded.plan.provider', ['path' => 'app/Providers/Filament/BackofficePanelProvider.php']))
        ->toContain((string) __('capell-core::install.embedded.plan.env'))
        ->toContain('- pages')
        // Named by a variable and by a constant of the migration.
        ->toContain('- capell_role_assignments')
        ->toContain('- capell_admin_report_findings')
        ->toContain((string) __('capell-core::install.embedded.plan.unchanged_list'))
        // Named under "Not changed", so not among the tables it creates.
        ->not->toContain('- roles')
        ->not->toContain('- model_has_roles')
        ->and(File::get($provider))->toBe($before)
        ->and(File::get(base_path('.env')))->toBe("APP_NAME=Acme\n");
});

it('plans the public pages as well when Composer brought Frontend', function (): void {
    embeddedHostProvider();
    $options = ['--panel' => 'backoffice', '--admin-email' => 'owner@acme.test', '--plan' => true];
    $line = (string) __('capell-core::install.embedded.plan.frontend_files');

    CapellCore::clearPackages();
    expect(runEmbeddedInstall($options)[1])->not->toContain($line);

    CapellCore::registerPackage('capell-app/frontend');
    expect(runEmbeddedInstall($options)[1])->toContain($line);
});

it('adds the embedded plugin to the panel once and then reports it as applied', function (): void {
    $provider = embeddedHostProvider();
    $patch = new EmbeddedPanelPluginPatch($provider);

    expect($patch->probe())->toBe(PatchStatus::Applicable);

    $patch->apply();
    $patched = File::get($provider);

    expect($patched)->toContain('use Capell\Admin\Filament\Plugin\CapellAdminPlugin;')
        ->toContain("->path('backoffice')\n            ->plugin(CapellAdminPlugin::make()->embedded());")
        ->and($patch->probe())->toBe(PatchStatus::AlreadyApplied);
});

it('refuses starter accounts in an embedded install, leaving the host users table alone', function (): void {
    config(['capell.install.mode' => 'embedded']);
    $reporter = new RecordingInstallProgressReporter;

    CreateAdditionalInstallUsersAction::run([new NewUserData('Starter', 'starter@acme.test', 'starter-password')], $reporter);

    expect(User::query()->where('email', 'starter@acme.test')->exists())->toBeFalse()
        ->and(implode("\n", $reporter->lines))->toContain('1 starter account');
});

it('leaves a migration the host published where it is in an embedded install', function (): void {
    config(['capell.install.mode' => 'embedded']);
    $hostMigration = database_path('migrations/2024_01_01_000000_create_tag_tables.php');
    File::ensureDirectoryExists(dirname($hostMigration));
    File::put($hostMigration, "<?php\n\nreturn new class extends Illuminate\\Database\\Migrations\\Migration {\n    public function up(): void {}\n};\n");

    PublishVendorMigrationsAction::run(new RecordingInstallProgressReporter);

    expect(File::exists($hostMigration))->toBeTrue()
        ->and(glob(database_path('migrations/*create_permission_tables.php')) ?: [])->toBe([])
        ->and(File::exists(database_path('migrations/2026_05_10_190827_create_tag_tables.php')))->toBeFalse();
});
