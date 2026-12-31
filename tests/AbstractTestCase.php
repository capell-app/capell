<?php

declare(strict_types=1);

namespace Capell\Tests;

use Aimeos\Nestedset\NestedSetServiceProvider;
use BezhanSalleh\FilamentShield\Support\Utils;
use Bkwld\Cloner\ServiceProvider as ClonerServiceProvider;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Capell\Core\Contracts\InstallStepRunner;
use Capell\Core\Data\PackageData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Media;
use Capell\Core\Providers\CapellServiceProvider;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Core\Support\Install\InProcessInstallStepRunner;
use Capell\Core\Support\Marketplace\TrustedMarketplaceIssuerKeys;
use Capell\Core\Support\Migration\MigrationRootRegistry;
use Capell\Frontend\Support\Cache\PublicRenderDataCacheDependencyRegistry;
use Capell\Tests\Fixtures\Components\Headers\CustomHeader as FakeCustomHeader;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Fixtures\Policies\RolePolicy;
use Capell\Tests\Support\IsolatedTestbenchSkeleton;
use Capell\Tests\Support\PackageTestDatabaseGuard;
use Capell\Tests\Support\WorkerCompiledViewPath;
use Filament\SpatieLaravelSettingsPluginServiceProvider;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\Concerns\InteractsWithSession;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Prompts\Prompt;
use Livewire\ComponentHookRegistry;
use Livewire\Livewire;
use Lorisleiva\Actions\ActionServiceProvider;
use Mockery\MockInterface;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase;
use Orchestra\Workbench\WorkbenchServiceProvider;
use Override;
use ReflectionProperty;
use RuntimeException;
use Sinnbeck\DomAssertions\DomAssertionsServiceProvider;
use Spatie\Activitylog\ActivitylogServiceProvider;
use Spatie\EventSourcing\EventSourcingServiceProvider;
use Spatie\LaravelData\LaravelDataServiceProvider;
use Spatie\LaravelRay\RayServiceProvider;
use Spatie\LaravelSettings\LaravelSettingsServiceProvider;
use Spatie\LaravelSettings\Migrations\SettingsMigration;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\PermissionServiceProvider;
use Throwable;

abstract class AbstractTestCase extends TestCase
{
    use InteractsWithSession;
    use LazilyRefreshDatabase;
    use WithFaker;
    use WithWorkbench;

    /** @var array<string, string>|null */
    private static ?array $testbenchManifestCacheFileContents = null;

    /** @var array<string, mixed> */
    private array $originalCacheConfiguration = [];

    private ?string $skeletonEnvPath = null;

    private ?string $skeletonEnvContents = null;

    private ?string $skeletonAppUrl = null;

    /** @var array<string, class-string<Model>>|null */
    private ?array $earlierMorphMap = null;

