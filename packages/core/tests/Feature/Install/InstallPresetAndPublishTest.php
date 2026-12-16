<?php

declare(strict_types=1);

use Capell\Core\Actions\GetPluginsAction;
use Capell\Core\Actions\Install\BuildInstallSummaryLinesAction;
use Capell\Core\Actions\Install\ClearCachesAction;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Models\Site;
use Capell\Core\Support\Install\InstallPlan;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\InstallSiteTypes;
use Capell\Core\Support\Install\InstallStepExecutor;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;

/**
 * Runs the real install command with the real executor for the publish, cache and closing steps.
 * Every other step is a no-op, so no package, migration or process side effects happen.
 */
function bindPresetScenarioExecutor(User $author, ?Closure $createContent = null): void
{
    $real = new InstallStepExecutor;

    app()->instance(InstallStepExecutor::class, new class($real, $author, $createContent)
    {
        private bool $created = false;

        public function __construct(private readonly InstallStepExecutor $real, private readonly User $author, private readonly ?Closure $createContent) {}

        public function execute(string $stepKey, InstallRunState $state): InstallRunState
        {
            // The earlier install steps create the site and its pages; the real run is not repeated here.
            if (! $this->created && $this->createContent instanceof Closure) {
                $this->created = true;
                InstallRunState::rememberInitialInstallation($state->inputData->initialInstallation);
                ($this->createContent)();
                InstallRunState::checkpointInitialInstallation();
            }

            if (! in_array($stepKey, [InstallPlan::STEP_CLEAR_CACHES, InstallPlan::STEP_MARK_CORE_INSTALLED], true)) {
                return $state;
            }

            return $this->real->execute($stepKey, $state->setResolvedUser($this->author));
        }
    });
}

/** @param array<string, mixed> $options */
function runPresetScenario(array $options): array
{
    request()->server->set('argv', ['artisan', 'capell:install', ...array_map(
        static fn (string $name, mixed $value): string => $value === true ? $name : $name . '=' . $value,
        array_keys($options),
        $options,
    )]);
    $output = new BufferedOutput;
    $exit = Artisan::call('capell:install', $options, $output);

    return [$exit, $output->fetch()];
}

beforeEach(function (): void {
    InstallRunState::completeInitialInstallation();
    CapellExtension::query()->whereIn('composer_name', ['capell-app/core', 'capell-app/admin'])->delete();
    Site::query()->delete();
    CapellCore::clearExtensionCache();
    InstallRunState::clearStoppedStep();
    useInstallSiteTypes([
        'site' => [
            'label' => 'Hartley site',
            'description' => 'A site for testing.',
            'packages' => ['capell-app/core'],
            'order' => 10,
        ],
    ]);
    GetPluginsAction::mock()->shouldReceive('handle')->andReturn(collect());
    // The Composer dry-run needs the network and the host project's lock file.
    app()->instance(ProcessFactoryInterface::class, new class implements ProcessFactoryInterface
    {
        public function make(array|string $command, ?string $cwd = null, ?array $environment = null): Process
        {
            return new Process([PHP_BINARY, '--version']);
        }
    });
});

afterEach(function (): void {
    InstallRunState::completeInitialInstallation();
    InstallRunState::clearStoppedStep();
    ClearCachesAction::clearFake();
});

/** @return array<string, mixed> */
function presetScenarioOptions(User $author): array
{
    return [
        '--no-interaction' => true,
        '--url' => 'https://hartley.example.test',
        '--site-name' => 'Hartley Dental',
        '--site-type' => 'site',
        '--packages' => 'capell-app/core',
        '--admin-email' => $author->email,
    ];
}

it('names the chosen preset in the closing summary', function (): void {
    $author = User::factory()->createOne();
    bindPresetScenarioExecutor($author);

    [$exit, $output] = runPresetScenario(presetScenarioOptions($author));

    $summary = substr((string) $output, (int) strpos((string) $output, (string) __('capell-core::install.handoff.completed_title')));

    expect($exit)->toBe(0)
        ->and($summary)->toContain((string) __('capell-core::install.handoff.summary.preset'))
        ->toContain('Hartley site')
        ->and(count(explode("\n", trim($summary))))->toBeLessThanOrEqual(BuildInstallSummaryLinesAction::MAX_LINES);
});

it('does not mention a preset in the summary when none was chosen', function (): void {
    $author = User::factory()->createOne();
    bindPresetScenarioExecutor($author);
    $options = presetScenarioOptions($author);
    unset($options['--site-type']);

    [$exit, $output] = runPresetScenario($options);

    expect($exit)->toBe(0)
        ->and($output)->not->toContain((string) __('capell-core::install.handoff.summary.preset'));
});

it('prints a resume command that replays the preset when the install stops', function (): void {
    $author = User::factory()->createOne();
    bindPresetScenarioExecutor($author);
    ClearCachesAction::mock()->shouldReceive('handle')->andThrow(new RuntimeException('Cache store is unreachable.'));

    [$exit, $output] = runPresetScenario(presetScenarioOptions($author));

    expect($exit)->not->toBe(0)
        ->and(InstallRunState::stoppedStep()?->key)->toBe(InstallPlan::STEP_CLEAR_CACHES)
        ->and($output)->toContain("'--site-type=site'");
});

it('names a preselected package the public channel cannot supply instead of skipping it silently', function (): void {
    $author = User::factory()->createOne();
    bindPresetScenarioExecutor($author);
    $siteTypes = resolve(InstallSiteTypes::class)->siteTypes();
    $siteTypes['site']['recommended'] = ['capell-app/preview-only-extension' => 'Only in the preview channel.'];
    useInstallSiteTypes($siteTypes);

    [$exit, $output] = runPresetScenario(presetScenarioOptions($author));

    $skip = (string) __('capell-core::install.skipped.not_in_public_channel', ['package' => 'capell-app/preview-only-extension']);

    expect($exit)->toBe(0)
        ->and($output)->toContain($skip)
        ->and($skip)->toContain('capell:extension-install capell-app/preview-only-extension');
});

it('says nothing about skipped packages when every recommended package is installable', function (): void {
    $author = User::factory()->createOne();
    bindPresetScenarioExecutor($author);
    $siteTypes = resolve(InstallSiteTypes::class)->siteTypes();
    $siteTypes['site']['recommended'] = ['capell-app/core' => 'Always available.'];
    useInstallSiteTypes($siteTypes);

    [$exit, $output] = runPresetScenario(presetScenarioOptions($author));

    expect($exit)->toBe(0)
        ->and($output)->not->toContain('was not installed');
});

it('remembers the chosen suite on the site once the install completes', function (): void {
    $author = User::factory()->createOne();
    $site = null;
    bindPresetScenarioExecutor($author, function () use (&$site): void {
        $site = Site::factory()->default()->create();
    });

    [$exit] = runPresetScenario(presetScenarioOptions($author));

    expect($exit)->toBe(0)
        ->and(data_get($site?->refresh()->meta, 'install_suite'))->toBe('site');
});
