<?php

declare(strict_types=1);

use Capell\Core\Data\Runtime\RuntimeRoleSelectionData;
use Capell\Core\Enums\RuntimeRole;
use Capell\Core\Support\Diagnostics\Checks\RuntimeRoleCheck;
use Capell\Core\Support\Runtime\RuntimeRoleBootstrap;
use Capell\Core\Support\Runtime\RuntimeRoleCachePaths;
use Capell\Core\Support\Runtime\RuntimeRolePackageManifest;
use Capell\Core\Support\Runtime\RuntimeRoleProviderPolicy;
use Capell\Core\Support\Runtime\RuntimeRoleResolver;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\Tests\Fixtures\RuntimeRole\Filament\AuthoringRuntimeRoleProvider;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\PackageManifest;

it('fails doctor for an invalid configured runtime role', function (): void {
    $fixture = runtimeRoleDoctorFixture('invalid-role');

    expect($fixture['check']->check())
        ->passed->toBeFalse()
        ->id->toBe('core.runtime.role')
        ->message->toContain('invalid-role')
        ->remediation->toContain('combined, public, or authoring');

    $fixture['files']->deleteDirectory($fixture['path']);
});

it('fails doctor when a split role has not been prepared during deployment', function (): void {
    $fixture = runtimeRoleDoctorFixture('public');

    expect($fixture['check']->check())
        ->passed->toBeFalse()
        ->message->toContain('public')
        ->remediation->toContain('capell:package-cache');

    $fixture['files']->deleteDirectory($fixture['path']);
});

it('keeps an unprepared combined role backward compatible', function (): void {
    $fixture = runtimeRoleDoctorFixture('combined');

    expect($fixture['check']->check())
        ->passed->toBeTrue()
        ->message->toContain('backward-compatible combined runtime');

    $fixture['files']->deleteDirectory($fixture['path']);
});

it('accepts the bootstrap file of an application Capell is embedded in, but only for the combined role', function (string $role, string $mode, bool $passes): void {
    config()->set('capell.install.mode', $mode);
    $fixture = runtimeRoleDoctorFixture($role);
    $paths = new RuntimeRoleCachePaths(app());
    foreach ([$paths->packages(RuntimeRole::from($role)), $paths->services(RuntimeRole::from($role)), $paths->metadata()] as $path) {
        $fixture['files']->ensureDirectoryExists(dirname($path));
        $fixture['files']->put($path, '<?php return [];');
    }

    expect($fixture['check']->check()->passed)->toBe($passes);

    $fixture['files']->deleteDirectory($fixture['path']);
})->with([
    'embedded' => ['combined', 'embedded', true],
    'embedded with a split role' => ['public', 'embedded', false],
    'full install' => ['combined', 'standalone', false],
]);