    #[Override]
    protected function setUp(): void
    {
        PackageTestDatabaseGuard::assertEnvironmentIsSafe();

        // PHP 8.5 deprecates PDO::MYSQL_ATTR_* in favour of Pdo\Mysql::ATTR_*. Laravel's and
        // Testbench's database config files still reference the old constants, which emit
        // E_DEPRECATED on every config load. PHPUnit captures each notice with a stack
        // trace via debug_backtrace(), ballooning the first test's runtime to several
        // minutes. Filter only that specific deprecation at the error-handler level —
        // every other error type falls through to PHPUnit. Laravel's flushHandlersState
        // (invoked from parent::tearDown) wipes the handler stack and re-enables only
        // PHPUnit's handler, so we don't restore here; reinstalling on each setUp is
        // both correct and what keeps the handler-stack count balanced for risky checks.
        $this->ignoreDeprecatedPdoMysqlConstants();

        if (getenv('TEST_TOKEN')) {
            WorkerCompiledViewPath::apply('storage/framework/views/phpunit-' . $this->getPackageServiceName() . '-parallel-' . getenv('TEST_TOKEN') . '-' . getmypid());
        }

        $this->clearTestbenchConfigCacheFile();
        // Read before the providers boot, which add their own names to it.
        $this->earlierMorphMap = Relation::morphMap();
        $this->setUpTestbenchApplication();
        $this->snapshotSkeletonEnvironment();

        // A step in a process of its own would start another application, without this test's fakes and database.
        app()->bind(InstallStepRunner::class, InProcessInstallStepRunner::class);

        // Direct mounts leave back-button cache state alive across Testbench application refreshes.
        Livewire::flushState();

        // Laravel only routes Prompts through the mocked console when the app env is
        // "testing", and Testbench flushes Prompt state after every test. A test that
        // switches to "production" would otherwise get a silent non-interactive default
        // (no TTY) unless an earlier command in the same test happened to set fallback.
        Prompt::fallbackWhen(true);

        $configuredCacheStore = Env::get('CACHE_STORE');

        if (is_string($configuredCacheStore) && $configuredCacheStore !== '') {
            Config::set('cache.default', $configuredCacheStore);
            $this->forgetResolvedCacheServices();
        }

        $cacheConfiguration = Config::get('cache', []);
        $this->originalCacheConfiguration = is_array($cacheConfiguration) ? $cacheConfiguration : [];

        // Each test is a separate host; retries within a test share persisted provenance.
        Cache::build([
            'driver' => 'file',
            'path' => base_path('storage/framework/cache/data'),
        ])->forget('capell.install.state');

        if (getenv('TEST_TOKEN')) {
            Config::set(
                'capell-frontend.static_artifacts_path',
                storage_path('framework/capell-static-artifacts/phpunit-' . $this->getPackageServiceName() . '-parallel-' . getenv('TEST_TOKEN') . '-' . getmypid()),
            );
        }

        $application = $this->app;

        if ($application !== null) {
            PackageTestDatabaseGuard::assertConfigurationIsSafe($application);
        }

        if ($application !== null && $application->bound('view')) {
            $application->make(Factory::class)->flushState();
        }

        Blade::component('headers.custom-header', FakeCustomHeader::class);

        Http::preventStrayRequests();

        Relation::morphMap([
            'user' => User::class,
            User::class => User::class,
        ]);

        Model::shouldBeStrict();

        $this->setUpDatabase();
    }

    #[Override]
    protected function tearDown(): void
    {
        // A test that switches the date class must not change it for the next
        // test in the same worker; Carbon\Carbon is not the framework default.
        Date::useDefault();

        if ($this->app?->bound('view')) {
            $this->app->make(Factory::class)->flushState();
        }

        $this->restoreCacheConfigurationAndServices();

        try {
            $this->restoreSkeletonEnvironment();
        } finally {
            try {
                parent::tearDown();
            } finally {
                $this->restoreMorphMap();
            }
        }
    }

    abstract protected function getPackageServiceName(): string;

    /**
     * Boot from a per-process skeleton so separate worktrees cannot share mutable state.
     *
     * Overridden here (rather than by setting $_ENV['TESTBENCH_APP_BASE_PATH']) because Testbench
     * re-seeds that env var from testbench.yaml's `laravel: '@testbench'` before every test class.
     * See IsolatedTestbenchSkeleton for why the isolation is needed.
     */
    public static function applicationBasePath(): string
    {
        return IsolatedTestbenchSkeleton::basePath();
    }

    #[Override]
    protected function refreshApplication(): void
    {
        // Rebuild provider hook order for each app: a prior Core app must not put
        // Livewire's lifecycle authorisation ahead of Filament's record scoping.
        new ReflectionProperty(ComponentHookRegistry::class, 'componentHooks')->setValue(null, []);

        parent::refreshApplication();
    }

    #[Override]
    protected function setUpInteractsWithMigrations(): void
    {
        if ($this->shouldResetTestbenchMigrationState()) {
            parent::setUpInteractsWithMigrations();
        }
    }

    #[Override]
    protected function tearDownInteractsWithMigrations(): void
    {
        if ($this->shouldResetTestbenchMigrationState()) {
            parent::tearDownInteractsWithMigrations();
        }
    }

    /**
     * Testbench resets SQLite refresh state when it tears down each application.
     * Package fixtures that keep Laravel's transaction boundary do not need that
     * reset, so concrete package cases can opt into schema reuse safely.
     */
    protected function shouldResetTestbenchMigrationState(): bool
    {
        return true;
    }

    protected function getApplicationBootstrapFile(string $filename): string|false
    {
        // Testbench treats per-worker copies as custom applications and discovers
        // their generated host providers. An explicit empty file also replaces a
        // retained bootstrap path; false leaves that process-wide state untouched.
        // Package cases continue to declare their graph through getPackageProviders().
        if ($filename === 'providers.php') {
            return __DIR__ . '/fixtures/bootstrap/providers.php';
        }

        return parent::getApplicationBootstrapFile($filename);
    }

