<?php

declare(strict_types=1);

use Capell\Core\Console\Commands\InstallCommand;
use Capell\Core\Data\Install\DeveloperToolingChoiceData;
use Capell\Core\Data\Install\InstallHandoffData;
use Capell\Core\Data\NewUserData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Install\Cli\InstallCacheOptionCatalog;
use Capell\Core\Support\Install\Cli\InstallCacheOptionResolver;
use Capell\Core\Support\Install\Cli\InstallCommandPresenter;
use Capell\Core\Support\Install\Cli\InstallPackageSetComposer;
use Capell\Core\Support\Install\Cli\InstallPostInstallOptionResolver;
use Capell\Core\Support\Install\Cli\InstallUserPrompter;
use Capell\Core\Support\Install\DeveloperToolingInstallationState;
use Capell\Core\Support\Install\InstallSiteName;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Support\Facades\Schema;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

it('parses the force option as a fresh install that skips the confirmation', function (): void {
    expect(callInstallCommandMethod(installCommandForOptions([]), 'freshInstallOptions'))->toBe([false, false])
        ->and(callInstallCommandMethod(installCommandForOptions(['--force' => true]), 'freshInstallOptions'))->toBe([true, true]);
});

it('resolves demo content to one site in the application language', function (): void {
    config([
        'app.locale' => 'cy',
        'app.name' => 'Capell Demo',
    ]);

    expect(callInstallCommandMethod(installCommandForOptions(['--demo' => true]), 'resolveLanguages'))
        ->toBe(['cy'])
        ->and(callInstallCommandMethod(installCommandForOptions(['--demo' => true]), 'resolveSites'))
        ->toBe(['Capell Demo'])
        ->and(callInstallCommandMethod(installCommandForOptions([]), 'resolveLanguages'))
        ->toBe(['cy'])
        ->and(callInstallCommandMethod(installCommandForOptions([]), 'resolveSites'))
        ->toBe(['Capell Demo']);
});

it('builds install intro details from selected command modes', function (): void {
    $presenter = new InstallCommandPresenter;

    expect($presenter->introDetails(
        true,
        false,
        true,
        true,
        true,
    ))->toBe([
        'a fresh database refresh',
        'demo content',
        'a plan-only preview',
        'side effects disabled',
    ])
        ->and($presenter->introDetails(
            true,
            true,
            false,
            false,
            false,
        ))->toBe(['a forced fresh database refresh']);
});

it('renders the install handoff details in their established order', function (): void {
    $buffer = new BufferedOutput;
    $output = new OutputStyle(new ArrayInput([]), $buffer);

    (new InstallCommandPresenter)->outputHandoff(
        new InstallHandoffData(
            schemaVersion: 1,
            status: 'completed',
            selectedPackages: ['capell-app/core'],
            outcomes: [
                'migrations' => 'Completed',
                'setup' => 'Completed',
                'doctor' => 'Healthy',
            ],
            urls: [
                'admin' => 'https://example.test/admin',
                'public' => 'https://example.test',
            ],
            firstPage: ['status' => 'editable'],
            warnings: ['Review the admin panel.'],
            nextAction: [
                'label' => 'Open the admin panel',
                'url' => 'https://example.test/admin',
            ],
            publicImpact: [
                'summary' => 'The public site is ready.',
                'accountConnection' => 'not_required',
                'telemetrySubmission' => 'not_performed',
            ],
            tips: [
                ['key' => 'sign_in', 'label' => 'Sign in', 'detail' => 'https://example.test/admin as ben@example.test'],
                ['key' => 'first_page', 'label' => 'Your site', 'detail' => 'Edit it under Admin → Pages.'],
            ],
        ),
        true,
        $output,
        new Factory($output),
    );

    $renderedHandoff = $buffer->fetch();
    $headerPosition = strpos($renderedHandoff, 'Installation complete');
    $packagesPosition = strpos($renderedHandoff, 'Selected packages');
    $migrationsPosition = strpos($renderedHandoff, 'Migrations');
    $tipsPosition = strpos($renderedHandoff, 'Next steps');
    $signInPosition = strpos($renderedHandoff, '1. Sign in');
    $nextPosition = strpos($renderedHandoff, 'Next: Open the admin panel');
    $privacyPosition = strpos($renderedHandoff, 'No Capell account connection or telemetry identity submission is required for this handoff.');
    $writtenPosition = strpos($renderedHandoff, 'Machine-readable install handoff written.');

    expect($headerPosition)->toBeInt()
        ->and($packagesPosition)->toBeInt()
        ->and($migrationsPosition)->toBeInt()
        ->and($privacyPosition)->toBeInt()
        ->and($writtenPosition)->toBeInt()
        ->and($headerPosition)->toBeLessThan($packagesPosition)
        ->and($packagesPosition)->toBeLessThan($migrationsPosition)
        ->and($tipsPosition)->toBeInt()
        ->and($signInPosition)->toBeInt()
        ->and($nextPosition)->toBeInt()
        ->and($renderedHandoff)->toContain('ben@example.test', '2. Your site', 'Review the admin panel.')
        ->and($migrationsPosition)->toBeLessThan($tipsPosition)
        ->and($tipsPosition)->toBeLessThan($signInPosition)
        ->and($signInPosition)->toBeLessThan($nextPosition)
        ->and($nextPosition)->toBeLessThan($privacyPosition)
        ->and($privacyPosition)->toBeLessThan($writtenPosition);
});

