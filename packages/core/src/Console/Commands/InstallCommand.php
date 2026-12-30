<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Actions\Install\BuildInstallFrontendAssetsAction;
use Capell\Core\Actions\Install\BuildInstallHandoffAction;
use Capell\Core\Actions\Install\BuildInstallResumeCommandAction;
use Capell\Core\Actions\Install\BuildInstallReviewAction;
use Capell\Core\Actions\Install\CanCreateInstallAdministratorAction;
use Capell\Core\Actions\Install\EnsureDatabaseExistsAction;
use Capell\Core\Actions\Install\FindTableCollisionsAction;
use Capell\Core\Actions\Install\GenerateSitemapAction;
use Capell\Core\Actions\Install\MakeInstallProgressReporterAction;
use Capell\Core\Actions\Install\OpenInBrowserAction;
use Capell\Core\Actions\Install\OrchestrateInstallAction;
use Capell\Core\Actions\Install\PrepareInstallApplicationAction;
use Capell\Core\Actions\Install\ResolveInstallDemoUrlAction;
use Capell\Core\Actions\Install\ResolveInstallFirstPageStatusAction;
use Capell\Core\Actions\Install\ResolveInstallPresetAction;
use Capell\Core\Actions\Install\ResolveServeCommandAction;
use Capell\Core\Actions\Install\ResolveTableCollisionsAction;
use Capell\Core\Actions\Install\ResolveUserModelInstructionsAction;
use Capell\Core\Actions\Install\RunArtisanCommandAction;
use Capell\Core\Actions\Install\RunInstallPreflightChecksAction;
use Capell\Core\Actions\Install\UpdateInstallAppUrlAction;
use Capell\Core\Actions\Install\WriteInstallHandoffAction;
use Capell\Core\Actions\Install\WriteTableConfigurationAction;
use Capell\Core\Console\Commands\Concerns\DescribesCommandOptions;
use Capell\Core\Console\Commands\Concerns\HasPackageSelection;
use Capell\Core\Console\Commands\Concerns\HoldsInstallReceipts;
use Capell\Core\Console\Commands\Concerns\InstallsIntoEmbeddedPanel;
use Capell\Core\Console\Commands\Concerns\PromptsWithOptionFallback;
use Capell\Core\Contracts\AdminPanelUrlResolver;
use Capell\Core\Contracts\InstallOrchestrationHost;
use Capell\Core\Contracts\InstallStepRunner;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Contracts\StepProgressReporter;
use Capell\Core\Data\Install\DeveloperToolingChoiceData;
use Capell\Core\Data\Install\InstallOrchestrationData;
use Capell\Core\Data\Install\InstallRunResultData;
use Capell\Core\Data\Install\InstallSuiteSelectionData;
use Capell\Core\Data\Install\TableCollisionData;
use Capell\Core\Data\Install\UserModelInstructionsData;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Data\NewUserData;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\InstallSkipReason;
use Capell\Core\Exceptions\InstallAlreadyRunningException;
use Capell\Core\Exceptions\InstallOutOfMemoryException;
use Capell\Core\Exceptions\NonInteractiveInputRequiredException;
use Capell\Core\Exceptions\UnknownInstallPreset;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Install\Cli\DisplayWidthWrapper;
use Capell\Core\Support\Install\Cli\FilamentAdminInstallPreflight;
use Capell\Core\Support\Install\Cli\FreshInstallDefaults;
use Capell\Core\Support\Install\Cli\InstallCacheOptionResolver;
use Capell\Core\Support\Install\Cli\InstallCommandPresenter;
use Capell\Core\Support\Install\Cli\InstallPackageSetComposer;
use Capell\Core\Support\Install\Cli\InstallPostInstallOptionResolver;
use Capell\Core\Support\Install\Cli\InstallSuitePrompter;
use Capell\Core\Support\Install\Cli\InstallUserPrompter;
use Capell\Core\Support\Install\DeveloperToolingInstallationState;
use Capell\Core\Support\Install\InstallClosingWork;
use Capell\Core\Support\Install\InstallHelp;
use Capell\Core\Support\Install\InstallInputFactory;
use Capell\Core\Support\Install\InstallPatchConfirmation;
use Capell\Core\Support\Install\InstallPatchContext;
use Capell\Core\Support\Install\InstallPatchRegistry;
use Capell\Core\Support\Install\InstallPlan;
use Capell\Core\Support\Install\InstallRecommendationRepository;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\InstallSiteName;
use Capell\Core\Support\Install\InstallSiteUrl;
use Capell\Core\Support\Install\OutOfMemoryAdvice;
use Capell\Core\Support\Install\RemembersInstallPatchDecision;
use Capell\Core\Support\Install\ThemePackageCandidates;
use Capell\Core\Support\Install\WelcomeRouteInstaller;
use Capell\Core\Support\Packages\TrustedCorePackages;
use Capell\Core\Support\Patching\PatchStatus;
use Capell\Core\Support\Process\ArtisanSubprocessRunner;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

use Override;
use RuntimeException;
use Spatie\LaravelPackageTools\Commands\Concerns\AskToStarRepoOnGitHub;
use Symfony\Component\Console\Command\Command as CommandAlias;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Terminal;
use Throwable;

class InstallCommand extends Command implements InstallOrchestrationHost
{
    use AskToStarRepoOnGitHub;
    use DescribesCommandOptions;
    use HasPackageSelection;
    use HoldsInstallReceipts;
    use InstallsIntoEmbeddedPanel;
    use PromptsWithOptionFallback;

    private const string SIGN_IN_LINK_COMMAND = 'capell:user';

    private const string SERVE_URL = 'http://localhost:8000';

    private const string SAIL_URL = 'http://localhost';

    private const string HANDOFF_PATH = 'app/capell/install-handoff.json';

    private const string INSTALL_PERMISSIONS_DOC_URL = 'https://docs.capell.app/getting-started/install/#install-time-write-permissions';

    /** @var string */
    protected $signature = 'capell:install
        {--site-type= : Site type to start from: its packages and theme (for example marketing, blog or docs). Add --demo for its sample content}
        {--packages= : Comma-separated package names to install instead of a site type, or all for every catalogue-visible package}
        {--theme= : Theme key to activate when more than one theme is available}
        {--site-name= : Name of the site (defaults to APP_NAME). Guided setup asks for it after you sign in}
        {--url= : Site address, when APP_URL is not the right one. APP_URL is updated to match}
        {--admin-email= : Administrator email. A new account gets a generated password and a one-time sign-in link; an existing account is used as it is}
        {--demo : Add sample content: one site in the application language}
        {--force : Delete all tables and data, then install, without asking. Refused when APP_ENV is production}
        {--plan : Print the install plan and exit without changing anything}
        {--panel= : Install into this existing Filament panel (panel ID, class or provider file) without changing its User model, roles, theme or home page. Needs --admin-email of an existing account}
        {--open : When the install finishes on a local address, start the site and open it in your browser signed in}
    ';

    /** @var string */
    protected $description = 'Install Capell: asks for your email, then sets up everything else. You name the site when you first sign in.';

    /** @var array<int, string> */
    private array $manualInstallChanges = [];

    private int $pagesBeforeInstall = 0;

    private bool $orchestratedFrontendExpected = false;

    /** @var array<int, bool> */
    private array $reviewedPatchChoices = [];

    /**
     * Answers typed at the review prompt, persisted only once the install proceeds.
     *
     * @var array<int, array{patch: RemembersInstallPatchDecision, accepted: bool}>
     */
    private array $promptedPatchDecisions = [];

    /** @var list<string> Suite extensions that are not installed yet and must be downloaded with Composer. */
    private array $suiteDownloadPackages = [];

    /** The chosen suite's theme, offered as the default of the theme question rather than forced. */
    private ?string $suiteThemeKey = null;

    private ?string $resolvedSiteUrl = null;

    private bool $basicInstall = false;

    private ?string $siteName = null;

    private ?string $presetKey = null;

    /** The install suite the run started from, whether it was chosen at the prompt or named with --site-type. */
    private ?string $suiteKey = null;

    private bool $wizardBooted = false;

    private bool $freshConfirmed = false;

    private ?DeveloperToolingChoiceData $toolingChoice = null;

    private ?bool $homepageChoice = null;

    /** @var list<string>|null */
    private ?array $cacheChoices = null;

    private bool $failureExplained = false;

    /** Whether the person stopped the installation themselves, which is no error. */
    private bool $cancelled = false;

    /** What the installation said last about why it stopped, before anything private is taken out. */
    private string $lastError = '';

    /** Where the installation is, when it is not at a step of the plan. */
    private ?string $stage = InstallHelp::BEFORE_FIRST_STEP;

    private ?ProgressReporter $installReporter = null;

    /** The new administrator whose password the install generated, so the summary ends with a one-time sign-in link. */
    private ?string $signInLinkEmail = null;

    /** @var array{url: string, serve: string}|null */
    private ?array $openAfterInstall = null;

    /** Whether APP_URL is rewritten to the site address: --url names a different one, or the served local address. */
    private bool $writeAppUrl = false;

    /** Whether the application has been prepared for the steps, so that preparing it again belongs to the closing work. */
    private bool $stepsFinished = false;

