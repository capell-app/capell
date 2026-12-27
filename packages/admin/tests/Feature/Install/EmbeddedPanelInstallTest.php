<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Install;

use Acme\HostPanel\HostPanelProvider;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Tests\AdminTestCase;
use Capell\Core\Actions\Install\ClearCachesAction;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\Site;
use Capell\Core\Support\Install\InstallPlan;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\InstallStepExecutor;
use Capell\Core\Support\Packages\PackageInstallRoot;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\OwnedApplicationPaths;
use Filament\Panel;
use Filament\PanelProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Iterator;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;

/**
 * `capell:install --panel=backoffice` against a host application that already runs its own Filament
 * panel, User model, Spatie roles and accounts. The real command, patches and install steps run; only
 * Composer, child artisan processes and the admin setup subprocess (which creates the first site) are
 * stood in for.
 */
final class EmbeddedPanelInstallTest extends AdminTestCase
{
    private const string HOST_USER_MODEL = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasRoles;

    protected $fillable = ['name', 'email', 'password'];
}
PHP;

    private const string HOST_PANEL_PROVIDER = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class EmbeddedInstallBackofficePanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('backoffice')
            ->path('backoffice')
            ->login()
            ->brandName('Acme Back Office')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([Authenticate::class]);
    }
}
PHP;

    private const string HOST_ROUTES = <<<'PHP'
<?php

use Illuminate\Support\Facades\Route;