it('omits the what-next block when the handoff carries no tips', function (): void {
    $buffer = new BufferedOutput;
    $output = new OutputStyle(new ArrayInput([]), $buffer);

    (new InstallCommandPresenter)->outputHandoff(
        new InstallHandoffData(
            schemaVersion: 1,
            status: 'incomplete',
            selectedPackages: [],
            outcomes: ['migrations' => 'incomplete', 'setup' => 'incomplete', 'doctor' => 'unknown'],
            urls: ['admin' => null, 'public' => 'https://example.test'],
            firstPage: ['status' => 'unavailable'],
            warnings: [],
            nextAction: ['label' => 'Review installation', 'url' => 'https://example.test/docs'],
            publicImpact: ['summary' => 'Incomplete.', 'accountConnection' => 'not_required', 'telemetrySubmission' => 'not_performed'],
        ),
        false,
        $output,
        new Factory($output),
    );

    expect($buffer->fetch())->not->toContain('Next steps');
});

it('uses cache defaults that exist for the current application', function (): void {
    $resolver = new InstallCacheOptionResolver;

    expect(InstallCacheOptionCatalog::baseOptions())->toHaveKeys(['all', 'page', 'config', 'views'])
        ->and(InstallCacheOptionCatalog::defaultKeys())->toContain('page', 'config', 'views', 'admin')
        ->and($resolver->defaultKeys([
            'page' => 'Page cache',
            'views' => 'Views cache',
        ]))->toBe(['page', 'views'])
        ->and($resolver->resolve(true, false, fn (): bool => false))->toBe(['all'])
        ->and($resolver->resolve(false, true, fn (): bool => false))->toBe(['all']);
});

it('creates an administrator with a generated password from --admin-email and rejects an invalid email', function (): void {
    $prompter = installUserPrompterForOptions(['--admin-email' => 'jo.bloggs@example.test']);
    $newUser = requiredInstallNewUser($prompter->newUserFromAdminEmail('  jo.bloggs@example.test  '));
    $otherUser = requiredInstallNewUser(installUserPrompterForOptions([])->newUserFromAdminEmail('jo.bloggs@example.test'));

    expect($newUser->email)->toBe('jo.bloggs@example.test')
        ->and($newUser->name)->toBe('Jo Bloggs')
        ->and(strlen($newUser->password))->toBeGreaterThanOrEqual(32)
        ->and($otherUser->password)->not->toBe($newUser->password);

    expect(fn (): ?NewUserData => installUserPrompterForOptions([])->newUserFromAdminEmail('not-an-email'))
        ->toThrow(InvalidArgumentException::class, 'Pass a valid email address with --admin-email.');
});

it('uses installer configuration for the first user when no --admin-email is given', function (): void {
    config([
        'capell-installer.admin_user' => [
            'name' => 'Configured Admin',
            'email' => 'configured@example.test',
            'password' => 'configured-password',
        ],
        'app.url' => 'https://capell.example.test',
    ]);

    $command = installCommandForOptions([]);
    $configuredUser = requiredInstallNewUser(installUserPrompterForOptions([])->newUserFromAdminEmail(null));

    expect($configuredUser)->toBeInstanceOf(NewUserData::class)
        ->and($configuredUser->name)->toBe('Configured Admin')
        ->and($configuredUser->email)->toBe('configured@example.test')
        ->and($configuredUser->password)->toBe('configured-password')
        ->and(callInstallCommandMethod($command, 'defaultSiteUrl'))->toBe('https://capell.example.test')
        ->and(callInstallCommandMethod($command, 'stringConfigValue', '  trimmed  '))->toBe('trimmed')
        ->and(callInstallCommandMethod($command, 'stringConfigValue', ['not' => 'a string']))->toBe('');
});