    /** @var array<string, bool> The answers of the review by their question, for the process that does the closing work. */
    private array $patchAnswers = [];

    /** Set once the closing work runs in processes of its own. */
    private ?InstallInputData $closedElsewhere = null;

    public function handle(): int
    {
        $this->failureExplained = false;
        $this->cancelled = false;
        $this->lastError = '';
        $this->stage = InstallHelp::BEFORE_FIRST_STEP;
        $this->installReporter = null;
        $this->toolingChoice = null;
        $this->homepageChoice = null;
        $this->cacheChoices = null;
        $this->reviewedPatchChoices = [];
        $this->patchAnswers = [];
        $this->promptedPatchDecisions = [];
        $this->wizardBooted = false;
        $this->freshConfirmed = false;
        $this->basicInstall = $this->usesBasicInstall();
        $this->suiteDownloadPackages = [];
        $this->suiteThemeKey = null;
        $this->siteName = null;
        $this->presetKey = null;
        $this->suiteKey = null;
        $this->manualInstallChanges = [];
        $this->signInLinkEmail = null;
        $this->openAfterInstall = null;
        $this->writeAppUrl = false;
        $this->stepsFinished = false;
        $this->closedElsewhere = null;

        // A run without memory ends inside PHP, where nothing below can explain it any more.
        $resumeCommand = resolve(BuildInstallResumeCommandAction::class)->fromOptions($this->options());
        try {
            OutOfMemoryAdvice::arm($resumeCommand, InstallHelp::for(InstallHelp::OUT_OF_MEMORY, 'Allowed memory size exhausted'));
            $install = fn (): int => $this->option('panel') !== null ? $this->runEmbeddedInstall() : $this->runWizard();
            // Already the questions leave notes for the steps, so a second installation stays out from the start.
            $result = $this->option('plan') ? $install() : InstallRunState::alone($install);
        } catch (InstallAlreadyRunningException $installAlreadyRunningException) {
            $this->failureExplained = true;
            $this->error($installAlreadyRunningException->getMessage());
            $result = CommandAlias::FAILURE;
        } catch (NonInteractiveInputRequiredException $nonInteractiveInputRequiredException) {
            $this->failureExplained = true;
            $this->error($nonInteractiveInputRequiredException->getMessage());
            $result = CommandAlias::FAILURE;
        } catch (Throwable $throwable) {
            // The questions already need the database, so an error can come before the first step.
            $this->failureExplained = true;
            $this->lastError = $throwable->getMessage();
            resolve(InstallCommandPresenter::class)->renderFailure($throwable, $this->getOutput(), $resumeCommand, namesStep: $this->stage === null);
            $this->reportShown($throwable);
            $result = CommandAlias::FAILURE;
        } finally {
            OutOfMemoryAdvice::disarm();
        }

        if ($result !== CommandAlias::SUCCESS && ! $this->failureExplained) {
            $reason = $this->lastError;
            $this->newLine();
            $this->error(__('capell-core::install.failure.unexplained'));
            // What was refused helps whoever reads the form; that something was refused does not.
            $this->lastError = $reason !== '' ? $reason : $this->lastError;
            $this->line(__('capell-core::install.failure.next_action'));
        }

        if ($result !== CommandAlias::SUCCESS && ! $this->cancelled) {
            $this->offerHelp();
        }

        if ($result === CommandAlias::SUCCESS && $this->openAfterInstall !== null) {
            return $this->serveAndOpen($this->openAfterInstall);
        }

        return $result;
    }

    /** Keeps the last error for the text a person can ask for help with. */
    #[Override]
    public function error($string, $verbosity = null): void
    {
        $this->lastError = (string) $string;

        parent::error($string, $verbosity);
    }

    /**
     * The numbered steps are listed in full for a preview (--plan) or with -v. Otherwise they are
     * summarised in one line, because the install reports each step as it runs.
     */
    #[Override]
    public function outputPlan(InstallInputData $inputData, bool $collapse = false): void
    {
        $steps = InstallPlan::steps($inputData);

        $this->newLine();

        if ($collapse && ! $this->output->isVerbose()) {
            $this->line(__('capell-core::install.review.plan_collapsed', ['count' => $steps->count()]));
            $this->newLine();

            return;
        }

        $numberWidth = strlen((string) $steps->count());
        $rows = [];
        foreach ($steps->values() as $index => $step) {
            $rows[] = [str_pad((string) ($index + 1), $numberWidth, ' ', STR_PAD_LEFT), $step->label];
        }

        $this->renderTable('Capell Install Plan', $rows);
        $this->newLine();
    }

    #[Override]
    public function buildFrontendAssets(): void
    {
        $this->stage = InstallPlan::STEP_REBUILD_RESOURCES;
        $this->line(__('capell-core::install.review.build_assets'));

        try {
            $built = $this->closedElsewhere instanceof InstallInputData
                ? resolve(InstallStepRunner::class)->close(InstallClosingWork::ASSETS, $this->closedElsewhere, $this->installReporter(), ['frontendExpected' => $this->orchestratedFrontendExpected])
                : null;
            if ($built === null) {
                BuildInstallFrontendAssetsAction::run($this->installReporter(), frontendExpected: $this->orchestratedFrontendExpected);
            } else {
                $this->storeErrorPages();
            }

            $this->info((string) __('capell-core::install.finished_styles.ready'));
        } catch (RuntimeException $runtimeException) {
            $this->error(__('capell-core::install.recovery.build_failed'));
            $this->line($runtimeException->getMessage());

            throw $runtimeException;
        }
    }

    #[Override]
    public function prepareApplication(InstallInputData $inputData, ProgressReporter $reporter): void
    {
        $stepsComeNext = ! $this->stepsFinished;

        if ($this->stepsFinished) {
            $this->stage = InstallHelp::AFTER_LAST_STEP;
            $changes = resolve(InstallStepRunner::class)->close(InstallClosingWork::APPLICATION, $inputData, $reporter, [
                'interactive' => $this->input->isInteractive(),
                'useFreshDemoDefaults' => $this->shouldUseFreshDemoDefaults(),
                'patchAnswers' => $this->patchAnswers,
            ]);
            if ($changes !== null) {
                $this->closedElsewhere = $inputData;
                array_push($this->manualInstallChanges, ...$changes);
                CapellCore::clearExtensionCache();

                return;
            }
        }

        $this->stepsFinished = true;

        // An application configured only by real environment variables has no .env to update.
        if ($this->writeAppUrl && is_file(base_path('.env'))) {
            UpdateInstallAppUrlAction::run($inputData->siteUrl);
        } elseif ($this->writeAppUrl) {
            $this->recordManualInstallChange((string) __('capell-core::install.simple.app_url_manual', ['url' => InstallSiteUrl::publicUrl($inputData->siteUrl)]));
        }

        PrepareInstallApplicationAction::run(
            inputData: $inputData,
            hasFilamentAdminPanelProvider: resolve(FilamentAdminInstallPreflight::class)->hasInstalledPanelProvider(),
            interactive: $this->input->isInteractive(),
            useFreshDemoDefaults: $this->shouldUseFreshDemoDefaults(),
            reporter: $reporter,
            confirmPatch: fn (InstallPatchConfirmation $confirmation): ?bool => $this->reviewedPatchChoices[spl_object_id($confirmation)] ?? null,
            recordManualInstallChange: function (string $message): void {
                $this->recordManualInstallChange($message);
            },
        );

        if ($stepsComeNext) {
            // From here on the step that stops is noted by the run itself.
            $this->stage = null;
        }
    }

    #[Override]
    public function reportManualChanges(): void
    {
        $this->stage = InstallHelp::AFTER_LAST_STEP;
        $changes = array_values(array_unique($this->manualInstallChanges));

        if ($changes === []) {
            return;
        }

        $this->newLine();
        $this->warn('Manual install changes required');

        foreach ($changes as $change) {
            $this->line('- ' . $change);
        }

        $this->line('Review the install-time write permissions and manual patch list: ' . self::INSTALL_PERMISSIONS_DOC_URL);
    }

    #[Override]
    public function upgradeFilament(): void
    {
        // Every step of the plan is behind it from here on.
        $this->stage = InstallHelp::AFTER_LAST_STEP;

        // filament:upgrade republishes Filament's assets into the host's public folder; an embedded install leaves them to the host.
        if ($this->closedElsewhere instanceof InstallInputData || InstallMode::isEmbedded() || ! $this->getApplication()?->has('filament:upgrade')) {
            return;
        }

        $this->logInstallDebug('running filament upgrade');
        RunArtisanCommandAction::run('filament:upgrade', reporter: $this->installReporter(), silent: true);
        $this->logInstallDebug('filament upgrade finished');
    }

