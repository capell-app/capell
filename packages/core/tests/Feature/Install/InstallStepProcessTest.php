<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\RunInstallAction;
use Capell\Core\Contracts\InstallStepRunner;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Data\NewUserData;
use Capell\Core\Exceptions\InstallOutOfMemoryException;
use Capell\Core\Exceptions\InstallStepCutOffException;
use Capell\Core\Exceptions\InstallStepFailedException;
use Capell\Core\Models\Site;
use Capell\Core\Support\Install\FreshProcessInstallStepRunner;
use Capell\Core\Support\Install\InstallClosingWork;
use Capell\Core\Support\Install\InstallHelp;
use Capell\Core\Support\Install\InstallMemory;
use Capell\Core\Support\Install\InstallPatchConfirmation;
use Capell\Core\Support\Install\InstallPatchContext;
use Capell\Core\Support\Install\InstallPatchRegistry;
use Capell\Core\Support\Install\InstallPlan;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\InstallStepExecutor;
use Capell\Core\Support\Install\InstallStepMessage;
use Capell\Core\Support\Patching\Patch;
use Capell\Core\Support\Patching\PatchStatus;
use Capell\Core\Support\Process\PhpMemoryLimit;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\Support\Process\RuntimeBinaryResolver;
use Capell\Core\Tests\Feature\Commands\Fixtures\TestInstallCommand;
use Composer\Autoload\ClassLoader;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/** Stands in for the step's process: runs the given PHP code and keeps what it was started with. */
function standInForStepProcess(string $code): ProcessFactoryInterface
{
    return new class($code) implements ProcessFactoryInterface
    {
        /** @var list<string> */
        public array $command = [];

        /** @var array<string, string|false> */
        public array $environment = [];

        public function __construct(private readonly string $code) {}

        public function make(array|string $command, ?string $cwd = null, ?array $environment = null): Process
        {
            $this->command = (array) $command;
            $this->environment = $environment ?? [];

            return new Process([PHP_BINARY, '-d', 'memory_limit=16M', '-r', $this->code], $cwd);
        }
    };
}

function rememberingReporter(): ProgressReporter
{
    return new class implements ProgressReporter
    {
        /** @var list<string> */
        public array $lines = [];

        public function step(string $label): void
        {
            $this->lines[] = $label;
        }

        public function report(string $line): void
        {
            $this->lines[] = $line;
        }

        public function error(string $line): void
        {
            $this->lines[] = $line;
        }
    };
}

function stepInput(): InstallInputData
{
    return new InstallInputData(
        siteUrl: 'https://steps.example.test',
        packages: [],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
        newUser: new NewUserData('Owner', 'owner@example.test', 'a-secret-password'),
        initialInstallation: true,
    );
}

function stepRunner(ProcessFactoryInterface $processes): FreshProcessInstallStepRunner
{
    return new FreshProcessInstallStepRunner($processes, new RuntimeBinaryResolver);
}

function composerAutoloadFile(): string
{
    return dirname((string) new ReflectionClass(ClassLoader::class)->getFileName(), 2) . '/autoload.php';
}

beforeEach(function (): void {
    InstallRunState::completeClosingWork();
    InstallRunState::clearStoppedStep();
});

afterEach(function (): void {
    InstallRunState::stopFollowingOwnWrites();
    InstallRunState::completeClosingWork();
    InstallRunState::clearStoppedStep();
});

it('takes over what a step found out and shows its progress', function (): void {
    $progress = new InstallStepMessage(InstallStepMessage::REPORT, ['text' => 'Half way']);
    $finished = new InstallStepMessage(InstallStepMessage::FINISHED, [
        'plan' => [['key' => 'resolve-user', 'label' => 'Account'], ['key' => 'install-package:acme/new', 'label' => 'Install New']],
        'resolvedUserId' => 7,
        'doctorWarnings' => [['message' => 'Look at this', 'count' => 2]],
    ]);
    $reporter = rememberingReporter();
    $state = new InstallRunState(stepInput(), $reporter);
    $processes = standInForStepProcess('echo ' . var_export($progress->toLine() . "\n" . $finished->toLine() . "\n", true) . ';');

    $plan = stepRunner($processes)->run('resolve-user', $state, [['key' => 'resolve-user', 'label' => 'Account']], []);

    expect(array_column($plan, 'key'))->toBe(['resolve-user', 'install-package:acme/new'])
        ->and($state->resolvedUserId())->toBe(7)
        ->and($state->doctorWarnings)->toBe([['message' => 'Look at this', 'count' => 2]])
        ->and($reporter->lines)->toContain('Half way');
});