it('resolves non-interactive fresh demo defaults without prompting', function (): void {
    config([
        'app.locale' => 'cy',
        'app.name' => 'Capell Demo',
    ]);

    app()->instance(DeveloperToolingInstallationState::class, new class(false) extends DeveloperToolingInstallationState
    {
        public function __construct(private readonly bool $installed) {}

        public function isInstalled(): bool
        {
            return $this->installed;
        }
    });

    $freshDemoCommand = installCommandForOptions([
        '--force' => true,
        '--demo' => true,
    ]);
    $explicitDemoCommand = installCommandForOptions([
        '--force' => true,
        '--demo' => true,
        '--url' => 'https://example.test',
    ]);
    $allPackagesCommand = installCommandForOptions([
        '--packages' => 'all',
    ]);

    expect(callInstallCommandMethod($freshDemoCommand, 'shouldUseFreshDemoDefaults'))->toBeTrue()
        ->and(callInstallCommandMethod($freshDemoCommand, 'shouldUseFreshDemoPackageDefaults'))->toBeTrue()
        ->and(callInstallCommandMethod($freshDemoCommand, 'shouldInstallAllPackages'))->toBeTrue()
        ->and(callInstallCommandMethod($freshDemoCommand, 'shouldIncludeDemoPackagesAfterSelection'))->toBeTrue()
        ->and(developerToolingChoiceForOptions()->installDeveloperTooling)->toBeFalse()
        ->and(developerToolingChoiceForOptions()->configureBoostDeveloperTooling)->toBeFalse()
        ->and(callInstallCommandMethod($freshDemoCommand, 'resolveLanguages'))->toBe(['cy'])
        ->and(callInstallCommandMethod($freshDemoCommand, 'resolveSites'))->toBe(['Capell Demo'])
        ->and(callInstallCommandMethod($explicitDemoCommand, 'shouldUseFreshDemoDefaults'))->toBeFalse()
        ->and(callInstallCommandMethod($allPackagesCommand, 'shouldInstallAllPackages'))->toBeTrue();
});

it('requires missing foundation packages when --packages=all is given', function (): void {
    CapellCore::clearPackages();

    $command = installCommandForOptions([
        '--packages' => 'all',
    ]);

    expect(callInstallCommandMethod($command, 'installTimePackageNamesFromSelection'))
        ->toBe([
            'capell-app/admin',
            'capell-app/frontend',
            'capell-app/marketplace',
        ]);
});

it('covers non-interactive install command branch decisions and manual-change reporting', function (): void {
    app()->instance(DeveloperToolingInstallationState::class, new class(true) extends DeveloperToolingInstallationState
    {
        public function __construct(private readonly bool $installed) {}

        public function isInstalled(): bool
        {
            return $this->installed;
        }
    });

    $allPackagesCommand = installCommandForOptions([
        '--packages' => 'all',
    ]);
    $invalidThemeCommand = installCommandForOptions([
        '--theme' => 'missing-theme',
    ]);

    expect(callInstallCommandMethod($allPackagesCommand, 'shouldIncludeDemoPackagesAfterSelection'))->toBeTrue()
        ->and(developerToolingChoiceForOptions()->installDeveloperTooling)->toBeTrue()
        ->and(developerToolingChoiceForOptions()->configureBoostDeveloperTooling)->toBeFalse()
        ->and(callInstallCommandMethod($invalidThemeCommand, 'resolveThemeSelection'))->toBe([null, SymfonyCommand::FAILURE])
        ->and(resolve(InstallPackageSetComposer::class)->formatThemeCandidatesForConsole([
            'none' => 'No starter theme',
            'foundation' => 'Foundation Theme',
        ]))->toBe('none (No starter theme), foundation (Foundation Theme)');

    $command = installCommandForOptions([]);
    $buffer = new BufferedOutput;
    $outputProperty = new ReflectionProperty($command, 'output');
    $outputProperty->setValue($command, new OutputStyle(new ArrayInput([], $command->getDefinition()), $buffer));

    callInstallCommandMethod($command, 'recordManualInstallChange', 'Set CAPELL_FRONTEND_REGISTER_HOME_ROUTE=false in .env. permission denied');
    callInstallCommandMethod($command, 'recordManualInstallChange', 'Review app/Providers/Filament/AdminPanelProvider.php.');
    callInstallCommandMethod($command, 'recordManualInstallChange', 'Review app/Providers/Filament/AdminPanelProvider.php.');
    $command->reportManualChanges();

    $output = $buffer->fetch();

    expect($output)->toContain('Manual install changes required')
        ->and($output)->toContain('Set CAPELL_FRONTEND_REGISTER_HOME_ROUTE=false in .env. permission denied')
        ->and(substr_count($output, 'Review app/Providers/Filament/AdminPanelProvider.php.'))->toBe(1);
});