it(
    'checks prepared runtime role provider graphs and loaded providers',
    /**
     * @param  list<class-string>  $providers
     * @param  array<class-string, bool>  $loadedProviders
     * @param  list<string>  $expectedErrors
     */
    function (RuntimeRole $role, array $providers, array $loadedProviders, array $expectedErrors, bool $bootstrapped = true): void {
        $files = new Filesystem;
        $basePath = sys_get_temp_dir() . '/capell-runtime-role-doctor-' . bin2hex(random_bytes(6));
        $files->ensureDirectoryExists($basePath . '/bootstrap/cache/capell-runtime/' . $role->value);
        $files->put($basePath . '/bootstrap/cache/packages.php', '<?php return [];');
        $files->put($basePath . '/bootstrap/providers.php', '<?php return [];');

        $application = runtimeRoleDoctorApplication($basePath, $role, $loadedProviders);
        // Constructing an Application replaces the global container; keep the test application's services active.
        Container::setInstance($this->app);
        $paths = new RuntimeRoleCachePaths($application);
        $policy = new RuntimeRoleProviderPolicy;
        $manifest = new RuntimeRolePackageManifest(
            files: $files,
            basePath: $basePath,
            manifestPath: $paths->packages($role),
            sourceManifestPath: $basePath . '/bootstrap/cache/packages.php',
            role: $role,
            policy: $policy,
        );

        $files->put($paths->packages($role), '<?php return [];');
        $files->put(
            $paths->services($role),
            '<?php return ' . var_export([
                'providers' => $providers,
                'eager' => $providers,
                'deferred' => [],
                'when' => [],
            ], true) . ';',
        );
        $files->put(
            $paths->metadata(),
            '<?php return ' . var_export([
                'schema_version' => 1,
                'source_packages_sha256' => hash_file('sha256', $basePath . '/bootstrap/cache/packages.php'),
                'roles' => array_map(
                    static fn (RuntimeRole $role): string => $role->value,
                    RuntimeRole::deploymentRoles(),
                ),
            ], true) . ';',
        );

        $application->instance(PackageManifest::class, $manifest);

        if ($bootstrapped) {
            // The host called RuntimeRoleBootstrap::configure($app); an unconfigured host is its own case below.
            $application->instance(RuntimeRoleBootstrap::CONFIGURED_MARKER, true);
        }

        try {
            $result = new RuntimeRoleCheck(
                application: $application,
                resolver: new RuntimeRoleResolver(RuntimeRoleSelectionData::fromConfiguredValue($role->value)),
                paths: $paths,
                policy: $policy,
            )->check();

            expect($result)
                ->passed->toBe($expectedErrors === [])
                ->and($result->evidence['errors'] ?? [])->toBe($expectedErrors);

            if ($expectedErrors !== []) {
                expect($result->message)->toContain('does not match its generated provider contract');
            }

            if ($role === RuntimeRole::Public) {
                expect($result->evidence['authoring_providers'])->toContain(AuthoringRuntimeRoleProvider::class);
            }
        } finally {
            $files->deleteDirectory($basePath);
        }
    },
)->with([
    'public rejects authoring providers' => [
        RuntimeRole::Public,
        [AuthoringRuntimeRoleProvider::class],
        [],
        ['The public provider graph contains authoring-only providers.'],
    ],
    // User-defined methods accept the value/key pair passed to array predicates,
    // even under strict types. Non-empty lists exercise both first-class callbacks.
    'authoring includes and loads Frontend after another provider' => [
        RuntimeRole::Authoring,
        [AuthoringRuntimeRoleProvider::class, FrontendServiceProvider::class],
        [AuthoringRuntimeRoleProvider::class => true, FrontendServiceProvider::class => true],
        [],
    ],
    'authoring has Frontend loaded but missing from its graph' => [
        RuntimeRole::Authoring,
        [AuthoringRuntimeRoleProvider::class],
        [AuthoringRuntimeRoleProvider::class => true, FrontendServiceProvider::class => true],
        ['The authoring provider graph does not contain Frontend, so authenticated previews cannot use the public renderer.'],
    ],
    'authoring has Frontend in its graph but not loaded' => [
        RuntimeRole::Authoring,
        [AuthoringRuntimeRoleProvider::class, FrontendServiceProvider::class],
        [AuthoringRuntimeRoleProvider::class => true],
        ['Frontend is not loaded in the authoring process, so authenticated previews cannot use the public renderer.'],
    ],
    'authoring is missing Frontend from both lists' => [
        RuntimeRole::Authoring,
        [AuthoringRuntimeRoleProvider::class],
        [AuthoringRuntimeRoleProvider::class => true],
        [
            'The authoring provider graph does not contain Frontend, so authenticated previews cannot use the public renderer.',
            'Frontend is not loaded in the authoring process, so authenticated previews cannot use the public renderer.',
        ],
    ],
    'authoring ignores Frontend marked as unloaded' => [
        RuntimeRole::Authoring,
        [AuthoringRuntimeRoleProvider::class, FrontendServiceProvider::class],
        [AuthoringRuntimeRoleProvider::class => true, FrontendServiceProvider::class => false],
        ['Frontend is not loaded in the authoring process, so authenticated previews cannot use the public renderer.'],
    ],
    'authoring role recorded but the host bootstrap never ran' => [
        RuntimeRole::Authoring,
        [FrontendServiceProvider::class],
        [FrontendServiceProvider::class => true],
        ['RuntimeRoleBootstrap::configure($app) has not run in bootstrap/app.php, so the role is recorded but not enforced.'],
        false,
    ],
    'authoring rejects empty provider lists' => [
        RuntimeRole::Authoring,
        [],
        [],
        [
            'The authoring provider graph does not contain Frontend, so authenticated previews cannot use the public renderer.',
            'Frontend is not loaded in the authoring process, so authenticated previews cannot use the public renderer.',
        ],
    ],
]);