    /**
     * Tests bring their own issuer keys. Bound before providers register, because Core reads the keys
     * while it registers packages; a test about keys binds its own afterwards.
     */
    #[Override]
    protected function resolveApplicationBootstrappers(mixed $app): void
    {
        if ($app instanceof Application) {
            $app->instance(TrustedMarketplaceIssuerKeys::class, new TrustedMarketplaceIssuerKeys(keys: []));
        }

        parent::resolveApplicationBootstrappers($app);
    }

    /**
     * Register all migration paths Capell needs for tests.
     *
     * Testbench calls this inside setUp BEFORE LazilyRefreshDatabase arms its beforeExecuting
     * listener, so loadMigrationsFrom takes the early-return branch and registers paths with
     * the migrator via after_resolving. Doing this later (e.g. in setUp) would either trigger
     * lazy refresh mid-setup (via getInstalledPackages → Schema::hasTable) or route paths
     * through MigrateProcessor, which mis-parses list-arrays as positional artisan arguments.
     */
    protected function defineDatabaseMigrations(): void
    {
        // These customised first-party fixtures are sources, rather than published vendor copies.
        // Register on every application, including cases reusing an already migrated database.
        $application = $this->app;
        throw_unless($application instanceof Application, RuntimeException::class, 'The test application has not booted.');
        $application->afterResolving(MigrationRootRegistry::class, static function (MigrationRootRegistry $registry): void {
            $registry->register('capell-tests/vendor-fixtures', __DIR__ . '/database/migrations', [
                '2025_07_20_161855_create_media_table' => 'media',
                '2025_07_20_161852_create_permission_tables' => ['permissions', 'roles', 'model_has_permissions', 'model_has_roles', 'role_has_permissions'],
                '2025_08_02_100000_create_activity_log_table' => 'activity_log',
                '2025_11_20_000000_create_settings_table' => 'settings',
            ]);
        });

        if (RefreshDatabaseState::$migrated) {
            return;
        }

        foreach ($this->resolveMigrationPaths() as $migrationPath) {
            $this->loadMigrationsFrom($migrationPath);
        }
    }

    /**
     * Override migrate:fresh to use explicit paths so the testbench skeleton's
     * database/migrations directory (auto-populated by package:discover) is excluded.
     * Without this, published migration stubs conflict with the paths in tests/database/migrations.
     *
     * @return array<string, mixed>
     */
    protected function migrateFreshUsing()
    {
        $seeder = $this->seeder();

        return array_merge(
            [
                '--drop-views' => $this->shouldDropViews(),
                '--drop-types' => $this->shouldDropTypes(),
            ],
            $seeder !== null ? ['--seeder' => $seeder] : ['--seed' => $this->shouldSeed()],
            [
                '--path' => $this->resolveMigrationPaths(),
                '--realpath' => true,
            ],
        );
    }

    /**
     * Compute all migration paths for this test run.
     *
     * Includes the testbench-core laravel/migrations directory (users, cache, jobs tables)
     * but excludes the testbench-core laravel/database/migrations directory, which is
     * auto-populated by package:discover with published migration stubs that conflict
     * with the migrations in tests/database/migrations.
     *
     * @return array<int, string>
     */
    protected function resolveMigrationPaths(): array
    {
        // testbench-core ships default Laravel migrations (users, cache, jobs) in
        // laravel/migrations/, separate from laravel/database/migrations/ which gets
        // populated by package:discover with published stubs.
        $testbenchMigrations = realpath(__DIR__ . '/../vendor/orchestra/testbench-core/laravel/migrations');
        $paths = $testbenchMigrations !== false ? [$testbenchMigrations] : [];
        $paths[] = __DIR__ . '/database/migrations';

        $coreMigrations = CapellCore::getMigrations();
        $corePath = realpath(__DIR__ . '/../packages/core/database/migrations');

        throw_unless($corePath, RuntimeException::class, 'Could not find core migrations path.');

        array_walk($coreMigrations, fn (string &$migration): string => $migration = sprintf('%s/%s.php', $corePath, $migration));
        $paths = array_merge($paths, $coreMigrations);

        CapellCore::getInstalledPackages()->each(function (PackageData $package) use (&$paths): void {
            $paths = array_merge($paths, $this->discoverPackageMigrations($package->path));
        });

        return array_values(array_filter($paths, is_string(...)));
    }