it('fails existing-user resolution when the application user table is missing', function (): void {
    $userTable = (new User)->getTable();

    Schema::drop($userTable);

    expect(installUserPrompterForOptions([])->resolveUserInput('missing@example.test', null, false, false))
        ->toBe([null, null, SymfonyCommand::FAILURE]);
});

it('uses the install command non-interactive fallback before prompting for an admin user', function (): void {
    $userTable = (new User)->getTable();

    Schema::drop($userTable);

    expect(fn (): array => installUserPrompterForOptions([])->resolveUserInput(null, null, false, false))
        ->toThrow(
            RuntimeException::class,
            'Admin user is required in non-interactive mode. Pass --admin-email=<email>.',
        );
});

it('resolves the fresh demo administrator without interactive prompts or a known password', function (): void {
    $freshDemoUser = installUserPrompterForOptions([])->resolveUserInput(null, null, true, true);

    expect($freshDemoUser[0])->toBeNull()
        ->and($freshDemoUser[1])->toBeInstanceOf(NewUserData::class)
        ->and(requiredInstallNewUser($freshDemoUser[1])->email)->toBe('admin@example.test')
        ->and(requiredInstallNewUser($freshDemoUser[1])->password)->not->toBe('password')
        ->and($freshDemoUser[2])->toBeNull();
});

it('normalises list options and exposes installer package options', function (): void {
    $command = installCommandForOptions([
        '--packages' => ' capell-app/admin, ,capell-app/frontend ',
    ]);

    expect(callInstallCommandMethod($command, 'parseListOption', 'packages'))->toBe(['capell-app/admin', 'capell-app/frontend'])
        ->and(callInstallCommandMethod(installCommandForOptions(['--packages' => ' , ']), 'parseListOption', 'packages'))->toBeNull()
        ->and(callInstallCommandMethod($command, 'installerPackageName'))->toBe('capell-app/installer')
        ->and(InstallCacheOptionCatalog::optionalOptions())->toHaveKeys([
            'admin',
            'components',
            'widgets',
            'configurators',
            'filament-components',
        ]);
});

it('validates existing admin user selections before install input is built', function (): void {
    $user = User::factory()->createOne([
        'name' => 'Install Admin',
        'email' => 'install-admin@example.test',
    ]);
    $prompter = installUserPrompterForOptions([]);
    $userTable = (new User)->getTable();

    expect($prompter->existingUserOptions(User::class, 'Install'))->toBe([
        $user->getKey() => 'Install Admin <install-admin@example.test>',
    ])
        ->and($prompter->validateInstallUserSelection('__create_admin_user__', $userTable))->toBeNull()
        ->and($prompter->validateInstallUserSelection('not-a-user-id', $userTable))
        ->toBe('Select an existing user or create a new admin user.')
        ->and($prompter->validateInstallUserSelection((string) $user->getKey(), $userTable))->toBeNull()
        ->and($prompter->validateInstallUserSelection((string) ($user->getKey() + 1000), $userTable))
        ->toBe('The selected user does not exist.');

    Schema::drop($userTable);

    expect($prompter->validateInstallUserSelection((string) $user->getKey(), $userTable))
        ->toBe('The selected user does not exist.');
});