it('never puts the new password where others on the machine can read it', function (): void {
    $processes = standInForStepProcess('echo ' . var_export(new InstallStepMessage(InstallStepMessage::FINISHED)->toLine(), true) . ';');

    stepRunner($processes)->run('resolve-user', new InstallRunState(stepInput(), rememberingReporter()), [], []);

    expect($processes->command)->not->toBeEmpty()
        ->and(implode(' ', $processes->command))->not->toContain('a-secret-password');
});

it('says that memory ran out, and where, when PHP stops a step', function (): void {
    $state = new InstallRunState(stepInput(), rememberingReporter(), resumeCommand: 'php artisan capell:install --site-type=blog');
    $run = fn (): array => stepRunner(standInForStepProcess('$x = []; while (true) { $x[] = str_repeat("x", 4096); }'))
        ->run('clear-caches', $state, [['key' => 'clear-caches', 'label' => 'Clear caches']], []);

    expect($run)->toThrow(InstallOutOfMemoryException::class, 'Clear caches')
        ->and(InstallRunState::stoppedStep()?->key)->toBe('clear-caches');
});

it('gives the reason of a step that failed', function (): void {
    $failed = new InstallStepMessage(InstallStepMessage::FAILED, ['text' => 'The mail server said no.']);

    expect(fn (): array => stepRunner(standInForStepProcess('echo ' . var_export($failed->toLine(), true) . ';'))
        ->run('clear-caches', new InstallRunState(stepInput(), rememberingReporter()), [], []))
        ->toThrow(InstallStepFailedException::class, 'The mail server said no.');
});

it('does not take a step that ended without a word for a finished one', function (): void {
    expect(fn (): array => stepRunner(standInForStepProcess(''))
        ->run('clear-caches', new InstallRunState(stepInput(), rememberingReporter()), [], []))
        ->toThrow(RuntimeException::class);
});

it('notes where the installation stopped when the system stops a step', function (): void {
    $run = fn (): array => stepRunner(standInForStepProcess('posix_kill(getmypid(), 9);'))
        ->run('clear-caches', new InstallRunState(stepInput(), rememberingReporter()), [['key' => 'clear-caches', 'label' => 'Clear caches']], []);

    expect($run)->toThrow(InstallStepCutOffException::class, 'Clear caches')
        ->and(InstallRunState::stoppedStep()?->key)->toBe('clear-caches');
})->skip(! function_exists('posix_kill'), 'This PHP cannot send signals.');

it('offers a command that repeats the installation with more memory', function (): void {
    $command = InstallMemory::command("php artisan capell:install '--site-type=blog'");

    expect($command)->toMatch('/^php -d memory_limit=\d+M artisan capell:install /')->toContain("'--site-type=blog'");
});

it('hands on the memory a person gave the installer, and leaves everything else to php.ini', function (): void {
    $run = static function (string ...$given): array {
        $code = 'require $argv[1]; ini_set("memory_limit", "999M"); echo json_encode(' . PhpMemoryLimit::class . '::arguments());';
        $process = new Process([PHP_BINARY, ...$given, '-r', $code, composerAutoloadFile()]);

        $printed = $process->mustRun()->getOutput();
        // PHP may print a notice of its own first; the answer is the last line.
        $answer = json_decode((string) last(explode("\n", trim($printed))), true);

        return is_array($answer) ? $answer : throw new RuntimeException('No answer in: ' . $printed . $process->getErrorOutput());
    };

    expect($run())->toBe([])
        ->and($run('-d', 'memory_limit=321M'))->toBe(['-d', 'memory_limit=321M']);
});

it('ends with what to do when PHP stops the installer itself', function (): void {
    $run = static function (string $how): Process {
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=48M', '-d', 'opcache.enable_cli=0', __DIR__ . '/Fixtures/run-out-of-memory.php', composerAutoloadFile(), $how]);
        $process->run();

        return $process;
    };

    $stopped = $run('run-out');
    $lines = array_values(array_filter(array_map(trim(...), explode("\n", $stopped->getErrorOutput()))));

    expect($stopped->getExitCode())->not->toBe(0)
        ->and(end($lines))->toContain('php -d memory_limit=')->toContain('--site-type=blog')
        ->and($stopped->getErrorOutput())->toContain(InstallHelp::formUrl())
        ->and($run('finish')->getErrorOutput())->not->toContain('memory_limit');
});

it('recognises its own half-finished work after it was cut off, and still refuses what others changed', function (): void {
    InstallRunState::rememberInitialInstallation(true);
    InstallRunState::followOwnWrites();
    $site = Site::factory()->create();
    // Cut off here: the step never came to its end.

    expect(InstallRunState::hasPendingInitialInstallation())->toBeTrue();
    InstallRunState::rememberInitialInstallation(true);

    InstallRunState::stopFollowingOwnWrites();
    $site->newQuery()->whereKey($site->getKey())->toBase()->update(['updated_at' => '2001-01-01 00:00:00']);

    expect(InstallRunState::hasPendingInitialInstallation())->toBeFalse()
        ->and(fn () => InstallRunState::rememberInitialInstallation(true))->toThrow(RuntimeException::class);
});