    #[Override]
    public function finalizeInstall(InstallInputData $inputData, InstallRunResultData $result): void
    {
        if ($this->promptsForExtras() && ! $this->shouldUseFreshDemoDefaults()) {
            // Nested Artisan calls can leave Prompts bound to their buffered output.
            $this->configurePrompts($this->input);
            $this->logInstallDebug('prompting for github star');
            $this->askToStarRepoOnGitHub('capell-app/capell');
            $this->processStarRepo();
        }

        $frontendSelected = in_array('capell-app/frontend', $result->selectedPackages, true)
            || in_array(InstallPlan::packageAfterInstallStepKey('capell-app/frontend'), $result->completedSteps, true);
        $this->orchestratedFrontendExpected = $frontendSelected;
        if ($this->input->isInteractive()) {
            // Nested Artisan calls reconfigure the shared Prompts output and input state.
            $this->configurePrompts($this->input);
        }

        $homeRoutes = resolve(WelcomeRouteInstaller::class);
        $applicationHomeRoute = $homeRoutes->applicationHomeRoute();
        $handoff = BuildInstallHandoffAction::run(
            inputData: $inputData,
            result: $result,
            adminUrl: $this->installAdminUrl(),
            firstPageStatus: ResolveInstallFirstPageStatusAction::run($inputData->siteUrl),
            warnings: array_values(array_unique($this->manualInstallChanges)),
            adminEmail: $inputData->newUser?->email,
            addedPages: $this->countPages() > $this->pagesBeforeInstall,
            applicationHomeRoute: $applicationHomeRoute,
            homeRouteUncertain: $applicationHomeRoute === null && $homeRoutes->anotherRouteMayAnswerHome(),
            demoUrl: $inputData->demoContent ? ResolveInstallDemoUrlAction::run($inputData->siteUrl) : null,
        );
        // Scripts read the redacted handoff from a fixed place instead of naming a file. The
        // storage folder it lives in is Capell's own, so a new application may not have it yet.
        $handoffPath = storage_path(self::HANDOFF_PATH);
        File::ensureDirectoryExists(dirname($handoffPath));
        WriteInstallHandoffAction::run($handoff, $handoffPath);
        $wroteJson = true;

        if ($this->output->isVerbose()) {
            resolve(InstallCommandPresenter::class)->outputHandoff($handoff, $wroteJson, $this->getOutput(), $this->outputComponents());

            $signInLink = $this->issueSignInLink();
            if ($signInLink !== null) {
                $this->line(__('capell-core::install.handoff.summary.admin') . ': ' . OutputFormatter::escape($signInLink));
                $this->line(__('capell-core::install.handoff.summary.sign_in_link_note', ['email' => $this->signInLinkEmail ?? '']));
            }

            return;
        }

        $signInLink = $this->issueSignInLink();
        resolve(InstallCommandPresenter::class)->outputSummary($handoff, $wroteJson, $this->getOutput(), $signInLink, $this->signInLinkEmail);

        $serveCommand = $handoff->status === 'completed' ? ResolveServeCommandAction::run($handoff->urls['public'] ?? null) : null;
        $openUrl = $signInLink ?? $this->installAdminUrl();
        if (is_string($serveCommand) && is_string($openUrl) && $this->option('open') && $this->input->isInteractive()) {
            $this->openAfterInstall = ['url' => $openUrl, 'serve' => $serveCommand];

            return;
        }

        if ($serveCommand !== null) {
            $this->line((string) __('capell-core::install.handoff.serve', ['command' => $serveCommand]));
        }
    }

    protected function shouldInstallAllPackages(): bool
    {
        $packages = $this->option('packages');

        if (is_string($packages) && trim($packages) === self::PACKAGE_MODE_ALL) {
            return true;
        }

        return $this->shouldUseFreshDemoPackageDefaults();
    }

    protected function supportsPackageSelectionMode(): bool
    {
        return true;
    }

    /**
     * @param  Collection<string, PackageData>  $packages
     * @return array<int, string>
     */
    protected function installableExtraPackageNames(Collection $packages): array
    {
        return $packages
            ->keys()
            ->all();
    }