it('ignores incomplete installer admin user config', function (): void {
    config([
        'capell-installer.admin_user' => 'not an array',
        'capell.install.admin_user' => [
            'name' => '  ',
            'email' => 'fallback@example.test',
            'password' => 'password',
        ],
    ]);

    expect(installUserPrompterForOptions([])->newUserFromAdminEmail(null))->toBeNull();
});

/**
 * @param  array<string, mixed>  $options
 */
function installCommandForOptions(array $options, bool $interactive = false): InstallCommand
{
    $command = new InstallCommand;
    $command->setLaravel(app());

    $input = new ArrayInput($options, $command->getDefinition());
    $input->setInteractive($interactive);

    $inputProperty = new ReflectionProperty($command, 'input');
    $inputProperty->setValue($command, $input);

    $outputProperty = new ReflectionProperty($command, 'output');
    $outputProperty->setValue($command, new BufferedOutput);

    return $command;
}

it('offers the php artisan serve address as the default first site URL when APP_URL is empty', function (): void {
    app()->detectEnvironment(fn (): string => 'local');
    config(['app.url' => '']);
    $fallback = new ReflectionProperty(Prompt::class, 'shouldFallback');
    $previousFallback = $fallback->getValue();
    Prompt::fake([Key::ENTER]);
    $fallback->setValue(null, false);
    try {
        expect(callInstallCommandMethod(installCommandForOptions([], true), 'resolveSiteUrl'))
            ->toBe('http://localhost:8000');
    } finally {
        $fallback->setValue(null, $previousFallback);
    }
});

it('asks for the first site URL and preserves its port and path', function (): void {
    config(['app.url' => 'https://placeholder.test']);
    // fallbackWhen(false) cannot undo Laravel's sticky fallback flag.
    $fallback = new ReflectionProperty(Prompt::class, 'shouldFallback');
    $previousFallback = $fallback->getValue();
    Prompt::fake([...array_fill(0, 30, Key::BACKSPACE), 'https://example.test:8443/blog', Key::ENTER]);
    $fallback->setValue(null, false);
    try {
        expect(callInstallCommandMethod(installCommandForOptions([], true), 'resolveSiteUrl'))
            ->toBe('https://example.test:8443/blog');
        Prompt::assertStrippedOutputContains("What is the site's address?");
    } finally {
        $fallback->setValue(null, $previousFallback);
    }
});

it('uses an explicit site URL and keeps plan and unattended runs free of URL prompts', function (): void {
    config(['app.url' => 'https://default.test:8080/base']);
    expect(callInstallCommandMethod(installCommandForOptions(['--url' => 'https://example.test:8443/blog'], true), 'resolveSiteUrl'))->toBe('https://example.test:8443/blog')
        ->and(callInstallCommandMethod(installCommandForOptions([], false), 'resolveSiteUrl'))->toBe('https://default.test:8080/base')
        ->and(callInstallCommandMethod(installCommandForOptions(['--plan' => true], true), 'resolveSiteUrl'))->toBe('https://default.test:8080/base');
});

/**
 * @param  array<string, mixed>  $options
 */
function installUserPrompterForOptions(array $options, bool $interactive = false): InstallUserPrompter
{
    return callInstallCommandMethod(installCommandForOptions($options, $interactive), 'userPrompter');
}

function requiredInstallNewUser(?NewUserData $newUser): NewUserData
{
    throw_if(! $newUser instanceof NewUserData, RuntimeException::class, 'Expected installer user data.');

    return $newUser;
}

function callInstallCommandMethod(InstallCommand $command, string $method, mixed ...$arguments): mixed
{
    $reflectionMethod = new ReflectionMethod($command, $method);

    return $reflectionMethod->invoke($command, ...$arguments);
}

function developerToolingChoiceForOptions(): DeveloperToolingChoiceData
{
    return resolve(InstallPostInstallOptionResolver::class)->resolveDeveloperToolingChoiceForPlan(
        developerToolingRequested: false,
        skipBoostInstall: false,
        developerToolingInstalled: resolve(DeveloperToolingInstallationState::class)->isInstalled(),
    );
}