it('repeats no finished package work with the same answers, and all of it with others', function (): void {
    $input = stepInput();
    InstallRunState::rememberInitialInstallation(true);
    foreach ([InstallPlan::STEP_CLEAR_CACHES, 'install-package:acme/one', 'setup-package:acme/one'] as $step) {
        InstallRunState::recordCompletedStep($step, $input);
    }

    $other = InstallInputData::from([...$input->toArray(), 'selectedThemeKey' => 'another']);

    expect(InstallRunState::stepsAlreadyCompleted($input))->toBe(['install-package:acme/one', 'setup-package:acme/one'])
        ->and(InstallRunState::stepsAlreadyCompleted($other))->toBe([]);

    Site::factory()->create();

    expect(InstallRunState::stepsAlreadyCompleted($input))->toBe([]);
});

it('goes on with the closing work when it was cut off after the last step', function (): void {
    $input = stepInput();
    InstallRunState::rememberInitialInstallation(true);
    InstallRunState::rememberNewAdministrator('owner@example.test');
    InstallRunState::completeInitialInstallation(closingWorkFollows: true);
    InstallRunState::recordCompletedStep(InstallPlan::STEP_MARK_CORE_INSTALLED, $input);

    expect(InstallRunState::awaitsClosingWork())->toBeTrue()
        ->and(InstallRunState::newAdministratorAwaitsLink('owner@example.test'))->toBeTrue()
        ->and(InstallRunState::stepsAlreadyCompleted($input))->toContain(InstallPlan::STEP_MARK_CORE_INSTALLED);

    InstallRunState::completeClosingWork();

    expect(InstallRunState::awaitsClosingWork())->toBeFalse()
        ->and(InstallRunState::newAdministratorAwaitsLink('owner@example.test'))->toBeFalse();
});

it('forgets what an earlier run finished when a person has everything deleted', function (bool $closing): void {
    $input = stepInput();
    InstallRunState::rememberInitialInstallation(true);
    if ($closing) {
        InstallRunState::completeInitialInstallation(closingWorkFollows: true);
    }

    InstallRunState::recordCompletedStep('install-package:acme/one', $input);
    expect(InstallRunState::stepsAlreadyCompleted($input))->toBe(['install-package:acme/one']);

    InstallRunState::startAgain(true);

    expect(InstallRunState::stepsAlreadyCompleted($input))->toBe([]);
})->with(['cut off at a step' => false, 'cut off after the last step' => true]);

it('repeats finished package work only when a person has everything deleted', function (bool $everythingDeleted): void {
    $input = InstallInputData::from([...stepInput()->toArray(), 'freshInstall' => $everythingDeleted]);
    InstallRunState::rememberInitialInstallation(true);
    InstallRunState::recordCompletedStep('install-package:acme/one', $input);
    $runner = new class implements InstallStepRunner
    {
        /** @var list<string> */
        public array $ran = [];

        #[Override]
        public function run(string $stepKey, InstallRunState $state, array $plan, array $completedSteps): array
        {
            $this->ran[] = $stepKey;

            return in_array('install-package:acme/one', array_column($plan, 'key'), true)
                ? $plan
                : [...$plan, ['key' => 'install-package:acme/one', 'label' => 'Install One']];
        }

        #[Override]
        public function close(string $work, InstallInputData $inputData, ProgressReporter $reporter, array $options = []): ?array
        {
            return null;
        }
    };
    app()->instance(InstallStepRunner::class, $runner);

    resolve(RunInstallAction::class)->runWithResult($input, rememberingReporter());

    expect(in_array('install-package:acme/one', $runner->ran, true))->toBe($everythingDeleted);
})->with(['with --force' => true, 'without --force' => false]);

it('lets a person start again with everything deleted after somebody else changed the database', function (): void {
    InstallRunState::rememberInitialInstallation(true);
    Site::factory()->create();
    expect(fn () => InstallRunState::rememberInitialInstallation(true))->toThrow(RuntimeException::class);

    InstallRunState::startAgain(true);
    InstallRunState::rememberInitialInstallation(true);

    expect(InstallRunState::hasPendingInitialInstallation())->toBeTrue();
});

it('refuses a second installation while one is at work, and admits it afterwards', function (): void {
    $ran = 0;
    $install = static function () use (&$ran): void {
        $ran++;
    };

    InstallRunState::alone(static function () use ($install): void {
        expect(static fn () => InstallRunState::alone($install))->toThrow(RuntimeException::class);
    });
    InstallRunState::alone($install);

    expect($ran)->toBe(1);
});

