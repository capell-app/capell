<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\BuildAndAnnounceInstallSpecAction;
use Capell\Core\Console\Commands\CloudBootstrapCommand;
use Capell\Core\Models\Site;
use Capell\Core\Testing\Http\FakeHostAddressResolver;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Command\Command;

beforeEach(function (): void {
    FakeHostAddressResolver::bind();
});

afterEach(function (): void {
    foreach ([
        'CAPELL_INSTALL_MODE',
        'CAPELL_CLOUD_REGISTRATION_URL',
        'CAPELL_REGISTRATION_TOKEN',
        'CAPELL_SITE_URL',
        'CAPELL_INSTALL_PACKAGES',
        'CAPELL_INSTALL_THEME',
        'CAPELL_ADMIN_NAME',
        'CAPELL_ADMIN_EMAIL',
    ] as $key) {
        putenv($key);
        unset($_SERVER[$key], $GLOBALS['_ENV'][$key]);

        if ($configKey = cloudBootstrapConfigKey($key)) {
            config()->set($configKey);
        }
    }
});

it('imports a securely created temporary site spec after install and removes it afterwards', function (): void {
    $specPath = null;
    $specPermissions = null;
    $specContents = null;
    config()->set('capell.cloud.install_packages', '');
    config()->set('capell.cloud.install_theme', 'default');
    config()->set('capell.cloud.admin_user.email', 'admin@example.com');

    $import = bindCloudBootstrapSpecImport(function (?string $path) use (&$specPath, &$specPermissions, &$specContents): void {
        $specPath = $path;
        $specPermissions = is_string($path) ? fileperms($path) : false;
        $specContents = is_string($path) ? json_decode((string) file_get_contents($path), true) : null;

        throw new RuntimeException('Spec import failed.');
    });

    $command = Mockery::mock(CloudBootstrapCommand::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $command->shouldReceive('call')->once()->with('capell:install', Mockery::on(
        fn (array $arguments): bool => ! array_key_exists('--spec', $arguments),
    ))->andReturn(Command::SUCCESS);

    $method = new ReflectionMethod(CloudBootstrapCommand::class, 'installCapell');

    expect(fn (): mixed => $method->invoke($command, 'https://acme.test', [
        'name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'secret', '_site_spec' => ['site' => ['name' => 'Acme']],
    ]))->toThrow(RuntimeException::class, 'Spec import failed.')
        ->and($specPath)->toBeString()
        ->and($specPermissions & 0777)->toBe(0600)
        ->and($specContents)->toBe(['site' => ['name' => 'Acme']])
        ->and(is_file((string) $specPath))->toBeFalse()
        ->and($import->calls)->toBe(1);
});

it('does not import the site spec when the install fails', function (): void {
    config()->set('capell.cloud.install_packages', '');
    config()->set('capell.cloud.install_theme', 'default');
    config()->set('capell.cloud.admin_user.email', 'admin@example.com');

    $import = bindCloudBootstrapSpecImport();

    $command = Mockery::mock(CloudBootstrapCommand::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $command->shouldReceive('call')->once()->with('capell:install', Mockery::type('array'))->andReturn(Command::FAILURE);

    $method = new ReflectionMethod(CloudBootstrapCommand::class, 'installCapell');

    expect(fn (): mixed => $method->invoke($command, 'https://acme.test', [
        'name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'secret', '_site_spec' => ['site' => ['name' => 'Acme']],
    ]))->toThrow(RuntimeException::class, 'Capell installer failed during cloud bootstrap.')
        ->and($import->calls)->toBe(0);
});

it('installs a new cloud site from bootstrap data before registering its healthy instance', function (): void {
    cloudBootstrapEnv('CAPELL_INSTALL_MODE', 'cloud');
    cloudBootstrapEnv('CAPELL_CLOUD_REGISTRATION_URL', 'https://capell.app/api/v1/cloud-instances/1/register');
    cloudBootstrapEnv('CAPELL_REGISTRATION_TOKEN', str_repeat('a', 64));
    cloudBootstrapEnv('CAPELL_SITE_URL', 'https://acme.laravel.cloud');
    cloudBootstrapEnv('CAPELL_INSTALL_PACKAGES', 'capell-app/admin,capell-app/frontend');
    cloudBootstrapEnv('CAPELL_INSTALL_THEME', 'foundation');

    $installOptions = null;
    $installAdmins = null;
    $installSpec = null;
    $import = bindCloudBootstrapSpecImport(function (?string $path) use (&$installSpec): void {
        $installSpec = is_string($path) && is_file($path)
            ? json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)
            : null;
    });

    Artisan::command(
        'capell:install {--url=} {--theme=} {--packages=}',
        function () use (&$installOptions, &$installAdmins): int {
            $installOptions = $this->options();
            $installAdmins = [config('capell-installer.admin_user'), config('capell.install.admin_user')];

            Site::factory()->create();

            return Command::SUCCESS;
        },
    );

    $registrationRequests = [];
    Http::fake(function (Request $request) use (&$registrationRequests) {
        $payload = json_decode((string) $request->body(), true, 512, JSON_THROW_ON_ERROR);
        $registrationRequests[] = $payload;

        if (count($registrationRequests) === 1) {
            return Http::response([
                'data' => [
                    'admin_bootstrap' => [
                        'name' => 'Cloud Admin',
                        'email' => 'admin@acme.test',
                        'password' => 'generated-password',
                    ],
                    'site_spec' => ['site' => ['name' => 'Acme']],
                    'site_build_compatibility' => ['required' => false],
                ],
            ]);
        }

        return Http::response(['data' => ['cloud_instance_id' => 1]]);
    });

    artisanCommand('capell:cloud-bootstrap')->assertExitCode(Command::SUCCESS);

    expect($installOptions)->toMatchArray([
        'url' => 'https://acme.laravel.cloud',
        'theme' => 'foundation',
        'no-interaction' => true,
        'packages' => 'capell-app/admin,capell-app/frontend',
    ])
        ->and($installAdmins)->toBe(array_fill(0, 2, [
            'name' => 'Cloud Admin',
            'email' => 'admin@acme.test',
            'password' => 'generated-password',
        ]))
        ->and(config('capell-installer.admin_user'))->not->toBe($installAdmins[0] ?? null)
        ->and($installSpec)->toBe(['site' => ['name' => 'Acme']])
        ->and($import->calls)->toBe(1)
        ->and(Site::query()->count())->toBe(1)
        ->and($registrationRequests)->toHaveCount(2)
        ->and($registrationRequests[0])->toMatchArray([
            'registration_token' => str_repeat('a', 64),
            'app_url' => 'https://acme.laravel.cloud',
            'bootstrap_only' => true,
        ])
        ->and($registrationRequests[1])->toMatchArray([
            'registration_token' => str_repeat('a', 64),
            'app_url' => 'https://acme.laravel.cloud',
        ])
        ->and($registrationRequests[1]['health'])->toMatchArray([
            'installed' => true,
            'site_count' => 1,
            'install_theme' => 'default',
            'install_package_count' => 2,
        ]);
});

it('fails clearly when cloud registration configuration is missing', function (): void {
    cloudBootstrapEnv('CAPELL_INSTALL_MODE', 'cloud');

    artisanCommand('capell:cloud-bootstrap')
        ->expectsOutputToContain('CAPELL_CLOUD_REGISTRATION_URL is required')
        ->expectsOutputToContain('CAPELL_REGISTRATION_TOKEN is required')
        ->assertExitCode(Command::FAILURE);
});

it('registers an installed cloud site without rerunning the installer', function (): void {
    cloudBootstrapEnv('CAPELL_INSTALL_MODE', 'cloud');
    cloudBootstrapEnv('CAPELL_CLOUD_REGISTRATION_URL', 'https://capell.app/api/v1/cloud-instances/1/register');
    cloudBootstrapEnv('CAPELL_REGISTRATION_TOKEN', str_repeat('a', 64));
    cloudBootstrapEnv('CAPELL_SITE_URL', 'https://acme.laravel.cloud');
    cloudBootstrapEnv('CAPELL_INSTALL_PACKAGES', 'capell-app/admin,capell-app/frontend');
    cloudBootstrapEnv('CAPELL_INSTALL_THEME', 'foundation');

    Site::factory()->create();

    Http::fake([
        'https://capell.app/api/v1/cloud-instances/1/register' => Http::response([
            'data' => [
                'cloud_instance_id' => 1,
                'instance_id' => '5f36c05c-29f7-5f0d-90d0-6994540bdf4c',
            ],
        ], 200),
    ]);

    artisanCommand('capell:cloud-bootstrap')
        ->expectsOutputToContain('Capell Cloud bootstrap complete.')
        ->assertExitCode(Command::SUCCESS);

    Http::assertSent(function (Request $request): bool {
        $payload = json_decode((string) $request->body(), true, 512, JSON_THROW_ON_ERROR);

        // An installed site first asks for any admin credentials Capell holds, then registers.
        if (($payload['bootstrap_only'] ?? false) === true) {
            return false;
        }

        return $request->method() === 'POST'
            && $request->url() === 'https://capell.app/api/v1/cloud-instances/1/register'
            && $payload['registration_token'] === str_repeat('a', 64)
            && $payload['app_url'] === 'https://acme.laravel.cloud'
            && $payload['webhook_url'] === 'https://acme.laravel.cloud/capell/marketplace/webhook'
            && is_string($payload['instance_id'] ?? null)
            && $payload['health']['installed'] === true
            && $payload['health']['site_count'] === 1
            && $payload['health']['app_url'] === 'https://acme.laravel.cloud'
            && array_key_exists('capell_version', $payload['health'])
            && $payload['health']['install_theme'] === 'default'
            && $payload['health']['install_package_count'] === 2
            && ($payload['bootstrap_only'] ?? null) === null;
    });
});

it('uses cached cloud configuration without reading runtime environment values', function (): void {
    config()->set('capell.cloud.install_mode', 'cloud');
    config()->set('capell.cloud.registration_url', 'https://capell.app/api/v1/cloud-instances/1/register');
    config()->set('capell.cloud.registration_token', str_repeat('b', 64));
    config()->set('capell.cloud.site_url', 'https://cached.laravel.cloud');
    config()->set('capell.cloud.install_packages', 'capell-app/frontend');

    Site::factory()->create();

    Http::fake([
        'https://capell.app/api/v1/cloud-instances/1/register' => Http::response([
            'data' => [
                'cloud_instance_id' => 1,
                'instance_id' => '6f36c05c-29f7-5f0d-90d0-6994540bdf4c',
            ],
        ], 200),
    ]);

    artisanCommand('capell:cloud-bootstrap')
        ->expectsOutputToContain('Capell Cloud bootstrap complete.')
        ->assertExitCode(Command::SUCCESS);

    Http::assertSent(function (Request $request): bool {
        $payload = json_decode((string) $request->body(), true, 512, JSON_THROW_ON_ERROR);

        // An installed site first asks for any admin credentials Capell holds, then registers.
        if (($payload['bootstrap_only'] ?? false) === true) {
            return false;
        }

        return $request->method() === 'POST'
            && $request->url() === 'https://capell.app/api/v1/cloud-instances/1/register'
            && $payload['registration_token'] === str_repeat('b', 64)
            && $payload['app_url'] === 'https://cached.laravel.cloud'
            && $payload['health']['install_package_count'] === 1;
    });
});

it('lets the deploy of an installed site continue when capell refuses its registration', function (): void {
    cloudBootstrapEnv('CAPELL_INSTALL_MODE', 'cloud');
    cloudBootstrapEnv('CAPELL_CLOUD_REGISTRATION_URL', 'https://capell.app/api/v1/cloud-instances/1/register');
    cloudBootstrapEnv('CAPELL_REGISTRATION_TOKEN', str_repeat('a', 64));
    cloudBootstrapEnv('CAPELL_SITE_URL', 'https://acme.laravel.cloud');

    Site::factory()->create();

    // A git-push redeploy carries a registration token Capell has retired.
    Http::fake([
        'https://capell.app/api/v1/cloud-instances/1/register' => Http::response([
            'message' => 'Registration token has expired.',
        ], 422),
    ]);

    artisanCommand('capell:cloud-bootstrap')
        ->expectsOutputToContain('the deploy continues')
        ->assertExitCode(Command::SUCCESS);
});

it('fails a first install when capell refuses its registration', function (): void {
    cloudBootstrapEnv('CAPELL_INSTALL_MODE', 'cloud');
    cloudBootstrapEnv('CAPELL_CLOUD_REGISTRATION_URL', 'https://capell.app/api/v1/cloud-instances/1/register');
    cloudBootstrapEnv('CAPELL_REGISTRATION_TOKEN', str_repeat('a', 64));
    cloudBootstrapEnv('CAPELL_SITE_URL', 'https://acme.laravel.cloud');

    Http::fake([
        'https://capell.app/api/v1/cloud-instances/1/register' => Http::response([
            'message' => 'Registration token has expired.',
        ], 422),
    ]);

    artisanCommand('capell:cloud-bootstrap')
        ->expectsOutputToContain('Capell Cloud bootstrap failed while contacting Capell.')
        ->assertExitCode(Command::FAILURE);

    expect(Site::query()->exists())->toBeFalse();
});

it('defers install when site URL is not yet assigned and instance is not installed', function (): void {
    cloudBootstrapEnv('CAPELL_INSTALL_MODE', 'cloud');
    cloudBootstrapEnv('CAPELL_CLOUD_REGISTRATION_URL', 'https://capell.app/api/v1/cloud-instances/1/register');
    cloudBootstrapEnv('CAPELL_REGISTRATION_TOKEN', str_repeat('a', 64));

    Http::fake();

    artisanCommand('capell:cloud-bootstrap')
        ->expectsOutputToContain('Capell Cloud site URL not assigned yet; install deferred until CAPELL_SITE_URL is set.')
        ->assertExitCode(Command::SUCCESS);

    Http::assertNothingSent();
});

it('skips registration when installed but site URL is empty', function (): void {
    cloudBootstrapEnv('CAPELL_INSTALL_MODE', 'cloud');
    cloudBootstrapEnv('CAPELL_CLOUD_REGISTRATION_URL', 'https://capell.app/api/v1/cloud-instances/1/register');
    cloudBootstrapEnv('CAPELL_REGISTRATION_TOKEN', str_repeat('a', 64));

    Site::factory()->create();

    Http::fake();

    artisanCommand('capell:cloud-bootstrap')
        ->assertExitCode(Command::SUCCESS);

    Http::assertNothingSent();
});

it('never uses config app.url as the site URL', function (): void {
    cloudBootstrapEnv('CAPELL_INSTALL_MODE', 'cloud');
    cloudBootstrapEnv('CAPELL_CLOUD_REGISTRATION_URL', 'https://capell.app/api/v1/cloud-instances/1/register');
    cloudBootstrapEnv('CAPELL_REGISTRATION_TOKEN', str_repeat('a', 64));

    config(['app.url' => 'https://control-plane.capell.app']);

    Site::factory()->create();

    Http::fake();

    artisanCommand('capell:cloud-bootstrap')
        ->assertExitCode(Command::SUCCESS);

    Http::assertNothingSent();
});

it('fails first install when bootstrap credentials are unavailable', function (): void {
    cloudBootstrapEnv('CAPELL_INSTALL_MODE', 'cloud');
    cloudBootstrapEnv('CAPELL_CLOUD_REGISTRATION_URL', 'https://capell.app/api/v1/cloud-instances/1/register');
    cloudBootstrapEnv('CAPELL_REGISTRATION_TOKEN', str_repeat('a', 64));
    cloudBootstrapEnv('CAPELL_SITE_URL', 'https://acme.laravel.cloud');

    Http::fake([
        'https://capell.app/api/v1/cloud-instances/1/register' => Http::response([
            'data' => [
                'admin_bootstrap' => null,
            ],
        ], 200),
    ]);

    artisanCommand('capell:cloud-bootstrap')
        ->expectsOutputToContain('Capell Cloud bootstrap credentials were not available.')
        ->assertExitCode(Command::FAILURE);

    Http::assertSent(function (Request $request): bool {
        $payload = json_decode((string) $request->body(), true, 512, JSON_THROW_ON_ERROR);

        return $request->method() === 'POST'
            && $request->url() === 'https://capell.app/api/v1/cloud-instances/1/register'
            && $payload['bootstrap_only'] === true;
    });
});

/** @param  array<string, mixed>|null  $bootstrap */
function fakeCloudRegistration(?array $bootstrap): void
{
    Http::fake([
        'https://capell.app/api/v1/cloud-instances/1/register' => Http::response([
            'data' => [
                'cloud_instance_id' => 1,
                'admin_bootstrap' => $bootstrap,
                'site_build_compatibility' => ['required' => false],
            ],
        ], 200),
    ]);
}

function configureInstalledCloudSite(): void
{
    cloudBootstrapEnv('CAPELL_INSTALL_MODE', 'cloud');
    cloudBootstrapEnv('CAPELL_CLOUD_REGISTRATION_URL', 'https://capell.app/api/v1/cloud-instances/1/register');
    cloudBootstrapEnv('CAPELL_REGISTRATION_TOKEN', str_repeat('a', 64));
    cloudBootstrapEnv('CAPELL_SITE_URL', 'https://acme.laravel.cloud');

    Site::factory()->create();
}

it('replaces the password of an installed admin who has never signed in', function (): void {
    configureInstalledCloudSite();
    $admin = User::factory()->create(['email' => 'admin@acme.test', 'password' => 'interrupted-deploy-password']);
    expect($admin->refresh()->first_signed_in_at)->toBeNull();

    fakeCloudRegistration(['name' => 'Cloud Admin', 'email' => 'admin@acme.test', 'password' => 'regenerated-password', 'password_temporary' => true]);

    artisanCommand('capell:cloud-bootstrap')
        ->expectsOutputToContain('The admin password was replaced.')
        ->assertExitCode(Command::SUCCESS);

    $admin->refresh();

    expect(Hash::check('regenerated-password', (string) $admin->password))->toBeTrue()
        ->and((bool) $admin->must_change_password)->toBeTrue();

    Http::assertSent(fn (Request $request): bool => (json_decode((string) $request->body(), true)['bootstrap_only'] ?? false) === true);
});

it('keeps the password of an installed admin who has signed in', function (): void {
    configureInstalledCloudSite();
    $admin = User::factory()->create(['email' => 'admin@acme.test', 'password' => 'password-in-use']);
    event(new Login('web', $admin, false));

    fakeCloudRegistration(['name' => 'Cloud Admin', 'email' => 'admin@acme.test', 'password' => 'regenerated-password', 'password_temporary' => true]);

    artisanCommand('capell:cloud-bootstrap')
        ->expectsOutputToContain('has already signed in')
        ->assertExitCode(Command::SUCCESS);

    $admin->refresh();

    expect($admin->first_signed_in_at)->not->toBeNull()
        ->and(Hash::check('password-in-use', (string) $admin->password))->toBeTrue()
        ->and((bool) $admin->must_change_password)->toBeFalse();
});

it('keeps the password of an admin who signs in between the bootstrap reading and writing it', function (): void {
    configureInstalledCloudSite();
    $admin = User::factory()->create(['email' => 'admin@acme.test', 'password' => 'password-in-use']);

    // The admin signs in (for example through a sign-in link) right after the bootstrap loads them.
    User::retrieved(static function (User $retrieved) use ($admin): void {
        if ($retrieved->is($admin)) {
            DB::table($retrieved->getTable())->where('id', $retrieved->getKey())->update(['first_signed_in_at' => now()]);
        }
    });

    fakeCloudRegistration(['name' => 'Cloud Admin', 'email' => 'admin@acme.test', 'password' => 'regenerated-password', 'password_temporary' => true]);

    artisanCommand('capell:cloud-bootstrap')
        ->expectsOutputToContain('has already signed in')
        ->assertExitCode(Command::SUCCESS);

    $stored = User::query()->findOrFail($admin->getKey());

    expect(Hash::check('password-in-use', (string) $stored->password))->toBeTrue()
        ->and((bool) $stored->must_change_password)->toBeFalse();
});

it('lets an installed site deploy when Capell cannot be reached and no credentials are waiting', function (int $status): void {
    configureInstalledCloudSite();

    Http::fake(['https://capell.app/api/v1/cloud-instances/1/register' => Http::response(['message' => 'Unavailable'], $status)]);

    artisanCommand('capell:cloud-bootstrap')
        ->expectsOutputToContain('the deploy continues')
        ->assertExitCode(Command::SUCCESS);
})->with(['server error' => 500, 'unauthorised' => 401]);

it('lets an installed site deploy when the connection to Capell fails and no credentials are waiting', function (): void {
    configureInstalledCloudSite();

    Http::fake(['https://capell.app/api/v1/cloud-instances/1/register' => Http::failedConnection()]);

    artisanCommand('capell:cloud-bootstrap')
        ->expectsOutputToContain('the deploy continues')
        ->assertExitCode(Command::SUCCESS);
});

it('fails an installed site deploy when credentials were waiting and registration then fails', function (): void {
    configureInstalledCloudSite();
    User::factory()->create(['email' => 'admin@acme.test']);

    Http::fakeSequence('https://capell.app/api/v1/cloud-instances/1/register')
        ->push(['data' => [
            'admin_bootstrap' => ['name' => 'Cloud Admin', 'email' => 'admin@acme.test', 'password' => 'regenerated-password', 'password_temporary' => true],
            'site_build_compatibility' => ['required' => false],
        ]])
        ->push(['message' => 'Unavailable'], 500);

    artisanCommand('capell:cloud-bootstrap')
        ->expectsOutputToContain('Capell Cloud bootstrap failed while contacting Capell.')
        ->assertExitCode(Command::FAILURE);
});

it('does not ask a customer to change a password they chose themselves', function (): void {
    configureInstalledCloudSite();
    $admin = User::factory()->create(['email' => 'admin@acme.test', 'password' => 'interrupted-deploy-password']);

    fakeCloudRegistration(['name' => 'Cloud Admin', 'email' => 'admin@acme.test', 'password' => 'customer-chosen-password']);

    artisanCommand('capell:cloud-bootstrap')->assertExitCode(Command::SUCCESS);

    $admin->refresh();

    expect(Hash::check('customer-chosen-password', (string) $admin->password))->toBeTrue()
        ->and((bool) $admin->must_change_password)->toBeFalse();
});

it('flags a freshly installed admin with a generated password for a change at first sign-in', function (): void {
    cloudBootstrapEnv('CAPELL_INSTALL_MODE', 'cloud');
    cloudBootstrapEnv('CAPELL_CLOUD_REGISTRATION_URL', 'https://capell.app/api/v1/cloud-instances/1/register');
    cloudBootstrapEnv('CAPELL_REGISTRATION_TOKEN', str_repeat('a', 64));
    cloudBootstrapEnv('CAPELL_SITE_URL', 'https://acme.laravel.cloud');

    Artisan::command(
        'capell:install {--url=} {--theme=} {--packages=}',
        function (): int {
            $admin = config('capell.install.admin_user');
            User::factory()->create(['email' => (string) ($admin['email'] ?? ''), 'password' => (string) ($admin['password'] ?? '')]);
            Site::factory()->create();

            return Command::SUCCESS;
        },
    );

    fakeCloudRegistration(['name' => 'Cloud Admin', 'email' => 'admin@acme.test', 'password' => 'generated-password', 'password_temporary' => true]);

    artisanCommand('capell:cloud-bootstrap')
        ->expectsOutputToContain('must choose a new password when they first sign in')
        ->assertExitCode(Command::SUCCESS);

    $admin = User::query()->where('email', 'admin@acme.test')->firstOrFail();

    expect((bool) $admin->must_change_password)->toBeTrue()
        ->and($admin->first_signed_in_at)->toBeNull()
        ->and(Hash::check('generated-password', (string) $admin->password))->toBeTrue();
});

function cloudBootstrapEnv(string $key, string $value): void
{
    putenv($key . '=' . $value);
    $_SERVER[$key] = $value;
    $_ENV[$key] = $value;

    if ($configKey = cloudBootstrapConfigKey($key)) {
        config()->set($configKey, $value);
    }
}

function cloudBootstrapConfigKey(string $environmentKey): ?string
{
    return match ($environmentKey) {
        'CAPELL_INSTALL_MODE' => 'capell.cloud.install_mode',
        'CAPELL_CLOUD_REGISTRATION_URL' => 'capell.cloud.registration_url',
        'CAPELL_REGISTRATION_TOKEN' => 'capell.cloud.registration_token',
        'CAPELL_SITE_URL' => 'capell.cloud.site_url',
        'CAPELL_INSTALL_PACKAGES' => 'capell.cloud.install_packages',
        'CAPELL_INSTALL_THEME' => 'capell.cloud.install_theme',
        'CAPELL_ADMIN_NAME' => 'capell.cloud.admin_user.name',
        'CAPELL_ADMIN_EMAIL' => 'capell.cloud.admin_user.email',
        default => null,
    };
}

/**
 * Stands in for the spec import, which reads and writes the database. A bound object rather
 * than a Mockery mock, because the action is final.
 *
 * @param  (Closure(?string): void)|null  $handle
 */
function bindCloudBootstrapSpecImport(?Closure $handle = null): object
{
    $import = new class($handle)
    {
        public int $calls = 0;

        public function __construct(private readonly ?Closure $handle) {}

        public function handle(?string $path = null, bool $seededDefaults = false): void
        {
            $this->calls++;
            ($this->handle)?->__invoke($path);
        }
    };

    app()->instance(BuildAndAnnounceInstallSpecAction::class, $import);

    return $import;
}