    protected function getEnvironmentSetUp(mixed $app): void
    {
        $requestedConnection = getenv('DB_CONNECTION') !== false
            ? strtolower(trim((string) getenv('DB_CONNECTION')))
            : 'sqlite';

        if (in_array($requestedConnection, ['mysql', 'mariadb'], true)) {
            $connection = Config::get('database.connections.' . $requestedConnection);
            $connection = is_array($connection) ? $connection : (array) Config::get('database.connections.mysql', []);
            $requestedDatabase = getenv('DB_DATABASE') !== false ? trim((string) getenv('DB_DATABASE')) : '';
            $connection['driver'] = 'mysql';
            $connection['database'] = in_array($requestedDatabase, ['', ':memory:'], true)
                ? 'capell_packages_test'
                : $requestedDatabase;
            $connection['url'] = null;

            Config::set('database.default', 'capell_mysql_test');
            Config::set('database.connections.capell_mysql_test', $connection);
            // The skeleton keys these to DB_CONNECTION; left there, failed jobs and batches would be
            // written through a second connection outside the test's transaction (and, in parallel
            // runs, to the unsuffixed database), so the test could not see them and they would leak.
            Config::set('queue.failed.database', 'capell_mysql_test');
            Config::set('queue.batching.database', 'capell_mysql_test');
        } else {
            Config::set('database.default', $requestedConnection === '' ? 'sqlite' : $requestedConnection);

            if ($requestedConnection === '' || $requestedConnection === 'sqlite') {
                Config::set('database.connections.sqlite.database', ':memory:');
                Config::set('database.connections.sqlite.url');
            }
        }

        $this->registerBladeIconConfigs();
        $this->registerPackageConfigs($app);

        Gate::policy(Utils::getRoleModel(), RolePolicy::class);
    }

    /**
     * Set up the database.
     */
    protected function setUpDatabase(): void
    {
        Role::findOrCreate('super_admin', 'web');
    }

    protected function getDefaultPackageProviders(): array
    {
        return [
            WorkbenchServiceProvider::class,
            ActionServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            BladeIconsServiceProvider::class,
            ClonerServiceProvider::class,
            LaravelDataServiceProvider::class,
            NestedSetServiceProvider::class,
            PermissionServiceProvider::class,
            RayServiceProvider::class,
            DomAssertionsServiceProvider::class,
            SpatieLaravelSettingsPluginServiceProvider::class,
            EventSourcingServiceProvider::class,
            CapellServiceProvider::class,
            MediaLibraryServiceProvider::class,
            ActivitylogServiceProvider::class,
            LaravelSettingsServiceProvider::class,
        ];
    }

    protected function registerPackageConfigs(Application $app, ?array $packages = null): void
    {
        if ($packages === null || $packages === []) {
            $packages = $this->getDefaultPackages();
        }

        $this->registerPublishConfig('core');

        foreach ($packages as $package_key => $package) {
            $config = require dirname(__DIR__) . $this->getPackageFile($package);

            $this->registerPackageConfig($package_key, $config);
        }

        Config::set('media-library.media_model', Media::class);

        Config::set('filament-shield.authenticable-resources', [User::class]);
        Config::set('filament-shield.auth_provider_model', User::class);

        // Prevent role being assigned to created user
        Config::set('filament-shield.panel_user.enabled', false);

        Config::set('auth.providers.users.model', User::class);

        Config::set('filesystems.disks.page_cache', [
            'driver' => 'local',
            'root' => public_path('page-cache'),
            'throw' => false,
        ]);

        if (getenv('TEST_TOKEN')) {
            Config::set('settings.cache.prefix', 'settings-cache-' . getenv('TEST_TOKEN'));
        }
    }

    protected function getDefaultPackages(): array
    {
        return [
            'activitylog' => [
                'user' => 'spatie',
                'name' => 'laravel-activitylog',
                'file' => 'activitylog',
            ],
            'filament-shield' => [
                'user' => 'bezhansalleh',
                'name' => 'filament-shield',
                'file' => 'filament-shield',
            ],
            'media-library' => [
                'user' => 'spatie',
                'name' => 'laravel-medialibrary',
                'file' => 'media-library',
            ],
            'permission' => [
                'user' => 'spatie',
                'name' => 'laravel-permission',
                'file' => 'permission',
            ],
            'settings' => [
                'user' => 'spatie',
                'name' => 'laravel-settings',
                'file' => 'settings',
            ],
        ];
    }

    protected function registerPublishConfig(string $package): void
    {
        $configs = $this->getPublishConfigs($package);

        foreach ($configs as $configFile) {
            $config = require $configFile;
            $configName = basename((string) $configFile, '.php');

            $this->registerPackageConfig($configName, $config);
        }
    }