it('keeps a second install command away from what the first one noted', function (): void {
    InstallRunState::rememberInitialInstallation(true);
    InstallRunState::rememberNewAdministrator('first@example.test');

    $exitCode = InstallRunState::alone(static fn (): int => Artisan::call('capell:install', [
        '--no-interaction' => true, '--force' => true, '--site-type' => 'blog', '--url' => 'https://example.test', '--admin-email' => 'second@example.test',
    ]));

    expect($exitCode)->not->toBe(0)
        ->and(InstallRunState::newAdministratorAwaitsLink('first@example.test'))->toBeTrue();
});

it('does not take for its own what somebody else changed while a step never got going', function (): void {
    $state = new InstallRunState(InstallInputData::from([...stepInput()->toArray(), 'initialInstallation' => true]), rememberingReporter());
    InstallRunState::rememberInitialInstallation(true);
    Site::factory()->create();

    resolve(InstallStepExecutor::class)->recordInterruption('resolve-user', $state);

    expect(InstallRunState::hasPendingInitialInstallation())->toBeFalse();
});

it('has a step say that memory ran out where PHP writes its errors to a file', function (): void {
    $log = tempnam(sys_get_temp_dir(), 'capell-errors');
    $process = new Process([PHP_BINARY, '-d', 'memory_limit=48M', '-d', 'opcache.enable_cli=0', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $log, __DIR__ . '/Fixtures/run-out-of-memory.php', composerAutoloadFile(), 'step']);
    $process->run();
    unlink($log);

    expect(InstallMemory::ranOut($process->getErrorOutput()))->toBeTrue();
});

it('starts a step that can answer and knows the panel mode, whatever this process was started with', function (): void {
    config(['capell.install.mode' => 'embedded']);
    $processes = standInForStepProcess('echo ' . var_export(new InstallStepMessage(InstallStepMessage::FINISHED)->toLine(), true) . ';');
    $before = $_SERVER;
    $_SERVER = [...$_SERVER, 'SHELL_VERBOSITY' => '-1', 'CAPELL_PANEL_MODE' => 'standalone'];

    try {
        stepRunner($processes)->run('resolve-user', new InstallRunState(stepInput(), rememberingReporter()), [], []);
    } finally {
        $_SERVER = $before;
    }

    expect($processes->environment)->toMatchArray(['SHELL_VERBOSITY' => '0', 'CAPELL_PANEL_MODE' => 'embedded']);
});

it('keeps to the answer a person gave about a change that can only be made after the steps', function (bool $answer): void {
    // The closing work also publishes Filament's files, which this test leaves alone.
    Artisan::registerCommand(new TestInstallCommand('filament:upgrade'));
    $applied = false;
    $patch = Mockery::mock(Patch::class);
    $patch->shouldReceive('probe')->andReturn(PatchStatus::Applicable);
    $patch->shouldReceive('label')->andReturn('Panel theme');
    $patch->shouldReceive('apply')->andReturnUsing(function () use (&$applied): void {
        $applied = true;
    });
    $registry = new InstallPatchRegistry;
    $registry->register(static fn (InstallPatchContext $context): Patch => $patch, new InstallPatchConfirmation(label: 'Use the theme?'), key: 'test.closing-answer');

    app()->instance(InstallPatchRegistry::class, $registry);

    resolve(InstallClosingWork::class)->run(InstallClosingWork::APPLICATION, stepInput(), rememberingReporter(), [
        'interactive' => true,
        'patchAnswers' => ['Use the theme?' => $answer],
    ]);

    expect($applied)->toBe($answer);
})->with(['accepted' => true, 'declined' => false]);

it('reads what Composer has just written, also with OPcache', function (): void {
    if (! function_exists('opcache_invalidate')) {
        $this->markTestSkipped('This PHP has no OPcache.');
    }

    $vendor = sys_get_temp_dir() . '/capell-opcache-' . bin2hex(random_bytes(6));
    File::ensureDirectoryExists($vendor . '/composer');
    File::put($vendor . '/run.php', strtr(<<<'PHP_WRAP'
        <?php
        require AUTOLOAD;
        $map = MAP;
        file_put_contents($map, '<?php return [];');
        touch($map, time() - 60);
        require $map;
        file_put_contents($map, '<?php return ["Acme\\\\" => ["/acme"]];');
        Capell\Core\Support\Composer\ComposerAutoloaderReloader::reload(VENDOR);
        echo json_encode(require $map);
        PHP_WRAP, [
        'AUTOLOAD' => var_export(composerAutoloadFile(), true),
        'MAP' => var_export($vendor . '/composer/autoload_psr4.php', true),
        'VENDOR' => var_export($vendor, true),
    ]));

    try {
        $process = new Process([PHP_BINARY, '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0', $vendor . '/run.php']);
        $process->mustRun();

        expect($process->getOutput())->toContain('acme');
    } finally {
        File::deleteDirectory($vendor);
    }
});