Route::get('/', fn () => 'Acme home');
PHP;

    private OwnedApplicationPaths $paths;

    protected function setUp(): void
    {
        parent::setUp();
        $this->paths = new OwnedApplicationPaths($this->app);
        File::ensureDirectoryExists(app_path('Models'));
        File::ensureDirectoryExists(app_path('Providers/Filament'));
        File::ensureDirectoryExists(base_path('routes'));
        File::put(app_path('Models/User.php'), self::HOST_USER_MODEL);
        File::put(app_path('Providers/Filament/EmbeddedInstallBackofficePanelProvider.php'), self::HOST_PANEL_PROVIDER);
        File::put(base_path('routes/web.php'), self::HOST_ROUTES);
        File::put(base_path('.env'), "APP_NAME=Acme\n");
        Route::get('/', fn (): string => 'Acme home');
        Site::query()->delete();
        // The host's activity log table already has the event and batch columns (the fixture creates them), as a
        // host that ran Activity Log's follow-up migrations does. Recording them keeps their named migration
        // classes out of this process, where another install test publishing them again would redeclare them.
        foreach (['add_event_column_to_activity_log_table', 'add_batch_uuid_column_to_activity_log_table'] as $migration) {
            DB::table('migrations')->insert(['migration' => '2025_08_02_100001_' . $migration, 'batch' => 1]);
        }

        InstallRunState::completeInitialInstallation();
        InstallRunState::clearStoppedStep();
        ClearCachesAction::mock()->shouldReceive('handle');
        // Composer and child artisan processes (doctor summary) succeed without running.
        $this->app->instance(ProcessFactoryInterface::class, new class implements ProcessFactoryInterface
        {
            public function make(array|string $command, ?string $cwd = null, ?array $environment = null): Process
            {
                return new Process([PHP_BINARY, '--version']);
            }
        });
        $this->bindExecutor();
    }

    protected function tearDown(): void
    {
        $this->paths->restore();
        InstallRunState::completeInitialInstallation();
        InstallRunState::clearStoppedStep();
        ClearCachesAction::clearFake();
        parent::tearDown();
    }

    /** @return Iterator<string, array{bool}> */
    public static function leftoverCopies(): Iterator
    {
        yield 'no copies in the host folder' => [false];
        yield 'copies left by a stopped upgrade' => [true];
    }

    public function test_it_adds_capell_to_the_host_panel_and_leaves_the_host_application_alone(): void
    {
        $panelRole = Role::findOrCreate('panel_user', 'web');
        Role::findOrCreate('editor', 'web');
        $admin = User::factory()->createOne(['email' => 'owner@acme.test']);
        $member = User::factory()->createOne(['email' => 'member@acme.test']);
        $admin->assignRole($panelRole);
        $member->assignRole($panelRole);

        $userFile = File::get(app_path('Models/User.php'));
        $routes = File::get(base_path('routes/web.php'));
        $hostTables = $this->hostTables();
        $hostUsers = $this->hostUsers();

        [$exit, $output] = $this->install();

        $this->assertSame(0, $exit, $output);
        // This process started before the provider had the plugin line, so the install names the panel itself.
        $this->assertSame('backoffice', config('capell-admin.panel.id'));
        $this->assertMatchesRegularExpression('~Sign in +http://\S+/backoffice\b~', $output);
        $provider = File::get(app_path('Providers/Filament/EmbeddedInstallBackofficePanelProvider.php'));
        $this->assertStringContainsString('use Capell\Admin\Filament\Plugin\CapellAdminPlugin;', $provider);
        $this->assertSame(1, substr_count($provider, '->plugin(CapellAdminPlugin::make()->embedded())'));
        $this->assertStringContainsString('CAPELL_PANEL_MODE=embedded', File::get(base_path('.env')));
        // A new install follows the host's own rules for people and roles, and says what that means without any.
        $this->assertStringContainsString("\nCAPELL_REFUSE_ACCOUNTS_WITHOUT_POLICY=false\n", File::get(base_path('.env')));
        $this->assertStringContainsString((string) __('capell-core::install.embedded.accounts_open'), $output);
        $this->assertStringContainsString(
            "@source '../../../../" . PackageInstallRoot::relativeToApplication('capell-app/admin', 'resources/views') . "/**/*.blade.php';",
            $output,
        );

        // Capell is registered on the host's panel by the line the installer wrote.
        require_once app_path('Providers/Filament/EmbeddedInstallBackofficePanelProvider.php');
        $providerClass = 'App\\Providers\\Filament\\EmbeddedInstallBackofficePanelProvider';
        $hostProvider = $this->app->make($providerClass, ['app' => $this->app]);
        $this->assertInstanceOf(PanelProvider::class, $hostProvider);
        $panel = $hostProvider->panel(Panel::make());
        $this->assertTrue($panel->hasPlugin('capell-admin'));

        // The host's User model, home page, permission tables and accounts are as they were.
        $this->assertSame($userFile, File::get(app_path('Models/User.php')));
        $this->assertSame($routes, File::get(base_path('routes/web.php')));
        $this->get('/')->assertOk()->assertSee('Acme home');
        $this->assertEquals($hostTables, $this->hostTables());
        $this->assertEquals($hostUsers, $this->hostUsers());
        $this->assertSame([], glob(database_path('migrations/*create_permission_tables.php')) ?: []);
        $this->assertSame([], glob(database_path('migrations/*_column_to_activity_log_table.php')) ?: []);

        // Capell's screens answer to Capell's role store: the named account is let in, other host accounts are not.
        $this->actingAs($member)->get(PageResource::getUrl('index', panel: 'backoffice'))->assertForbidden();
        $this->actingAs($admin->refresh())->get(PageResource::getUrl('index', panel: 'backoffice'))->assertOk();

        // A second run changes nothing. An install from an earlier release has no such line, and is not given one.
        File::put(base_path('.env'), "APP_NAME=Acme\nCAPELL_PANEL_MODE=embedded\n");
        [$secondExit, $secondOutput] = $this->install();

        $this->assertStringNotContainsString('CAPELL_REFUSE_ACCOUNTS_WITHOUT_POLICY', File::get(base_path('.env')));

        $this->assertSame(0, $secondExit, $secondOutput);
        $this->assertStringContainsString((string) __('capell-core::install.embedded.already_installed', ['panel' => 'backoffice']), $secondOutput);
        $this->assertSame($provider, File::get(app_path('Providers/Filament/EmbeddedInstallBackofficePanelProvider.php')));
        $this->assertEquals($hostTables, $this->hostTables());
    }

    #[DataProvider('leftoverCopies')]
    public function test_it_never_publishes_or_runs_the_migrations_that_change_host_permissions(bool $leftover): void
    {
        $admin = User::factory()->createOne(['email' => 'owner@acme.test']);
        $role = Role::findOrCreate('host_editor', 'web');
        $role->givePermissionTo(Permission::findOrCreate(ResourceEnum::Page->permission('update'), 'web'));

        $admin->assignRole($role);

        // A new host has no record of these; the test database was built with all of them recorded.
        $names = InstallMode::HOST_PERMISSION_MIGRATIONS;
        DB::table('migrations')->whereIn('migration', $names)->delete();
        $copies = [];
        if ($leftover) {
            File::ensureDirectoryExists(database_path('migrations'));
            foreach ($names as $name) {
                $source = dirname(__DIR__, 3) . '/database/migrations/' . $name . '.php';
                if (File::exists($source)) {
                    File::copy($source, database_path('migrations/' . $name . '.php'));
                    $copies[] = $name;
                }
            }

            $this->assertCount(5, $copies);
        }

        $hostTables = $this->hostTables();

        [$exit, $output] = $this->install();

        $this->assertSame(0, $exit, $output);
        $this->assertEquals($hostTables, $this->hostTables());
        $this->assertSame([], DB::table('migrations')->whereIn('migration', $names)->pluck('migration')->all());
        // Capell adds no copy, and never deletes one that is in the host's folder.
        $this->assertSame($copies, array_values(array_filter($names, static fn (string $name): bool => File::exists(database_path('migrations/' . $name . '.php')))));
    }

    public function test_a_host_that_already_chose_to_keep_its_account_screens_closed_keeps_that_choice(): void
    {
        User::factory()->createOne(['email' => 'owner@acme.test']);
        File::put(base_path('.env'), "APP_NAME=Acme\nCAPELL_REFUSE_ACCOUNTS_WITHOUT_POLICY=true\n");

        [$exit, $output] = $this->install();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString("\nCAPELL_REFUSE_ACCOUNTS_WITHOUT_POLICY=true\n", File::get(base_path('.env')));
        $this->assertStringContainsString((string) __('capell-core::install.embedded.accounts_closed'), $output);
    }

    public function test_an_install_that_stopped_before_its_site_existed_can_be_run_again(): void
    {
        User::factory()->createOne(['email' => 'owner@acme.test']);
        // A new host never records these; the test database was built with all of them recorded.
        DB::table('migrations')->whereIn('migration', InstallMode::HOST_TABLE_MIGRATIONS)->delete();
        $this->bindExecutor(stopBeforeSite: true);

        [$stopped, $stoppedOutput] = $this->install();

        $this->assertNotSame(0, $stopped, $stoppedOutput);
        $this->assertSame(0, Site::query()->count());
        $this->assertTrue(Schema::hasTable('page_role_restrictions'));

        $this->bindExecutor();
        [$exit, $output] = $this->install();

        $this->assertSame(0, $exit, $output);
        $this->assertSame(1, Site::query()->count());
    }

    public function test_a_host_table_with_one_of_capells_names_is_still_refused(): void
    {
        User::factory()->createOne(['email' => 'owner@acme.test']);
        // Nothing records Capell making the table, so it is the host's.
        DB::table('migrations')->whereIn('migration', [...InstallMode::HOST_TABLE_MIGRATIONS, InstallMode::EMBEDDED_TABLES_MIGRATION])->delete();

        [$exit, $output] = $this->install();

        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString((string) __('capell-core::install.tables.choice_required', ['tables' => 'page_role_restrictions']), $output);
        $this->assertSame(0, Site::query()->count());
    }

    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return array_values(array_map(
            static fn (string $provider): string => $provider === AdminPanelProvider::class ? HostPanelProvider::class : $provider,
            parent::getPackageProviders($app),
        ));
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        HostPanelProvider::$embedded = true;
        $app->make(Repository::class)->set('capell.install.mode', 'embedded');

        parent::getEnvironmentSetUp($app);
    }

    /** @return array{0: int, 1: string} */
    private function install(): array
    {
        $output = new BufferedOutput;
        $exit = Artisan::call('capell:install', [
            '--panel' => 'backoffice',
            '--admin-email' => 'owner@acme.test',
            '--no-interaction' => true,
        ], $output);

        return [$exit, $output->fetch()];
    }

    /**
     * The real executor runs every step except the admin setup subprocess, whose job here (creating the
     * first site) is done in place, and the database seeder, which the host application owns.
     */
    private function bindExecutor(bool $stopBeforeSite = false): void
    {
        $real = new InstallStepExecutor;

        $this->app->instance(InstallStepExecutor::class, new readonly class($real, $stopBeforeSite)
        {
            public function __construct(private InstallStepExecutor $real, private bool $stopBeforeSite) {}

            public function execute(string $stepKey, InstallRunState $state): InstallRunState
            {
                if ($stepKey === InstallPlan::STEP_SETUP_PACKAGE_PREFIX . 'capell-app/admin') {
                    throw_if($this->stopBeforeSite, RuntimeException::class, 'Stopped before the site was created.');

                    Site::factory()->default()->createOne();
                    InstallRunState::checkpointInitialInstallation();

                    return $state;
                }

                if (in_array($stepKey, [InstallPlan::STEP_SEED_DATABASE, InstallPlan::STEP_PREFLIGHT_CHECKS], true)) {
                    return $state;
                }

                return $this->real->execute($stepKey, $state);
            }
        });
    }

    /** @return array<string, array{columns: list<string>, indexes: array<int, mixed>, rows: array<int, array<string, mixed>>}> */
    private function hostTables(): array
    {
        $tables = [];
        foreach (['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $key) {
            $table = (string) config('permission.table_names.' . $key, $key);
            $columns = Schema::getColumnListing($table);
            sort($columns);
            $tables[$table] = [
                'columns' => $columns,
                'indexes' => collect(Schema::getIndexes($table))->pluck('name')->sort()->values()->all(),
                'rows' => DB::table($table)->get()->map(static fn (object $row): array => (array) $row)->sortBy(static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR))->values()->all(),
            ];
        }

        return $tables;
    }

    /**
     * The host's own columns on every account; Capell adds its own columns alongside them.
     *
     * @return array<int, array<string, mixed>>
     */
    private function hostUsers(): array
    {
        return DB::table('users')->orderBy('id')->get(['id', 'name', 'email', 'password', 'remember_token', 'email_verified_at'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();
    }
}