    protected function getPublishConfigs(string $package): array
    {
        $path = realpath(__DIR__ . '/../packages/' . $package . '/publishes/config');

        if ($path === false) {
            return [];
        }

        $configs = glob($path . '/*.php');

        return $configs === false ? [] : $configs;
    }

    protected function registerAndMigrateSettings(array $migrations, string $basePath): void
    {
        foreach ($migrations as $migrationFile) {
            $path = sprintf('%s/%s.php', $basePath, $migrationFile);
            /** @var SettingsMigration $migration */
            $migration = require $path;

            $migration->up();
        }
    }

    /**
     * Forget every resolved cache layer after tests or package setup changes
     * cache configuration. Laravel's cache factory and facade both memoize the
     * selected store, while Capell retains request-local values separately.
     */
    protected function forgetResolvedCacheServices(): void
    {
        $application = $this->app;

        if (! $application instanceof Application) {
            return;
        }

        $application->forgetInstance(CapellCacheManager::class);
        // It keeps the manager it was made with, and would go on clearing in the old one.
        $application->forgetInstance(PublicRenderDataCacheDependencyRegistry::class);
        $application->forgetScopedInstances();
        $application->forgetInstance(PermissionRegistrar::class);
        $application->forgetInstance('cache.store');
        $application->forgetInstance('cache');
        Facade::clearResolvedInstance('cache');
    }

    /**
     * A worker's skeleton is shared by every later test in it. A test that runs `capell:install --url=...`
     * rewrites APP_URL in the skeleton's .env, and the next application boot then reads that address, so
     * relative test requests go to the wrong host (4 DomainProofChallengeTest failures, depending on worker order).
     * Whatever a test leaves in the skeleton .env or APP_URL is put back after it. A test whose address
     * cannot be put back fails by name, so that the later tests which would meet it are not blamed.
     */
    private function snapshotSkeletonEnvironment(): void
    {
        $this->skeletonEnvPath = base_path('.env');
        $this->skeletonEnvContents = $this->readSkeletonEnvFile();
        $this->skeletonAppUrl = Env::get('APP_URL');
    }

    private function readSkeletonEnvFile(): ?string
    {
        $contents = is_file((string) $this->skeletonEnvPath) ? file_get_contents((string) $this->skeletonEnvPath) : false;

        return $contents === false ? null : $contents;
    }

    /** Laravel keeps the names of models for the whole process, so a later test would still find this one's. */
    private function restoreMorphMap(): void
    {
        if ($this->earlierMorphMap !== null) {
            Relation::morphMap($this->earlierMorphMap, merge: false);
        }
    }

    private function restoreSkeletonEnvironment(): void
    {
        if ($this->skeletonEnvPath === null) {
            return;
        }

        $current = $this->readSkeletonEnvFile();

        if ($current !== $this->skeletonEnvContents) {
            if ($this->skeletonEnvContents === null) {
                unlink($this->skeletonEnvPath);
            } else {
                file_put_contents($this->skeletonEnvPath, $this->skeletonEnvContents);
            }
        }

        $url = Env::get('APP_URL');

        if ($url !== $this->skeletonAppUrl) {
            $repository = Env::getRepository();

            if ($this->skeletonAppUrl === null) {
                $repository->clear('APP_URL');
            } else {
                $repository->set('APP_URL', $this->skeletonAppUrl);
            }
        }

        // Laravel refuses to change a variable that was set past it, in $_SERVER for example.
        $left = Env::get('APP_URL');

        throw_if($left !== $this->skeletonAppUrl, RuntimeException::class, sprintf(
            '%s::%s leaves APP_URL at [%s] for the tests after it; it started with [%s]. Put it back in the test.',
            static::class,
            $this->name(),
            is_scalar($left) ? (string) $left : get_debug_type($left),
            $this->skeletonAppUrl ?? 'none',
        ));
    }