    /** @phpstan-impure Collects answers and mutates pending choices when the review is edited. */
    protected function runWizard(): int
    {
        $this->resolvedSiteUrl = null;
        if (! $this->wizardBooted) {
            $bootExitCode = $this->bootInstallCommand();
            if ($bootExitCode !== null) {
                return $bootExitCode;
            }

            $this->wizardBooted = true;
        }

        $planOnly = $this->option('plan');
        [$freshInstall, $forceFreshInstall] = $this->freshInstallOptions();
        $demo = $this->shouldInstallDemoContent();
        // Caches are always cleared at the end, the sitemap is generated whenever its package is
        // installed, and default site setup always runs. The application seeder is the host's own:
        // run php artisan db:seed after install.
        $clearCache = true;
        $generateSitemap = $this->getApplication()?->has(GenerateSitemapAction::COMMAND) === true;
        $seedDatabase = false;
        $seedDefaultData = true;

        $this->writeCommandIntro(
            'install Capell',
            resolve(InstallCommandPresenter::class)->introDetails(
                $freshInstall,
                $forceFreshInstall,
                $demo,
                $planOnly,
                false,
            ),
        );

        // A fresh SQLite project has no database file until the installer creates it, and the wizard reads from it.
        if (! $planOnly) {
            EnsureDatabaseExistsAction::run($this->installReporter());
        }

        if ($freshInstall
            && ! $this->freshConfirmed
            && ! $planOnly
            && ! $this->confirmFreshInstall($forceFreshInstall)
        ) {
            $this->logInstallDebug('fresh install cancelled');

            return CommandAlias::FAILURE;
        }

        $freshInstallConfirmed = $freshInstall && ! $planOnly;
        $this->freshConfirmed = $freshInstallConfirmed;

        $this->logInstallDebug('resolved demo option', [
            'demo' => $demo,
        ]);

        // The installer sets up new sites. Over existing data it asks before deleting it, and an
        // unattended run refuses unless --force says to delete it; capell:upgrade updates a site.
        if (! $planOnly && ! $freshInstall && $this->holdsExistingSite()) {
            if (! $this->input->isInteractive()) {
                $this->failureExplained = true;
                $this->error((string) __('capell-core::install.existing.refused'));
                $this->line((string) __('capell-core::install.existing.next'));

                return CommandAlias::FAILURE;
            }

            if (! confirm(__('capell-core::install.review.reinstall_label'), false)) {
                $this->failureExplained = true;
                $this->cancelled = true;
                $this->line((string) __('capell-core::install.existing.next'));

                return CommandAlias::FAILURE;
            }

            $freshInstall = true;
            $forceFreshInstall = true;
            $this->logInstallDebug('existing install converted to fresh install');
        }

        if (! $freshInstallConfirmed
            && $freshInstall
            && ! $planOnly
            && ! $this->confirmFreshInstall($forceFreshInstall)
        ) {
            $this->logInstallDebug('fresh install cancelled after installed check');

            return CommandAlias::FAILURE;
        }

        if ($this->basicInstall) {
            RunInstallPreflightChecksAction::run(new InstallInputData(
                siteUrl: 'http://localhost',
                packages: [],
                languages: [],
                demoContent: false,
                cachesToClear: [],
                generateSitemap: false,
                generateStaticSite: false,
            ), $this->installReporter());
        }

        // First run asks only for the email (below). Guided setup asks for the site's name once, after sign-in.
        // The site type picks the theme, Blog for a blog and Foundation for the others; --theme overrides it.
        $this->siteName = $this->resolveSiteName();
        $siteUrl = $this->resolveSiteUrl();
        $this->resolvedSiteUrl = $siteUrl;
        $this->applyInteractiveSuiteSelection();

        $demo = $this->shouldInstallDemoContent();
        $packages = $this->resolveSelectedPackages($demo, $freshInstall);
        if (! $packages instanceof Collection) {
            return CommandAlias::FAILURE;
        }

        $reporter = $this->installReporter();

        if (! $planOnly && $packages->has('capell-app/admin')
            && ! resolve(FilamentAdminInstallPreflight::class)->hasInstalledPanelProvider()
            && $this->promptsForExtras() && ! $this->shouldUseFreshDemoDefaults()
            && ! confirm(label: __('capell-core::install.review.panel_label'), default: true, hint: __('capell-core::install.review.panel_hint'))
        ) {
            $this->cancelled = true;
            $this->error('Filament must be installed before installing the Capell admin package.');
            $this->line(__('capell-core::install.failure.panel_declined_next'));

            return CommandAlias::FAILURE;
        }

        $this->logInstallDebug('resolving theme selection');
        [$selectedThemeKey, $themeExitCode] = $this->resolveThemeSelection();
        if ($themeExitCode !== null) {
            $this->logInstallDebug('theme selection failed', [
                'exit_code' => $themeExitCode,
            ]);

            return $themeExitCode;
        }

        [$packages, $themeExtraPackages] = $this->includeSelectedThemePackage($packages, $selectedThemeKey, $freshInstall);
        $installTimePackageNames = $this->installTimePackageNamesFromSelection();
        // Before anything in the application or its database changes, and before the rest of the questions.
        $userModel = ResolveUserModelInstructionsAction::run([...$packages->keys()->all(), ...$installTimePackageNames]);
        if ($userModel instanceof UserModelInstructionsData && ! $planOnly) {
            $this->failureExplained = true;
            $this->outputUserModelInstructions($userModel);

            return CommandAlias::FAILURE;
        }

        // The person's own answers decide the administrator only once the packages are known.
        $userPrompter = $this->userPrompter();
        // A fresh install deletes every account before the administrator step, so an account
        // that exists now is created again rather than looked up by an id that will be gone.
        $userEmailOption = $freshInstall ? null : $this->existingAdministratorEmail();
        $newUser = $userEmailOption !== null ? null : $userPrompter->newUserFromAdminEmail($this->option('admin-email'));

        // A new administrator gets a generated password and signs in with a one-time link, which
        // only Admin can issue. Without Admin the account could never be signed in to.
        if ($newUser instanceof NewUserData
            && is_string($this->option('admin-email'))
            && ! $packages->has('capell-app/admin')
            && ! in_array('capell-app/admin', $installTimePackageNames, true)
            && $this->getApplication()?->has(self::SIGN_IN_LINK_COMMAND) !== true
        ) {
            $this->failureExplained = true;
            $this->error((string) __('capell-core::install.admin_email.needs_admin'));

            return CommandAlias::FAILURE;
        }

        if ($packages->isEmpty() && $installTimePackageNames === [] && $themeExtraPackages === []) {
            $this->warn('No packages selected.');
        }

        $this->logInstallDebug('resolved theme selection', [
            'selected_theme_key' => $selectedThemeKey,
            'extra_packages' => array_values(array_unique([...$installTimePackageNames, ...$themeExtraPackages])),
            'packages' => $packages->keys()->values()->all(),
        ]);

        $languages = $this->resolveLanguages();
        $siteOptions = $this->resolveSites();
        $this->logInstallDebug('resolved languages and sites', [
            'languages' => $languages,
            'sites' => $siteOptions,
        ]);

        $hasFrontend = $packages->filter(fn (PackageData $package): bool => $package->hasFrontendScope())->isNotEmpty()
            || $themeExtraPackages !== [];
        // Laravel's stock welcome route is always removed when a frontend is installed, so Capell serves the homepage.
        $installWelcomeRoute = $planOnly
            ? $hasFrontend
            : ($this->homepageChoice ??= resolve(InstallPostInstallOptionResolver::class)->resolveWelcomeRoute(
                hasFrontend: $hasFrontend,
                installWelcomeRouteOption: true,
                interactive: false,
                welcomeRouteInstaller: resolve(WelcomeRouteInstaller::class),
            ));
        $this->logInstallDebug('resolved welcome route option', [
            'has_frontend' => $hasFrontend,
            'install_welcome_route' => $installWelcomeRoute,
        ]);

        if ($planOnly) {
            $this->logInstallDebug('building plan-only input');
            $developerToolingChoice = resolve(InstallPostInstallOptionResolver::class)->resolveDeveloperToolingChoiceForPlan(
                developerToolingRequested: false,
                skipBoostInstall: false,
                developerToolingInstalled: resolve(DeveloperToolingInstallationState::class)->isInstalled(),
            );

            $planUserId = null;
            if ($userEmailOption !== null || $newUser instanceof NewUserData || ($freshInstall && $this->shouldUseFreshDemoDefaults())) {
                [$planUserId, $newUser, $userExitCode] = $userPrompter->resolveUserInput(
                    $userEmailOption,
                    $newUser,
                    $freshInstall,
                    $this->shouldUseFreshDemoDefaults(),
                );
                if ($userExitCode !== null) {
                    return $userExitCode;
                }
            }

            $planAdditionalUsers = [];

            $inputData = $this->buildInstallInput(
                siteUrl: $siteUrl,
                packages: $packages,
                languages: $languages,
                demo: $demo,
                siteOptions: $siteOptions,
                newUser: $newUser,
                seedDefaultData: $seedDefaultData,
                seedDatabase: $seedDatabase,
                freshInstall: $freshInstall,
                installWelcomeRoute: $installWelcomeRoute,
                developerToolingChoice: $developerToolingChoice,
                selectedThemeKey: $selectedThemeKey,
                extraPackages: array_values(array_unique([...$installTimePackageNames, ...$themeExtraPackages])),
                generateSitemap: $generateSitemap,
                userId: $planUserId,
                additionalUsers: $planAdditionalUsers,
            );

            $this->outputInstallReview(
                $inputData,
                $hasFrontend,
                ['all'],
            );

            if ($userModel instanceof UserModelInstructionsData) {
                $this->outputUserModelInstructions($userModel);
                $this->newLine();
            }

            $this->info(__('capell-core::install.review.plan_hint'));

            return $this->finishPlanOnlyInstall($inputData);
        }

        $this->logInstallDebug('resolving admin user');

        [$userId, $resolvedNewUser, $exitCode] = $userPrompter->resolveUserInput(
            $userEmailOption,
            $newUser,
            $freshInstall,
            $this->shouldUseFreshDemoDefaults(),
        );

        if ($exitCode !== null) {
            $this->logInstallDebug('admin user resolution failed', [
                'exit_code' => $exitCode,
            ]);

            return $exitCode;
        }

        if (! $this->administratorCredentialsAreSafe($resolvedNewUser)) {
            return CommandAlias::FAILURE;
        }

        $this->signInLinkEmail = $userPrompter->generatedPasswordEmailFor($resolvedNewUser);
        if ($this->signInLinkEmail !== null) {
            InstallRunState::rememberNewAdministrator($this->signInLinkEmail);
        } elseif ($userEmailOption !== null && InstallRunState::newAdministratorAwaitsLink($userEmailOption)) {
            $this->signInLinkEmail = $userEmailOption;
        }

        $this->logInstallDebug('resolved admin user', [
            'user_id' => $userId,
            'new_user_email' => $resolvedNewUser?->email,
        ]);

        $additionalUsers = [];

        // Developer tooling is installed with Composer and boost:install, as the install guide describes.
        $developerToolingChoice = $this->toolingChoice ??= resolve(InstallPostInstallOptionResolver::class)->resolveDeveloperToolingChoice(
            developerToolingRequested: false,
            skipBoostInstall: false,
            developerToolingInstalled: resolve(DeveloperToolingInstallationState::class)->isInstalled(),
            interactive: false,
            useFreshDemoDefaults: $this->shouldUseFreshDemoDefaults(),
        );
        $this->logInstallDebug('resolved developer tooling', [
            'install_developer_tooling' => $developerToolingChoice->installDeveloperTooling,
            'configure_boost_developer_tooling' => $developerToolingChoice->configureBoostDeveloperTooling,
        ]);

        // The frontend is always built when a frontend package is installed.
        $runNpmBuild = $hasFrontend;
        $this->logInstallDebug('resolved post-install side effects', [
            'run_npm_build' => $runNpmBuild,
        ]);

        $cacheOptions = resolve(InstallCacheOptionResolver::class);
        $cachesToClear = $this->cacheChoices ??= array_values($cacheOptions->resolve(
            $clearCache,
            $freshInstall,
            fn (string $command): bool => $this->getApplication()?->has($command) === true,
        ));

        try {
            $tableChanges = $this->chooseCollisionTableNames(array_values(array_unique([...$packages->keys()->all(), ...$installTimePackageNames, ...$themeExtraPackages])));
        } catch (RuntimeException $runtimeException) {
            $this->error(trim($runtimeException->getMessage()) !== '' ? $runtimeException->getMessage() : __('capell-core::install.failure.table_names_no_detail'));

            return CommandAlias::FAILURE;
        }

        $originalTableConfig = [];
        foreach ($tableChanges as $key => $value) {
            $originalTableConfig[$key] = config($key);
            config()->set($key, $value);
        }

        try {
            $inputData = $this->buildInstallInput(
                siteUrl: $siteUrl,
                packages: $packages,
                languages: $languages,
                demo: $demo,
                siteOptions: $siteOptions,
                newUser: $resolvedNewUser,
                seedDefaultData: $seedDefaultData,
                seedDatabase: $seedDatabase,
                freshInstall: $freshInstall,
                installWelcomeRoute: $installWelcomeRoute,
                developerToolingChoice: $developerToolingChoice,
                selectedThemeKey: $selectedThemeKey,
                extraPackages: array_values(array_unique([...$installTimePackageNames, ...$themeExtraPackages])),
                generateSitemap: $generateSitemap,
                userId: $userId,
                additionalUsers: $additionalUsers,
            );
        } finally {
            foreach ($originalTableConfig as $key => $value) {
                config()->set($key, $value);
            }
        }

        foreach ($tableChanges as $key => $value) {
            $this->line((string) __('capell-core::install.tables.review', ['key' => $key, 'table' => $value]));
        }

        $this->outputInstallReview($inputData, $runNpmBuild, $cachesToClear);
        $this->outputPlan($inputData, collapse: true);
        $this->outputFreshInstallWarning($inputData);

        if (! $this->basicInstall && ! $this->reviewInstallation()) {
            foreach ($originalTableConfig as $key => $value) {
                config()->set($key, $value);
            }

            $this->info(__('capell-core::install.review.cancelled'));

            return CommandAlias::SUCCESS;
        }

        $this->persistPromptedPatchDecisions();

        if (! resolve(FilamentAdminInstallPreflight::class)->ensureReady(
            packages: $packages,
            interactive: false,
            useFreshDemoDefaults: $this->shouldUseFreshDemoDefaults(),
            reporter: $reporter,
            writeError: function (string $message): void {
                $this->error(trim($message) !== '' ? $message : __('capell-core::install.failure.preflight_no_detail'));
            },
        )) {
            $this->logInstallDebug('filament admin panel check failed');

            return CommandAlias::FAILURE;
        }

        WriteTableConfigurationAction::run($tableChanges);

        return $this->runInstallOrchestration(
            inputData: $inputData,
            reporter: $reporter,
            runNpmBuild: $runNpmBuild,
            cachesToClear: $cachesToClear,
        );
    }