it('names the providers the public role leaves out because capell.json lists them for the admin only', function (string $locale, string $words): void {
    app()->setLocale($locale);
    $files = new Filesystem;
    $basePath = sys_get_temp_dir() . '/capell-runtime-role-doctor-' . bin2hex(random_bytes(6));
    $paths = new RuntimeRoleCachePaths($application = runtimeRoleDoctorApplication($basePath, RuntimeRole::Public, []));
    Container::setInstance($this->app);
    $files->ensureDirectoryExists(dirname($paths->packages(RuntimeRole::Public)));

    $buckets = [
        'acme/admin-only' => ['admin' => ['Acme\\AdminOnly\\ToolServiceProvider']],
        'acme/visitors-too' => ['admin' => ['Acme\\VisitorsToo\\ToolServiceProvider'], 'runtime' => ['Acme\\VisitorsToo\\ToolServiceProvider']],
    ];
    $source = [];

    foreach ($buckets as $package => $providers) {
        $files->ensureDirectoryExists($basePath . '/vendor/' . $package);
        $files->put($basePath . '/vendor/' . $package . '/capell.json', json_encode(['providers' => $providers], JSON_THROW_ON_ERROR));
        $source[$package] = ['providers' => $providers['admin']];
    }

    $files->put($basePath . '/bootstrap/cache/packages.php', '<?php return ' . var_export($source, true) . ';');
    $files->put($basePath . '/bootstrap/providers.php', '<?php return [];');
    $files->put($paths->packages(RuntimeRole::Public), '<?php return [];');
    $files->put($paths->services(RuntimeRole::Public), "<?php return ['providers' => []];");
    $files->put($paths->metadata(), '<?php return ' . var_export([
        'schema_version' => 1,
        'source_packages_sha256' => hash_file('sha256', $basePath . '/bootstrap/cache/packages.php'),
        'roles' => array_map(static fn (RuntimeRole $role): string => $role->value, RuntimeRole::deploymentRoles()),
    ], true) . ';');

    $application->instance(PackageManifest::class, new RuntimeRolePackageManifest(
        files: $files,
        basePath: $basePath,
        manifestPath: $paths->packages(RuntimeRole::Public),
        sourceManifestPath: $basePath . '/bootstrap/cache/packages.php',
        role: RuntimeRole::Public,
        policy: new RuntimeRoleProviderPolicy,
    ));
    $application->instance(RuntimeRoleBootstrap::CONFIGURED_MARKER, true);

    try {
        $result = new RuntimeRoleCheck(
            application: $application,
            resolver: new RuntimeRoleResolver(RuntimeRoleSelectionData::fromConfiguredValue('public')),
            paths: $paths,
            policy: new RuntimeRoleProviderPolicy,
        )->check();

        expect($result->passed)->toBeTrue()
            ->and($result->evidence['providers_left_out'] ?? null)->toBe(['acme/admin-only' => ['Acme\\AdminOnly\\ToolServiceProvider']])
            ->and($result->message)->toContain($words)
            ->toContain('acme/admin-only (Acme\\AdminOnly\\ToolServiceProvider)')
            ->not->toContain('acme/visitors-too');
    } finally {
        $files->deleteDirectory($basePath);
    }
})->with([
    'English' => ['en', 'capell.json lists these for the admin only'],
    'German' => ['de', 'In capell.json stehen diese nur für die Verwaltung'],
]);

/**
 * An application of its own, with the cache paths of one runtime role.
 *
 * @param  array<class-string, bool>  $loadedProviders
 */
function runtimeRoleDoctorApplication(string $basePath, RuntimeRole $role, array $loadedProviders): Application
{
    return new class($basePath, $role, $loadedProviders) extends Application
    {
        /** @param array<class-string, bool> $providers */
        public function __construct(string $basePath, private readonly RuntimeRole $role, private readonly array $providers)
        {
            parent::__construct($basePath);
        }

        #[Override]
        public function getCachedConfigPath(): string
        {
            return new RuntimeRoleCachePaths($this)->config($this->role);
        }

        #[Override]
        public function getCachedPackagesPath(): string
        {
            return new RuntimeRoleCachePaths($this)->packages($this->role);
        }

        #[Override]
        public function getCachedServicesPath(): string
        {
            return new RuntimeRoleCachePaths($this)->services($this->role);
        }

        #[Override]
        public function getCachedRoutesPath(): string
        {
            return new RuntimeRoleCachePaths($this)->routes($this->role);
        }

        #[Override]
        public function getCachedEventsPath(): string
        {
            return new RuntimeRoleCachePaths($this)->events($this->role);
        }

        #[Override]
        public function getLoadedProviders(): array
        {
            return $this->providers;
        }
    };
}

/**
 * @return array{check: RuntimeRoleCheck, files: Filesystem, path: string}
 */
function runtimeRoleDoctorFixture(string $configuredRole): array
{
    $files = new Filesystem;
    $application = app();

    $resolver = new RuntimeRoleResolver(RuntimeRoleSelectionData::fromConfiguredValue($configuredRole));
    $paths = new RuntimeRoleCachePaths($application);
    $files->deleteDirectory($paths->directory());

    return [
        'check' => new RuntimeRoleCheck(
            application: $application,
            resolver: $resolver,
            paths: $paths,
            policy: new RuntimeRoleProviderPolicy,
        ),
        'files' => $files,
        'path' => $paths->directory(),
    ];
}