    /**
     * CacheManager memoizes stores independently from Laravel's config repository,
     * while CapellCacheManager holds an additional request-local cache. Tests that
     * switch cache.default must restore both layers or later tests keep using the
     * old driver even after the config value has been put back.
     */
    private function restoreCacheConfigurationAndServices(): void
    {
        $application = $this->app;

        if (! $application instanceof Application) {
            return;
        }

        $originalStore = $this->originalCacheConfiguration['default'] ?? null;
        $currentStore = Config::get('cache.default');

        if ($application->bound('cache')) {
            $cacheManager = $application->make(CacheFactory::class);

            if ($cacheManager instanceof CacheManager && ! $cacheManager instanceof MockInterface) {
                $stores = [];

                foreach ([$currentStore, $originalStore] as $store) {
                    if (is_string($store)) {
                        $stores[] = $store;
                    }
                }

                foreach (array_unique($stores) as $store) {
                    $cacheManager->purge($store);
                }
            }
        }

        Config::set('cache', $this->originalCacheConfiguration);

        if ($application->resolved(CapellCacheManager::class)) {
            $application->make(CapellCacheManager::class)->flushLocalCache();
        }

        $this->forgetResolvedCacheServices();
    }

    private function restoreTestbenchManifestCacheFiles(): void
    {
        $cacheDirectory = static::applicationBasePath() . '/bootstrap/cache';
        $cacheFiles = [
            'packages.php',
            'services.php',
        ];

        if (! is_dir($cacheDirectory)) {
            return;
        }

        if (self::$testbenchManifestCacheFileContents === null) {
            self::$testbenchManifestCacheFileContents = [];

            foreach ($cacheFiles as $cacheFile) {
                $cachePath = $cacheDirectory . DIRECTORY_SEPARATOR . $cacheFile;

                if (is_file($cachePath)) {
                    self::$testbenchManifestCacheFileContents[$cacheFile] = (string) file_get_contents($cachePath);
                }
            }
        }

        foreach (self::$testbenchManifestCacheFileContents as $cacheFile => $contents) {
            $cachePath = $cacheDirectory . DIRECTORY_SEPARATOR . $cacheFile;

            if (! is_file($cachePath)) {
                file_put_contents($cachePath, $contents, LOCK_EX);
            }
        }
    }

    private function clearTestbenchConfigCacheFile(): void
    {
        $configCachePath = static::applicationBasePath() . '/bootstrap/cache/config.php';

        if (is_file($configCachePath)) {
            unlink($configCachePath);
        }
    }

    private function setUpTestbenchApplication(): void
    {
        $attempts = 0;

        while (true) {
            $this->restoreTestbenchManifestCacheFiles();

            try {
                parent::setUp();

                return;
            } catch (Throwable $throwable) {
                $attempts++;

                throw_if($attempts >= 3 || ! $this->isMissingTestbenchManifestCacheFile($throwable), $throwable);

                Sleep::usleep(100_000);
            }
        }
    }

    private function isMissingTestbenchManifestCacheFile(Throwable $throwable): bool
    {
        return str_contains($throwable->getMessage(), '/bootstrap/cache/')
            && (
                str_contains($throwable->getMessage(), 'packages.php')
                || str_contains($throwable->getMessage(), 'services.php')
            );
    }

    private function registerBladeIconConfigs(): void
    {
        Config::set(
            'blade-heroicons',
            require __DIR__ . '/../vendor/blade-ui-kit/blade-heroicons/config/blade-heroicons.php',
        );

        Config::set(
            'blade-icons',
            require __DIR__ . '/../vendor/blade-ui-kit/blade-icons/config/blade-icons.php',
        );
    }

    private function ignoreDeprecatedPdoMysqlConstants(): void
    {
        set_error_handler(
            static fn (int $errno, string $errstr): bool => $errno === E_DEPRECATED
                && str_contains($errstr, 'PDO::MYSQL_ATTR'),
            E_DEPRECATED,
        );
    }

    private function getPackageFile(array $package): string
    {
        $path = '/vendor/' . basename((string) $package['user']) . '/' . basename((string) $package['name']) . '/config';
        $file = basename((string) $package['file']) . '.php';

        return sprintf('%s/%s', $path, $file);
    }

    private function registerPackageConfig(string $package, array $config): void
    {
        foreach ($config as $key => $value) {
            if (is_array($value)) {
                if ($value === []) {
                    config()->set(sprintf('%s.%s', $package, $key), []);

                    continue;
                }

                $this->registerPackageConfig(sprintf('%s.%s', $package, $key), $value);

                continue;
            }

            config()->set(sprintf('%s.%s', $package, $key), $value);
        }
    }

    private function discoverPackageMigrations(?string $path): array
    {
        if ($path === null) {
            return [];
        }

        $path = realpath($path . '/database/migrations');

        if (! $path) {
            return [];
        }

        $files = glob($path . '/*.php');

        return $files === false ? [] : $files;
    }
}