    /** A site works without its stored error pages, so a failure here is logged and does not fail the installation. */
    private function storeErrorPages(): void
    {
        if (! $this->closedElsewhere instanceof InstallInputData) {
            return;
        }

        try {
            foreach ([InstallClosingWork::ERROR_PAGE_RECORDS, InstallClosingWork::ERROR_PAGES] as $work) {
                array_push($this->manualInstallChanges, ...resolve(InstallStepRunner::class)->close($work, $this->closedElsewhere, $this->installReporter()) ?? []);
            }
        } catch (InstallOutOfMemoryException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);
        }
    }

    private function outputUserModelInstructions(UserModelInstructionsData $instructions): void
    {
        $this->error($instructions->message);
        foreach ($instructions->lines as $line) {
            $this->line(OutputFormatter::escape($line));
        }
    }

    /** @param array{url: string, serve: string} $target */
    private function serveAndOpen(array $target): int
    {
        // Held until the server stops, so the browser helper is not killed before it has opened the page.
        $browser = OpenInBrowserAction::run($target['url']);
        preg_match('/--port=(\d+)/', $target['serve'], $matches);

        try {
            return $this->call('serve', ['--port' => $matches[1] ?? '8000']);
        } finally {
            unset($browser);
        }
    }

    /**
     * @param  list<string>  $packages
     * @return array<string, string>
     */
    private function chooseCollisionTableNames(array $packages): array
    {
        $collisions = FindTableCollisionsAction::run($packages);
        // Table prefixes and aliases are configuration (capell.database); an interactive install asks on a collision.
        $prefix = null;
        $aliases = [];

        if ($collisions !== [] && $this->input->isInteractive()) {
            $choice = select(
                label: (string) __('capell-core::install.tables.choice_label'),
                options: ['prefix' => (string) __('capell-core::install.tables.prefix_choice'), 'aliases' => (string) __('capell-core::install.tables.aliases_choice')],
            );
            if ($choice === 'prefix') {
                $prefix = text(label: (string) __('capell-core::install.tables.prefix_label'), required: true);
            } else {
                foreach ($collisions as $collision) {
                    $aliases[$collision->name] = text(label: (string) __('capell-core::install.tables.alias_label', ['table' => $collision->table]), required: true);
                }
            }
        }

        $changes = ResolveTableCollisionsAction::run($collisions, $prefix, $aliases, resolve(FindTableCollisionsAction::class)->planned($packages));
        $previous = [];
        try {
            foreach ($changes as $key => $value) {
                $previous[$key] = config($key);
                config()->set($key, $value);
            }

            $detector = resolve(FindTableCollisionsAction::class);
            $remaining = FindTableCollisionsAction::run($packages);
            if ($remaining !== []) {
                $names = array_map(static fn ($collision): string => $collision->table, $remaining);
                throw new RuntimeException((string) __('capell-core::install.tables.choice_required', ['tables' => implode(', ', $names)]));
            }

            $tables = array_map(static fn (TableCollisionData $table): string => $table->table, $detector->planned($packages));
            throw_if(count($tables) !== count(array_unique($tables)), RuntimeException::class, (string) __('capell-core::install.tables.duplicate_targets'));
        } finally {
            foreach ($previous as $key => $value) {
                config()->set($key, $value);
            }
        }

        return $changes;
    }

    /** @param array<string> $cachesToClear */
    private function outputInstallReview(InstallInputData $inputData, bool $runNpmBuild, array $cachesToClear): void
    {
        $patchLabels = [];
        if ($this->writeAppUrl) {
            $patchLabels[] = __('capell-core::install.simple.app_url_change', ['url' => InstallSiteUrl::publicUrl($inputData->siteUrl)]);
        } elseif ($inputData->siteUrl !== $this->defaultSiteUrl()) {
            $patchLabels[] = __('capell-core::install.simple.app_url_keep');
        }

        $hasPanel = resolve(FilamentAdminInstallPreflight::class)->hasInstalledPanelProvider();
        $creatingPanel = ! $hasPanel && in_array('capell-app/admin', $inputData->packages, true);
        $context = new InstallPatchContext(
            array_values(array_unique([...$inputData->packages, ...$inputData->extraPackages])),
            $hasPanel || $creatingPanel,
            $inputData->adminPanel,
        );
        foreach (resolve(InstallPatchRegistry::class)->patchesFor($context) as $registeredPatch) {
            $status = $registeredPatch->patch->probe();
            if ($status === PatchStatus::AlreadyApplied) {
                continue;
            }

            $confirmation = $registeredPatch->confirmation;
            $accepted = true;
            if ($confirmation !== null) {
                $reviewed = $this->reviewedPatchChoices[spl_object_id($confirmation)] ?? null;
                $prompted = $reviewed === null && ! ($this->basicInstall || ! $this->input->isInteractive() || $this->shouldUseFreshDemoDefaults() || $this->option('plan'));
                $accepted = $reviewed ?? ($prompted
                    ? confirm(label: $confirmation->label, default: $confirmation->default, hint: $confirmation->hint ?? '')
                    : $confirmation->default);
                $this->reviewedPatchChoices[spl_object_id($confirmation)] = $accepted;
                $this->patchAnswers[$confirmation->label] = $accepted;

                // Answers given before a panel is scaffolded must reach the scaffolding step,
                // but only once the user confirms the install.
                if ($prompted && $registeredPatch->patch instanceof RemembersInstallPatchDecision) {
                    $this->promptedPatchDecisions[spl_object_id($confirmation)] = ['patch' => $registeredPatch->patch, 'accepted' => $accepted];
                }
            }

            $patchLabels[] = $registeredPatch->patch->label() . ' — ' . ($status === PatchStatus::Applicable
                ? ($accepted ? __('capell-core::install.review.apply') : __('capell-core::install.review.skip'))
                : ($creatingPanel && $confirmation !== null
                    ? ($accepted ? __('capell-core::install.review.apply_after_panel') : __('capell-core::install.review.skip'))
                    : __('capell-core::install.review.manual_patch', ['status' => $status->getLabel()])));
        }

        $review = BuildInstallReviewAction::run($inputData, $runNpmBuild, $cachesToClear, $patchLabels);
        $this->newLine();
        $this->renderInstallReview($review->items, $review->lists);
        $this->newLine();
    }

    /** Only the GitHub star question remains outside the basic questions, and only when someone is at the terminal. */
    private function promptsForExtras(): bool
    {
        return $this->input->isInteractive() && ! $this->basicInstall;
    }

    private function resolveSiteName(): ?string
    {
        $siteName = $this->option('site-name');

        if (! is_string($siteName) || trim($siteName) === '') {
            return null;
        }

        $siteName = trim($siteName);
        $validationError = InstallSiteName::validationError($siteName);
        throw_if($validationError !== null, InvalidArgumentException::class, $validationError ?? '');

        return $siteName;
    }

    /** An unreachable database is reported by the install preflight with a clearer message than a stack trace here. */
    private function siteAlreadyInstalled(): bool
    {
        try {
            return $this->isInstalled();
        } catch (Throwable) {
            return false;
        }
    }

    private function usesBasicInstall(): bool
    {
        if (! $this->input->isInteractive()) {
            return false;
        }

        return array_all(['plan', 'demo', 'force', 'packages'], fn (string $option): bool => ! $this->option($option) && ! $this->optionWasProvidedOnCommandLine($option));
    }

    private function persistPromptedPatchDecisions(): void
    {
        foreach ($this->promptedPatchDecisions as $decision) {
            $decision['patch']->rememberDecision($decision['accepted']);
        }

        $this->promptedPatchDecisions = [];
    }

    private function reviewInstallation(): bool
    {
        return $this->confirmInstallReview();
    }

    private function confirmInstallReview(): bool
    {
        if (! $this->input->isInteractive()) {
            return true;
        }

        return confirm(
            label: __('capell-core::install.review.confirm_label'),
            default: true,
            hint: __('capell-core::install.review.confirm_hint'),
        );
    }

    /**
     * Lead with the handful of facts a newcomer needs in one table, then list the mechanical detail in a
     * second one. The execution steps are left out: a line after the review summarises them, and
     * `--plan` or `-v` lists them.
     *
     * @param  array<string, string>  $items
     * @param  array<string, list<string>>  $lists
     */
    private function renderInstallReview(array $items, array $lists): void
    {
        $none = __('capell-core::install.review.none');
        $essentialLabels = [
            __('capell-core::install.review.summary'),
            __('capell-core::install.review.site'),
            __('capell-core::install.review.database'),
            __('capell-core::install.review.packages'),
            __('capell-core::install.review.theme'),
            __('capell-core::install.review.content'),
            __('capell-core::install.review.administrator'),
        ];

        $this->line('<fg=blue;options=bold>' . __('capell-core::install.review.title') . '</>');

        $essentials = [];
        foreach ($essentialLabels as $label) {
            if (isset($items[$label]) && $items[$label] !== $none) {
                $essentials[] = [$label, implode("\n", preg_split('/(?:; | — )(?![^(]*\))/', $items[$label]) ?: [$items[$label]])];
            }
        }

        $details = [];
        foreach (array_filter($lists) as $label => $entries) {
            $details[] = [$label, count($entries) === 1
                ? $entries[0]
                : implode("\n", array_map(fn (string $entry): string => '• ' . $entry, $entries))];
        }

        // Both tables share their column widths so they line up as one block.
        $widths = $this->tableWidths([...$essentials, ...$details]);
        $this->renderTable(__('capell-core::install.review.essentials_title'), $essentials, widths: $widths);
        $this->newLine();
        $this->renderTable(__('capell-core::install.review.details_title'), $details, widths: $widths, separateRows: true);
    }

    /**
     * The label column fits its longest label up to a cap; the value column fills the terminal up to a
     * readable maximum. Both are measured in display columns.
     *
     * @param  list<array{0: string, 1: string}>  $rows
     * @return array{0: int, 1: int}
     */
    private function tableWidths(array $rows): array
    {
        $labelWidth = $rows === [] ? 0 : min(24, max(array_map(fn (array $row): int => mb_strwidth($row[0]), $rows)));

        return [$labelWidth, min(100, max(20, (new Terminal)->getWidth() - $labelWidth - 7))];
    }

    /**
     * Draw a titled two-column table that wraps both columns to fixed display widths, so a long value
     * stays inside the box instead of pushing the table past the screen edge.
     *
     * @param  list<array{0: string, 1: string}>  $rows
     * @param  array{0: int, 1: int}|null  $widths  label and value column widths; fitted to the rows when omitted
     */
    private function renderTable(string $title, array $rows, ?array $widths = null, bool $separateRows = false): void
    {
        if ($rows === []) {
            return;
        }

        [$labelWidth, $valueWidth] = $widths ?? $this->tableWidths($rows);
        $table = new Table($this->output);
        $table->setStyle('box')
            ->setHeaderTitle(OutputFormatter::escape($title))
            ->setColumnWidth(0, $labelWidth)
            ->setColumnWidth(1, $valueWidth);

        foreach ($rows as $index => $row) {
            if ($separateRows && $index > 0) {
                $table->addRow(new TableSeparator);
            }

            $table->addRow([
                $this->wrapTableCell($row[0], $labelWidth),
                $this->wrapTableCell($row[1], $valueWidth),
            ]);
        }

        $table->render();
    }

    /** Wrap each line of a cell to the column width and escape it so text such as `<email>` is not read as a formatter tag. */
    private function wrapTableCell(string $text, int $width): string
    {
        $lines = [];

        foreach (explode("\n", $text) as $line) {
            array_push($lines, ...DisplayWidthWrapper::wrap($line, $width));
        }

        return implode("\n", array_map(OutputFormatter::escape(...), $lines));
    }

    /** A fresh install erases the database, so say so directly above the confirmation, where the review is last seen. */
    private function outputFreshInstallWarning(InstallInputData $inputData): void
    {
        if (! $inputData->freshInstall || $this->option('plan')) {
            return;
        }

        $connection = (string) config('database.default');
        $this->line('<fg=red;options=bold>' . OutputFormatter::escape((string) __('capell-core::install.review.fresh_warning', [
            'database' => $connection . ' / ' . config('database.connections.' . $connection . '.database'),
        ])) . '</>');
        $this->newLine();
    }

    private function finishPlanOnlyInstall(InstallInputData $inputData): int
    {
        $this->outputPlan($inputData);
        $this->logInstallDebug('finished plan-only command');

        return CommandAlias::SUCCESS;
    }

    /** Shows the person a text they can ask for help with, and the address of the form it goes into. */
    private function offerHelp(): void
    {
        try {
            $step = $this->stage ?? InstallRunState::stoppedStep()->key ?? InstallHelp::BEFORE_FIRST_STEP;
            resolve(InstallCommandPresenter::class)->outputHelp(InstallHelp::for($step, $this->lastError), $this->getOutput());
        } catch (Throwable $throwable) {
            // What stopped the installation is on the screen already, and that is what counts.
            $this->reportShown($throwable);
        }
    }

    /** For an error that is on the screen already: a log that cannot be written must not take its place. */
    private function reportShown(Throwable $throwable): void
    {
        try {
            report($throwable);
        } catch (Throwable) {
            // The person has read what stopped the installation, and that is what counts.
        }
    }

    private function installReporter(): ProgressReporter
    {
        return $this->installReporter ??= MakeInstallProgressReporterAction::run($this, $this->input->isInteractive());
    }

    /** @param array<string> $cachesToClear */
    private function runInstallOrchestration(
        InstallInputData $inputData,
        ProgressReporter $reporter,
        bool $runNpmBuild,
        array $cachesToClear,
    ): int {
        // A fresh install starts from an empty database, whatever it holds now.
        $this->pagesBeforeInstall = $inputData->freshInstall ? 0 : $this->countPages();
        $this->orchestratedFrontendExpected = in_array('capell-app/frontend', [...$inputData->packages, ...$inputData->extraPackages], true);

        try {
            $this->logInstallDebug('running install orchestration');
            OrchestrateInstallAction::run(
                $inputData,
                new InstallOrchestrationData(
                    outputPlan: false,
                    runNpmBuild: $runNpmBuild,
                    cachesToClear: $cachesToClear,
                    resumeCommand: BuildInstallResumeCommandAction::run($inputData, $this->options()),
                    passwordOmitted: false,
                ),
                $reporter,
                $this,
            );
            InstallRunState::completeClosingWork();
            $this->logInstallDebug('install orchestration finished');
        } catch (Throwable $throwable) {
            $this->failureExplained = true;
            $this->lastError = $throwable->getMessage();
            if ($reporter instanceof StepProgressReporter) {
                $reporter->abandon();
            }

            resolve(InstallCommandPresenter::class)->renderFailure($throwable, $this->getOutput(), BuildInstallResumeCommandAction::run($inputData, $this->options()), namesStep: $this->stage === null);
            $this->reportShown($throwable);
            $this->logInstallDebug('install action failed', [
                'exception' => $throwable::class,
                'message' => $throwable->getMessage(),
            ]);

            return CommandAlias::FAILURE;
        }

        $this->logInstallDebug('finished command');

        return CommandAlias::SUCCESS;
    }

    /**
     * @param  Collection<string, PackageData>  $packages
     * @param  array<string>  $languages
     * @param  array<string>  $siteOptions
     * @param  array<NewUserData>  $additionalUsers
     * @param  array<string>  $extraPackages
     */
    private function buildInstallInput(
        string $siteUrl,
        Collection $packages,
        array $languages,
        bool $demo,
        array $siteOptions,
        ?NewUserData $newUser,
        bool $seedDefaultData,
        bool $seedDatabase,
        bool $freshInstall,
        bool $installWelcomeRoute,
        DeveloperToolingChoiceData $developerToolingChoice,
        ?string $selectedThemeKey,
        array $extraPackages,
        bool $generateSitemap,
        ?int $userId = null,
        array $additionalUsers = [],
    ): InstallInputData {
        return resolve(InstallInputFactory::class)->fromResolvedConsoleInput(
            siteUrl: $siteUrl,
            packages: $packages->keys()->all(),
            languages: $languages,
            demoContent: $demo,
            cachesToClear: [],
            generateSitemap: $generateSitemap,
            generateStaticSite: false,
            demoSites: $demo ? $siteOptions : null,
            demoLanguages: $demo ? $languages : null,
            userId: $userId,
            newUser: $newUser,
            seedDefaultData: $seedDefaultData,
            seedDatabase: $seedDatabase,
            freshInstall: $freshInstall,
            installWelcomeRoute: $installWelcomeRoute,
            installDeveloperTooling: $developerToolingChoice->installDeveloperTooling,
            configureBoostDeveloperTooling: $developerToolingChoice->configureBoostDeveloperTooling,
            additionalUsers: $additionalUsers,
            selectedThemeKey: resolve(ThemePackageCandidates::class)->inputThemeKey($selectedThemeKey),
            extraPackages: $extraPackages,
            siteName: $this->siteName,
            presetKey: $this->presetKey,
            publish: false,
            suiteKey: $this->suiteKey,
        );
    }

    private function bootInstallCommand(): ?int
    {
        $this->logInstallDebug('starting command', [
            'interactive' => $this->input->isInteractive(),
        ]);

        // A production application installs unattended, and never deletes data on request.
        if (app()->isProduction()) {
            if ((bool) $this->option('force')) {
                $this->failureExplained = true;
                $this->error((string) __('capell-core::install.force.production_refused'));
                $this->logInstallDebug('production refused --force');

                return CommandAlias::FAILURE;
            }

            $this->input->setInteractive(false);
            $this->basicInstall = false;
            $this->logInstallDebug('production install runs unattended', [
                'interactive' => false,
            ]);
        }

        // Before any work, so a bundle for another installation stops the install with nothing changed.
        $receiptsError = $this->option('plan') ? null : $this->holdInstallReceipts();
        if ($receiptsError !== null) {
            $this->failureExplained = true;
            $this->error($receiptsError);

            return CommandAlias::FAILURE;
        }

        $this->applyDefaultSiteType();

        return $this->applyInstallPresetDefaults();
    }

    private function resolveSiteUrl(): string
    {
        $siteUrl = $this->option('url');
        // The default install reads the address from APP_URL and asks only when that is not a usable address.
        $appUrlIsUsable = $this->basicInstall && InstallSiteUrl::validationError($this->defaultSiteUrl()) === null;
        if ($siteUrl === null && (! $this->input->isInteractive() || $this->option('plan') || $appUrlIsUsable)) {
            $siteUrl = $this->defaultSiteUrl();
            $this->logInstallDebug('using default site url', [
                'site_url' => $siteUrl,
            ]);
        }

        if ($siteUrl === null || $siteUrl === '') {
            $this->logInstallDebug('prompting for site url');
            $this->requireInteractiveOrFail('Site URL', 'Set APP_URL in .env or pass --url=<url>.');
            $siteUrl = text(
                label: __('capell-core::install.site.url_label'),
                default: $this->defaultSiteUrl(),
                required: true,
                validate: InstallSiteUrl::validationError(...),
                hint: __('capell-core::install.site.url_hint'),
            );
        }

        $siteUrl = trim($siteUrl);
        $validationError = InstallSiteUrl::validationError($siteUrl);
        throw_if($validationError !== null, InvalidArgumentException::class, $validationError ?? '');

        // Write the served address to APP_URL too, so the sign-in link, issued in a new process, matches the site.
        if ($this->usesStockLocalAppUrl()
            && $siteUrl === $this->localServedUrl()
            && $siteUrl !== rtrim($this->stringConfigValue(config('app.url')), '/')
            && ! $this->option('plan')) {
            $this->writeAppUrl = true;
        }

        // A site address named with --url becomes APP_URL too, so links and the sign-in link use it.
        if (filled($this->option('url'))
            && InstallSiteUrl::publicUrl($siteUrl) !== rtrim($this->stringConfigValue(config('app.url')), '/')
            && ! $this->option('plan')) {
            $this->writeAppUrl = true;
        }

        $this->logInstallDebug('resolved site url', [
            'site_url' => $siteUrl,
        ]);

        return $siteUrl;
    }

    /**
     * @return Collection<string, PackageData>|null
     */
    private function resolveSelectedPackages(bool $demo, bool $freshInstall): ?Collection
    {
        try {
            $this->logInstallDebug('resolving selected packages');
            $packages = $this->getSelectedPackages();
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->error(trim($invalidArgumentException->getMessage()) !== '' ? $invalidArgumentException->getMessage() : __('capell-core::install.failure.package_selection_no_detail'));
            $this->logInstallDebug('package selection failed', [
                'message' => $invalidArgumentException->getMessage(),
            ]);

            return null;
        }

        $packages = $demo && $this->shouldIncludeDemoPackagesAfterSelection()
            ? $this->includeDemoPackages($packages, $freshInstall)
            : $packages;

        $this->logInstallDebug('resolved selected packages', [
            'packages' => $packages->keys()->values()->all(),
        ]);

        return $packages;
    }

    private function installAdminUrl(): ?string
    {
        return resolve(AdminPanelUrlResolver::class)->resolve();
    }

    /**
     * @return array{0: bool, 1: bool}
     */
    private function freshInstallOptions(): array
    {
        $force = (bool) $this->option('force');

        return [$force, $force];
    }

    private function confirmFreshInstall(bool $forceFreshInstall): bool
    {
        if ($forceFreshInstall) {
            return true;
        }

        if (! $this->input->isInteractive()) {
            $this->warn((string) __('capell-core::install.existing.refused'));

            return false;
        }

        if (confirm('Warning: this will delete all your data. Are you sure?', false)) {
            return true;
        }

        $this->cancelled = true;
        $this->warn('Fresh install cancelled.');
        $this->line(__('capell-core::install.failure.cancelled'));
        $this->line(__('capell-core::install.failure.cancelled_next'));

        return false;
    }

    /**
     * A site already set up here, as opposed to one whose first install stopped part way: rerunning the
     * install finishes that one, so it is not treated as existing data.
     */
    private function holdsExistingSite(): bool
    {
        return $this->siteAlreadyInstalled()
            && ! InstallRunState::hasPendingInitialInstallation()
            && ! InstallRunState::awaitsClosingWork();
    }

    /** The account named with --admin-email, when it already exists: it is used as it is. */
    private function existingAdministratorEmail(): ?string
    {
        $email = $this->option('admin-email');

        if (! is_string($email) || trim($email) === '') {
            return null;
        }

        try {
            /** @var class-string<Model> $userModel */
            $userModel = config('auth.providers.users.model');
            $table = (new $userModel)->getTable();

            return Schema::hasTable($table) && $userModel::query()->where('email', trim($email))->exists() ? trim($email) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function administratorCredentialsAreSafe(?NewUserData $user): bool
    {
        if (CanCreateInstallAdministratorAction::run($user, false)) {
            return true;
        }

        $this->error(__('capell-core::install.demo.production_credentials_refused'));

        return false;
    }

    private function shouldUseFreshDemoDefaults(): bool
    {
        [$freshInstall] = $this->freshInstallOptions();

        $useDefaults = $freshInstall
            && (bool) $this->option('demo')
            && ! FreshInstallDefaults::hasExplicitDemoInput([
                'url' => $this->input->getOption('url'),
                'admin-email' => $this->input->getOption('admin-email'),
                'theme' => $this->input->getOption('theme'),
            ]);

        $this->logInstallDebug('resolved fresh demo defaults', [
            'use_defaults' => $useDefaults,
            'fresh_install' => $freshInstall,
            'interactive' => $this->input->isInteractive(),
        ]);

        return $useDefaults;
    }

    private function shouldInstallDemoContent(): bool
    {
        return (bool) $this->option('demo');
    }

    /**
     * Ask "What are you building?" only when nothing on the command line already decided the package list.
     * Unregistered, non-core extensions cannot go through --packages, so they join the Composer downloads.
     */
    private function applyInteractiveSuiteSelection(): void
    {
        $alreadyDecided = filled($this->option('packages'))
            || $this->option('plan')
            || $this->shouldUseFreshDemoDefaults()
            || filled($this->option('site-type'))
            || $this->optionWasProvidedOnCommandLine('packages');

        if ($alreadyDecided || ! $this->input->isInteractive()) {
            return;
        }

        [$freshInstall] = $this->freshInstallOptions();
        $selection = resolve(InstallSuitePrompter::class)->prompt($freshInstall, $this->resolvedSiteUrl);
        if ($selection === null) {
            return;
        }

        $this->applySuiteSelection($selection);
    }

    /**
     * Turn a suite selection, whether answered at the prompt or named with --site-type, into the
     * package and theme settings the rest of the flow reads. Unregistered,
     * non-core extensions cannot go through --packages, so they join the Composer downloads.
     */
    private function applySuiteSelection(InstallSuiteSelectionData $selection, bool $withPackages = true): void
    {
        $installable = fn (string $packageName): bool => CapellCore::hasPackage($packageName)
            || TrustedCorePackages::contains($packageName);

        if ($withPackages) {
            $this->suiteDownloadPackages = array_values(array_filter(
                $selection->packages,
                fn (string $packageName): bool => ! $installable($packageName),
            ));
            $this->input->setOption('packages', implode(',', array_values(array_filter($selection->packages, $installable))));
        }

        foreach ($selection->skipped as $skipped) {
            $this->warn((string) match ($skipped->reason) {
                InstallSkipReason::NotInPublicChannel => __('capell-core::install.skipped.not_in_public_channel', ['package' => $skipped->package]),
                InstallSkipReason::MayNeedLicence => __('capell-core::install.skipped.may_need_licence', ['package' => $skipped->package]),
                InstallSkipReason::CannotBeDownloaded => __('capell-core::install.skipped.cannot_be_downloaded', ['package' => $skipped->package]),
                InstallSkipReason::LicenceNotStated => __('capell-core::install.skipped.licence_not_stated', ['package' => $skipped->package]),
            });
        }

        $this->suiteThemeKey = $selection->theme;
        $this->suiteKey = $selection->suiteKey;

        // Sample content is only ever added by --demo, whatever the site type suggests.
    }

    /**
     * --site-type=<name> answers "What are you building?" without asking. It supplies the same
     * packages and theme as that answer; --packages and --theme given on the command line still win.
     * Sample content is added only with --demo.
     */
    private function applyInstallPresetDefaults(): ?int
    {
        $key = $this->option('site-type');

        if (! is_string($key) || trim($key) === '') {
            return null;
        }

        try {
            $preset = ResolveInstallPresetAction::run($key);
        } catch (UnknownInstallPreset $unknownInstallPreset) {
            $this->error($unknownInstallPreset->getMessage());
            $this->line($unknownInstallPreset->validKeys === []
                ? __('capell-core::install.preset.none_available')
                : __('capell-core::install.preset.valid', ['presets' => implode(', ', $unknownInstallPreset->validKeys)]));

            return CommandAlias::FAILURE;
        }

        $this->presetKey = $preset->key;
        $this->applySuiteSelection(
            $preset->selection(),
            withPackages: ! $this->optionWasProvidedOnCommandLine('packages'),
        );

        return null;
    }

    /** Runs after the optional spec import, so the imported site's draft pages go live with the rest. */
    /**
     * The default install, and an unattended one given only --admin-email, ask for an account to sign in to, which
     * needs Admin. When nothing else chose the packages, both start from the default site type, so a fresh
     * application gets Admin and Frontend instead of a site nobody can sign in to.
     */
    private function applyDefaultSiteType(): void
    {
        if ($this->input->isInteractive() ? ! $this->basicInstall : blank($this->option('admin-email'))) {
            return;
        }

        foreach (['site-type', 'packages'] as $option) {
            if ($this->option($option) || $this->optionWasProvidedOnCommandLine($option)) {
                return;
            }
        }

        if (resolve(InstallRecommendationRepository::class)->find(InstallSuitePrompter::DEFAULT_SUITE_KEY) !== null) {
            $this->input->setOption('site-type', InstallSuitePrompter::DEFAULT_SUITE_KEY);
        } elseif ($this->basicInstall) {
            $this->input->setOption('packages', 'capell-app/admin,capell-app/frontend');
        }
    }

    private function optionWasProvidedOnCommandLine(string $option): bool
    {
        if ($this->input->hasParameterOption('--' . $option)) {
            return true;
        }

        return $this->input->hasParameterOption('--' . $option . '=');
    }

    /**
     * @param  Collection<string, PackageData>  $packages
     * @return Collection<string, PackageData>
     */
    private function includeDemoPackages(Collection $packages, bool $includeInstalledRequirements): Collection
    {
        return $this->packageSetComposer()->includeDemoPackages($packages, $includeInstalledRequirements);
    }

    private function shouldIncludeDemoPackagesAfterSelection(): bool
    {
        return $this->packageSetComposer()->shouldIncludeDemoPackagesAfterSelection(
            interactive: $this->input->isInteractive(),
            packagesOption: $this->option('packages'),
            useFreshDemoPackageDefaults: $this->shouldUseFreshDemoPackageDefaults(),
        );
    }

    private function shouldUseFreshDemoPackageDefaults(): bool
    {
        return $this->shouldUseFreshDemoDefaults() && ! $this->input->isInteractive();
    }

    /**
     * @return array<int, string>
     */
    private function resolveLanguages(): array
    {
        // Sample content is one site in the application's language. Add languages after install.
        return [config('app.locale', 'en')];
    }

    /**
     * @return array<int, string>
     */
    private function resolveSites(): array
    {
        // Sample content is one site. Add sites after install.
        return [$this->siteName ?? InstallSiteName::fallback()];
    }

    /**
     * @return array<int, string>|null
     */
    private function parseListOption(string $optionName): ?array
    {
        $option = $this->option($optionName);

        if (is_string($option)) {
            $values = array_values(array_filter(
                array_map(trim(...), explode(',', $option)),
                static fn (string $value): bool => $value !== '',
            ));

            return $values !== [] ? $values : null;
        }

        if (is_array($option)) {
            $values = array_values(array_filter(
                array_map(
                    static fn (mixed $value): string => trim((string) $value),
                    $option,
                ),
                static fn (string $value): bool => $value !== '',
            ));

            return $values !== [] ? $values : null;
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function installTimePackageNamesFromSelection(): array
    {
        return array_values(array_unique([
            ...$this->packageSetComposer()->installTimePackageNames(
                selectedPackageNames: $this->parseListOption('packages') ?? [],
                installAllPackages: $this->shouldInstallAllPackages(),
            ),
            ...$this->suiteDownloadPackages,
        ]));
    }

    private function userPrompter(): InstallUserPrompter
    {
        return new InstallUserPrompter(
            writeError: function (string $message): void {
                $this->error($message);
            },
            logDebug: function (string $message, array $context): void {
                $this->logInstallDebug($message, $context);
            },
            requireInteractiveOrFail: function (string $requirement, string $hint): void {
                $this->requireInteractiveOrFail($requirement, $hint);
            },
        );
    }

    /**
     * Issue the one-time sign-in link for an administrator whose password the install generated. The link
     * is printed once for the person at the terminal and never written to the handoff file.
     */
    private function issueSignInLink(): ?string
    {
        if ($this->signInLinkEmail === null) {
            return null;
        }

        // A new process: on a fresh application Admin was installed by this run, so its command
        // and routes are not loaded in this one.
        $lines = [];

        // Only a local site keeps the browser signed in. Anywhere else the link lasts one session, as any
        // other link from this command does.
        $remember = app()->environment('local') ? ['--remember'] : [];

        try {
            $exitCode = resolve(ArtisanSubprocessRunner::class)->run(
                [self::SIGN_IN_LINK_COMMAND, $this->signInLinkEmail, ...$remember, '--no-interaction'],
                function (string $line) use (&$lines): void {
                    $lines[] = trim($line);
                },
                timeout: 60,
                // This process loaded APP_URL at boot, and the child would inherit that value over the
                // address the install has just written to .env, so the link would point at the wrong host.
                environment: ['APP_URL' => (string) config('app.url')],
            );
        } catch (Throwable $throwable) {
            $this->logInstallDebug('sign-in link failed', ['message' => $throwable->getMessage()]);

            return null;
        }

        if ($exitCode !== CommandAlias::SUCCESS) {
            $this->logInstallDebug('sign-in link failed', ['exit_code' => $exitCode]);

            return null;
        }

        $links = array_values(array_filter(
            $lines,
            static fn (string $line): bool => str_starts_with($line, 'http://') || str_starts_with($line, 'https://'),
        ));

        return $links === [] ? null : $links[array_key_last($links)];
    }

    private function stringConfigValue(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private function countPages(): int
    {
        return Schema::hasTable((new Page)->getTable()) ? Page::query()->withoutGlobalScopes()->count() : 0;
    }

    private function defaultSiteUrl(): string
    {
        // A local application with Laravel's stock APP_URL (empty, or http://localhost with no port) is offered
        // the address it is served at, so the printed links open. Any other environment keeps its
        // value, so an unattended install refuses instead of guessing.
        return $this->usesStockLocalAppUrl() ? $this->localServedUrl() : $this->stringConfigValue(config('app.url'));
    }

    private function localServedUrl(): string
    {
        // Sail marks its container with LARAVEL_SAIL and publishes the application on port 80.
        return Env::get('LARAVEL_SAIL') ? self::SAIL_URL : self::SERVE_URL;
    }

    private function usesStockLocalAppUrl(): bool
    {
        return app()->environment('local')
            && in_array(rtrim($this->stringConfigValue(config('app.url')), '/'), ['', 'http://localhost'], true);
    }

    private function recordManualInstallChange(string $message): void
    {
        $this->manualInstallChanges[] = $message;
    }

    /**
     * @return array{?string, ?int}
     */
    private function resolveThemeSelection(): array
    {
        return $this->packageSetComposer()->resolveThemeSelection(
            themeOption: $this->option('theme'),
            interactive: $this->promptsForExtras(),
            useFreshDemoDefaults: $this->shouldUseFreshDemoDefaults(),
            writeError: function (string $message): void {
                $this->error($message);
            },
            preferredThemeKey: $this->suiteThemeKey,
        );
    }

    /**
     * @param  Collection<string, PackageData>  $selectedPackages
     * @return array{Collection<string, PackageData>, array<int, string>}
     */
    private function includeSelectedThemePackage(Collection $selectedPackages, ?string $selectedThemeKey, bool $includeInstalledRequirements): array
    {
        return $this->packageSetComposer()->includeSelectedThemePackage(
            $selectedPackages,
            $selectedThemeKey,
            $includeInstalledRequirements,
        );
    }

    private function packageSetComposer(): InstallPackageSetComposer
    {
        return resolve(InstallPackageSetComposer::class);
    }

    private function isInstalled(): bool
    {
        foreach (CapellCore::getModels() as $modelClass) {
            if (! Schema::hasTable((new $modelClass)->getTable())) {
                return false;
            }
        }

        return Site::query()->count() !== 0;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logInstallDebug(string $event, array $context = []): void
    {
        if (config('capell.install.debug') !== true) {
            return;
        }

        Log::debug('capell.install: ' . $event, [
            ...$context,
            'force_option' => $this->input->hasOption('force')
                ? $this->input->getOption('force')
                : null,
            'demo_option' => $this->input->hasOption('demo')
                ? $this->input->getOption('demo')
                : null,
            'packages_option' => $this->input->hasOption('packages')
                ? $this->input->getOption('packages')
                : null,
            'theme_option' => $this->input->hasOption('theme')
                ? $this->input->getOption('theme')
                : null,
            'url_option' => $this->input->hasOption('url')
                ? $this->input->getOption('url')
                : null,
        ]);
    }
}