it('refuses the known demo administrator credentials in production', function (): void {
    $safe = new NewUserData(name: 'Operator', email: 'admin@example.test', password: 'unique-password');
    $known = new NewUserData(name: 'Operator', email: 'ADMIN@example.test', password: 'password');

    app()->detectEnvironment(fn (): string => 'production');

    try {
        expect(callInstallCommandMethod(installCommandForOptions([]), 'administratorCredentialsAreSafe', $safe))->toBeTrue()
            ->and(callInstallCommandMethod(installCommandForOptions([]), 'administratorCredentialsAreSafe', $known))->toBeFalse();
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

it('accepts Enter at the final installation review and still honours an explicit No', function (array $keys, bool $expected): void {
    $fallback = new ReflectionProperty(Prompt::class, 'shouldFallback');
    $previousFallback = $fallback->getValue();
    Prompt::fake($keys);
    $fallback->setValue(null, false);
    try {
        expect(callInstallCommandMethod(installCommandForOptions([], true), 'confirmInstallReview'))->toBe($expected);
    } finally {
        $fallback->setValue(null, $previousFallback);
    }
})->with([
    'Enter accepts Yes' => [[Key::ENTER], true],
    'No cancels' => [['n', Key::ENTER], false],
]);

it('rejects site addresses that cannot be persisted as a site origin and path', function (string $url): void {
    expect(fn (): mixed => callInstallCommandMethod(installCommandForOptions(['--url' => $url]), 'resolveSiteUrl'))
        ->toThrow(InvalidArgumentException::class, 'absolute HTTP or HTTPS');
})->with(['example.test/blog', 'ftp://example.test/blog', 'https://', 'https://example.test:99999', 'https://invalid host.test']);

it('ends the default install with the single install confirmation and honours No', function (array $keys, bool $expected): void {
    $command = installCommandForOptions([], true);
    new ReflectionProperty(InstallCommand::class, 'basicInstall')->setValue($command, true);
    $fallback = new ReflectionProperty(Prompt::class, 'shouldFallback');
    $previousFallback = $fallback->getValue();
    Prompt::fake($keys);
    $fallback->setValue(null, false);
    try {
        expect(callInstallCommandMethod($command, 'reviewInstallation'))->toBe($expected);
        Prompt::assertStrippedOutputContains('Install Capell with these settings?');
        Prompt::assertStrippedOutputDoesntContain('Confirm your installation settings');
    } finally {
        $fallback->setValue(null, $previousFallback);
    }
})->with(['Enter confirms' => [[Key::ENTER], true], 'No cancels' => [['n', Key::ENTER], false]]);

it('keeps explicitly empty package selections out of the basic defaults', function (): void {
    expect(callInstallCommandMethod(installCommandForOptions(['--packages' => ''], true), 'usesBasicInstall'))->toBeFalse();
});

it('asks the interactive default install for the site name and offers the application name', function (): void {
    config(['app.name' => 'Acme Publishing']);
    $command = installCommandForOptions([], true);
    new ReflectionProperty(InstallCommand::class, 'basicInstall')->setValue($command, true);
    $fallback = new ReflectionProperty(Prompt::class, 'shouldFallback');
    $previousFallback = $fallback->getValue();
    Prompt::fake([Key::ENTER]);
    $fallback->setValue(null, false);
    try {
        expect(callInstallCommandMethod($command, 'resolveSiteName'))->toBe('Acme Publishing');
        Prompt::assertStrippedOutputContains('What is the site called?');
    } finally {
        $fallback->setValue(null, $previousFallback);
    }
});

it('offers Capell as the site name in a stock Laravel app', function (): void {
    config(['app.name' => 'Laravel']);

    expect(InstallSiteName::fallback())->toBe('Capell');
});

it('uses an explicit site name and leaves plan and unattended runs free of name prompts', function (): void {
    $basic = installCommandForOptions(['--site-name' => '  Hartley Dental  '], true);
    new ReflectionProperty(InstallCommand::class, 'basicInstall')->setValue($basic, true);

    expect(callInstallCommandMethod($basic, 'resolveSiteName'))->toBe('Hartley Dental')
        ->and(callInstallCommandMethod(installCommandForOptions([], false), 'resolveSiteName'))->toBeNull()
        ->and(callInstallCommandMethod(installCommandForOptions(['--plan' => true], true), 'resolveSiteName'))->toBeNull();
});

it('rejects site names that cannot be stored', function (string $name, string $message): void {
    expect(fn (): mixed => callInstallCommandMethod(installCommandForOptions(['--site-name' => $name]), 'resolveSiteName'))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'too long' => [str_repeat('a', 256), '255 characters or fewer'],
]);
