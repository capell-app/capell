<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Actions\Install\BuildAndAnnounceInstallSpecAction;
use Capell\Core\Actions\Install\BuildInstallFrontendAssetsAction;
use Capell\Core\Actions\Install\BuildInstallHandoffAction;
use Capell\Core\Actions\Install\BuildInstallResumeCommandAction;
use Capell\Core\Actions\Install\BuildInstallReviewAction;
use Capell\Core\Actions\Install\CanCreateInstallAdministratorAction;
use Capell\Core\Actions\Install\DetectInitialInstallationAction;
use Capell\Core\Actions\Install\EnsureDatabaseExistsAction;
use Capell\Core\Actions\Install\FindTableCollisionsAction;
use Capell\Core\Actions\Install\IsPrivateSiteSpecFileAction;
use Capell\Core\Actions\Install\MakeInstallProgressReporterAction;
use Capell\Core\Actions\Install\OrchestrateInstallAction;
use Capell\Core\Actions\Install\PrepareInstallApplicationAction;
use Capell\Core\Actions\Install\PublishInstalledSiteAction;
use Capell\Core\Actions\Install\ResolveInstallFirstPageStatusAction;
use Capell\Core\Actions\Install\ResolveInstallPresetAction;
use Capell\Core\Actions\Install\ResolveTableCollisionsAction;
use Capell\Core\Actions\Install\RunArtisanCommandAction;
use Capell\Core\Actions\Install\RunInstallPreflightChecksAction;
use Capell\Core\Actions\Install\SaveInstallProfileAction;
use Capell\Core\Actions\Install\UpdateInstallAppUrlAction;
use Capell\Core\Actions\Install\WriteInstallHandoffAction;
use Capell\Core\Actions\Install\WriteTableConfigurationAction;
use Capell\Core\Actions\RemovePackageAction;
use Capell\Core\Console\Commands\Concerns\DescribesCommandOptions;
use Capell\Core\Console\Commands\Concerns\HasPackageSelection;
use Capell\Core\Console\Commands\Concerns\PromptsWithOptionFallback;
use Capell\Core\Contracts\AdminPanelUrlResolver;
use Capell\Core\Contracts\InstallOrchestrationHost;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Contracts\StepProgressReporter;
use Capell\Core\Data\Install\DeveloperToolingChoiceData;
use Capell\Core\Data\Install\InstallOrchestrationData;
use Capell\Core\Data\Install\InstallProfileData;
use Capell\Core\Data\Install\InstallRunResultData;
use Capell\Core\Data\Install\InstallSuiteSelectionData;
use Capell\Core\Data\Install\TableCollisionData;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Data\NewUserData;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\FirstRun\GuidedSetupTrack;
use Capell\Core\Enums\InstallSkipReason;
use Capell\Core\Exceptions\NonInteractiveInputRequiredException;
use Capell\Core\Exceptions\UnknownInstallPreset;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Filesystem\AbsolutePath;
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
use Capell\Core\Support\Install\InstallInputFactory;
use Capell\Core\Support\Install\InstallPatchConfirmation;
use Capell\Core\Support\Install\InstallPatchContext;
use Capell\Core\Support\Install\InstallPatchRegistry;
use Capell\Core\Support\Install\InstallPlan;
use Capell\Core\Support\Install\InstallProfileRepository;
use Capell\Core\Support\Install\InstallRecommendationRepository;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\InstallSiteName;
use Capell\Core\Support\Install\InstallSiteUrl;
use Capell\Core\Support\Install\RemembersInstallPatchDecision;
use Capell\Core\Support\Install\ThemePackageCandidates;
use Capell\Core\Support\Install\WelcomeRouteInstaller;
use Capell\Core\Support\Packages\TrustedCorePackages;
use Capell\Core\Support\Patching\PatchStatus;
use Capell\Core\Support\Process\ArtisanSubprocessRunner;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Env;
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
    use PromptsWithOptionFallback;

    private const string SIGN_IN_LINK_COMMAND = 'capell:admin-login-link';

    private const string ADMIN_PACKAGE = 'capell-app/admin';

    private const string SERVE_URL = 'http://localhost:8000';

    private const string SAIL_URL = 'http://localhost';

    private const string INSTALL_PERMISSIONS_DOC_URL = 'https://docs.capell.app/getting-started/install/#install-time-write-permissions';

    /**
     * Options kept working for scripts written before --preset and --packages covered them.
     *
     * @var array<string, string>
     */
    private const array DEPRECATED_OPTIONS = [
        'minimal' => '--packages=capell-app/admin,capell-app/frontend',
        'profile' => '--preset',
        'recommendation' => '--preset',
        'recommendation-action' => '--preset or --packages',
        'package-mode' => '--packages',
        'all-packages' => '--packages',
    ];

    /** @var string */
    protected $signature = 'capell:install
        {--preset= : Site type to start from: its packages, theme and sample content (for example marketing, blog or docs)}
        {--site-name= : Name of the site (defaults to APP_NAME)}
        {--email= : Your email. Install creates your account and ends with a one-time sign-in link}
        {--demo : Add sample content: one site in the application language. Add --sites or --languages for more}
        {--packages= : Comma-separated package names to install instead of a site type}
        {--plan : Print the install plan and exit without changing anything}
        {--customise : Answer the detailed questions instead of the defaults}
        {--fresh= : Delete all tables and data, then install; pass force to skip the confirmation}
        {--url= : Advanced: site address, when APP_URL is not the right one}
        {--theme= : Advanced: theme key to activate when more than one theme is available}
        {--name= : Advanced: name for the first user (use with --email and --password)}
        {--password= : Advanced: password for the first user (use with --name and --email)}
        {--user= : Advanced: existing user email or ID to own the generated content}
        {--sites= : Advanced: comma-separated demo site names}
        {--languages= : Advanced: comma-separated demo language codes}
        {--spec= : Advanced: path to a site spec requiring site, theme.key, and at least one page}
        {--publish : Advanced: publish the new site\'s draft pages at the end of the install}
        {--production : Advanced: unattended production-safe mode; forces --no-interaction and refuses --fresh}
        {--handoff-json= : Advanced: write the redacted install handoff to a JSON file}
        {--update-app-url : Advanced: set APP_URL to the site address}
        {--build-assets : Advanced: install frontend dependencies and build assets after confirmation}
        {--no-frontend-build : Advanced: skip the frontend build at the end of the install}
        {--save-profile= : Advanced: save the reviewed non-secret settings to a named profile}
        {--allow-demo-credentials : Advanced: allow the known demo administrator credentials in production}
        {--table-prefix= : Advanced: prefix for Capell database tables}
        {--table-alias=* : Advanced: map a table to a new name as name=alias}
        {--remove-installer : Advanced: remove capell-app/installer after a successful install}
        {--seed : Advanced: run the application database seeder after installing}
        {--no-seed-default-data : Advanced: skip default site, language, content type and page setup}
        {--role-users : Advanced: create example users for common admin roles}
        {--role-user-password= : Advanced: password for the example role users}
        {--no-side-effects : Advanced: skip all real sub-commands and side effects}
        {--clear-cache : Advanced: clear caches without asking}
        {--generate-sitemap : Advanced: generate sitemaps}
        {--install-welcome-route : Advanced: remove the Laravel welcome route so Capell serves the homepage}
        {--developer-tooling : Advanced: install Laravel Boost and Capell Agent Bridge developer tooling}
        {--no-boost-install : Advanced: install developer tooling packages without running boost:install}
        {--minimal : Deprecated: use --packages=capell-app/admin,capell-app/frontend}
        {--profile= : Deprecated: use --preset}
        {--recommendation= : Deprecated: use --preset}
        {--recommendation-action= : Deprecated: use --preset or --packages}
        {--package-mode= : Deprecated: use --packages}
        {--all-packages : Deprecated: use --packages}
    ';

    /** @var string */
    protected $description = 'Install Capell: asks for the site name, site type and your email, then sets up everything else.';

    /** @var array<int, string> */
    private array $manualInstallChanges = [];

    private ?InstallProfileData $installProfile = null;

    private bool $orchestratedSeedDefaultData = true;

    private int $pagesBeforeInstall = 0;

    private bool $orchestratedBuildAssets = false;

    private bool $orchestratedFrontendExpected = false;

    /** @var array<int, bool> */
    private array $reviewedPatchChoices = [];

    /**
     * Answers typed at the review prompt, persisted only once the install proceeds.
     *
     * @var array<int, array{patch: RemembersInstallPatchDecision, accepted: bool}>
     */
    private array $promptedPatchDecisions = [];

    private bool $configureHomepage = false;

    /** @var list<string> Suite extensions that are not installed yet and must be downloaded with Composer. */
    private array $suiteDownloadPackages = [];

    /** The chosen suite's theme, offered as the default of the theme question rather than forced. */
    private ?string $suiteThemeKey = null;

    private ?string $resolvedSiteUrl = null;

    private bool $basicInstall = false;

    private ?string $siteName = null;

    private ?string $presetKey = null;

    /** The install suite the run started from, whether it was chosen at the prompt or named with --preset. */
    private ?string $suiteKey = null;

    /** Whether the chosen suite starts with sample content; null when it has no preference. */
    private ?bool $sampleContentDefault = null;

    private bool $restartReview = false;

    private bool $wizardBooted = false;

    private bool $freshConfirmed = false;

    private bool $editAdministrator = false;

    private ?DeveloperToolingChoiceData $toolingChoice = null;

    private ?bool $buildAssetsChoice = null;

    private ?bool $removeInstallerChoice = null;

    private ?bool $homepageChoice = null;

    /** @var list<string>|null */
    private ?array $cacheChoices = null;

    private bool $failureExplained = false;

    private ?ProgressReporter $installReporter = null;

    /** The new administrator whose password the install generated, so the summary ends with a one-time sign-in link. */
    private ?string $signInLinkEmail = null;

    private bool $adminInstalledByThisRun = false;

    public function handle(): int
    {
        $this->failureExplained = false;
        $this->installReporter = null;
        $this->toolingChoice = null;
        $this->buildAssetsChoice = null;
        $this->removeInstallerChoice = null;
        $this->homepageChoice = null;
        $this->cacheChoices = null;
        $this->reviewedPatchChoices = [];
        $this->promptedPatchDecisions = [];
        $this->wizardBooted = false;
        $this->freshConfirmed = false;
        $this->editAdministrator = false;
        $this->basicInstall = $this->usesBasicInstall();
        $this->suiteDownloadPackages = [];
        $this->suiteThemeKey = null;
        $this->siteName = null;
        $this->presetKey = null;
        $this->suiteKey = null;
        $this->sampleContentDefault = null;
        $this->manualInstallChanges = [];
        $this->signInLinkEmail = null;
        $this->adminInstalledByThisRun = false;

        foreach (self::DEPRECATED_OPTIONS as $option => $replacement) {
            if ($this->option($option) || $this->optionWasProvidedOnCommandLine($option)) {
                $this->warn(__('capell-core::install.deprecated_option', ['option' => '--' . $option, 'replacement' => $replacement]));
            }
        }

        if ($this->option('minimal')) {
            $conflicts = $this->minimalConflicts();

            if ($conflicts !== []) {
                $this->error(__('capell-core::install.minimal.conflict'));
                $this->line(__('capell-core::install.minimal.remove', ['options' => implode(', ', $conflicts)]));

                return CommandAlias::FAILURE;
            }

            $this->input->setOption('packages', 'capell-app/admin,capell-app/frontend');

            if (blank($this->option('theme'))) {
                $this->input->setOption('theme', ThemePackageCandidates::FOUNDATION_KEY);
            }
        }

        do {
            $this->restartReview = false;
            $result = $this->runWizard();
        } while ($this->restartReview);

        if ($result !== CommandAlias::SUCCESS && ! $this->failureExplained) {
            $this->newLine();
            $this->error(__('capell-core::install.failure.unexplained'));
            $this->line(__('capell-core::install.failure.next_action'));
        }

        return $result;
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
        $this->line(__('capell-core::install.review.build_assets'));

        try {
            BuildInstallFrontendAssetsAction::run($this->installReporter(), frontendExpected: $this->orchestratedFrontendExpected);
            $this->info('Production build completed successfully.');
        } catch (RuntimeException $runtimeException) {
            $this->error(__('capell-core::install.recovery.build_failed'));
            $this->line($runtimeException->getMessage());

            throw $runtimeException;
        }
    }

    #[Override]
    public function removeInstaller(): void
    {
        try {
            RemovePackageAction::run($this->installerPackageName());
            $this->info('Capell installer package removed successfully.');
        } catch (RuntimeException $runtimeException) {
            $this->error('Unable to remove the Capell installer package.');
            $this->line($runtimeException->getMessage());
        }
    }

    #[Override]
    public function prepareApplication(InstallInputData $inputData, ProgressReporter $reporter): void
    {
        if (filled($this->option('save-profile'))) {
            SaveInstallProfileAction::run($inputData, (string) $this->option('save-profile'), $this->orchestratedBuildAssets);
        }

        if ($this->option('update-app-url')) {
            UpdateInstallAppUrlAction::run($inputData->siteUrl);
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
    }

    #[Override]
    public function reportManualChanges(): void
    {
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
        if (! $this->getApplication()?->has('filament:upgrade')) {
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

        $specOption = $this->option('spec');

        BuildAndAnnounceInstallSpecAction::run(
            is_string($specOption) ? $specOption : null,
            $this->orchestratedSeedDefaultData,
        );

        if ($inputData->publish) {
            $this->publishInstalledSite($inputData);
        }

        $frontendSelected = in_array('capell-app/frontend', $result->selectedPackages, true)
            || in_array(InstallPlan::packageAfterInstallStepKey('capell-app/frontend'), $result->completedSteps, true);
        $this->orchestratedFrontendExpected = $frontendSelected;
        if ($this->input->isInteractive()) {
            // Nested Artisan calls reconfigure the shared Prompts output and input state.
            $this->configurePrompts($this->input);
        }

        $handoff = BuildInstallHandoffAction::run(
            inputData: $inputData,
            result: $result,
            adminUrl: $this->installAdminUrl(),
            firstPageStatus: ResolveInstallFirstPageStatusAction::run($inputData->siteUrl),
            warnings: array_values(array_unique($this->manualInstallChanges)),
            adminEmail: $inputData->newUser?->email,
            addedPages: $this->countPages() > $this->pagesBeforeInstall,
        );
        $handoffJson = $this->option('handoff-json');

        if (is_string($handoffJson) && trim($handoffJson) !== '') {
            $handoffPath = AbsolutePath::is($handoffJson)
                ? $handoffJson
                : base_path($handoffJson);

            WriteInstallHandoffAction::run($handoff, $handoffPath);
        }

        $wroteJson = is_string($handoffJson) && trim($handoffJson) !== '';

        if ($this->output->isVerbose()) {
            resolve(InstallCommandPresenter::class)->outputHandoff($handoff, $wroteJson, $this->getOutput(), $this->outputComponents());

            $signInLink = $this->issueSignInLink();
            if ($signInLink !== null) {
                $this->line(__('capell-core::install.handoff.summary.admin') . ': ' . OutputFormatter::escape($signInLink));
                $this->line(__('capell-core::install.handoff.summary.sign_in_link_note', ['email' => $this->signInLinkEmail ?? '']));
            }

            return;
        }

        resolve(InstallCommandPresenter::class)->outputSummary($handoff, $wroteJson, $this->getOutput(), $this->issueSignInLink(), $this->signInLinkEmail);
    }

    protected function shouldInstallAllPackages(): bool
    {
        if ($this->option('all-packages')) {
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
        $this->configureHomepage = false;
        if (! $this->wizardBooted) {
            $bootExitCode = $this->bootInstallCommand();
            if ($bootExitCode !== null) {
                return $bootExitCode;
            }

            $this->wizardBooted = true;
        }

        $planOnly = $this->option('plan');
        $noSideEffects = $this->option('no-side-effects');
        [$freshInstall, $forceFreshInstall] = $this->freshInstallOptions();
        $demo = $this->shouldInstallDemoContent();
        $userEmailOption = $this->option('user');
        $clearCache = $this->option('clear-cache');
        $generateSitemap = $this->option('generate-sitemap');
        $seedDatabase = (bool) $this->option('seed');
        $seedDefaultData = ! $this->option('no-seed-default-data');

        $this->writeCommandIntro(
            'install Capell',
            resolve(InstallCommandPresenter::class)->introDetails(
                $freshInstall,
                $forceFreshInstall,
                $demo,
                $planOnly,
                $noSideEffects,
            ),
        );

        // A fresh SQLite project has no database file until the installer creates it, and the wizard reads from it.
        if (! $planOnly && ! $noSideEffects) {
            EnsureDatabaseExistsAction::run($this->installReporter());
        }

        if ($noSideEffects && ! $planOnly) {
            $this->info('Skipping all side effects (--no-side-effects).');

            return CommandAlias::SUCCESS;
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

        if (! $this->basicInstall && ! $this->option('customise') && ! $planOnly && $this->input->isInteractive() && $this->isInstalled()
            && ! $freshInstall
            && confirm(__('capell-core::install.review.reinstall_label'), false)
        ) {
            $freshInstall = true;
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

        if ($this->basicInstall || $this->option('customise')) {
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

        if ($this->basicInstall) {
            $this->applyInteractiveSuiteSelection();
        }

        $this->siteName = $this->resolveSiteName();
        $siteUrl = $this->resolveSiteUrl();
        $this->resolvedSiteUrl = $siteUrl;
        if (! $this->basicInstall) {
            $this->applyInteractiveSuiteSelection();
        }

        $this->askSampleContent();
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
        // On a fresh application Admin, and its sign-in link command, arrive during this install,
        // so whether a link can end the install depends on what this run installs.
        $this->adminInstalledByThisRun = in_array(self::ADMIN_PACKAGE, [
            ...$packages->keys()->all(),
            ...$installTimePackageNames,
            ...$themeExtraPackages,
            ...$this->suiteDownloadPackages,
        ], true);
        // The person's own answers decide the administrator only once the packages are known.
        $userPrompter = $this->userPrompter();
        $newUser = $this->editAdministrator ? null : $userPrompter->newUserFromOptions(
            $this->option('name'),
            $this->option('email'),
            $this->option('password'),
        );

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
        $this->configureHomepage = ! $planOnly && $hasFrontend && ! $this->option('install-welcome-route')
            && ! $this->basicInstall && $this->input->isInteractive() && resolve(WelcomeRouteInstaller::class)->canInstall();
        $installWelcomeRoute = $planOnly
            ? $hasFrontend && $this->option('install-welcome-route')
            : ($this->homepageChoice ??= resolve(InstallPostInstallOptionResolver::class)->resolveWelcomeRoute(
                hasFrontend: $hasFrontend,
                installWelcomeRouteOption: (bool) $this->option('install-welcome-route'),
                interactive: $this->promptsForExtras(),
                welcomeRouteInstaller: resolve(WelcomeRouteInstaller::class),
            ));
        $this->logInstallDebug('resolved welcome route option', [
            'has_frontend' => $hasFrontend,
            'install_welcome_route' => $installWelcomeRoute,
        ]);

        if ($planOnly) {
            $this->logInstallDebug('building plan-only input');
            $developerToolingChoice = resolve(InstallPostInstallOptionResolver::class)->resolveDeveloperToolingChoiceForPlan(
                developerToolingRequested: (bool) $this->option('developer-tooling'),
                skipBoostInstall: (bool) $this->option('no-boost-install'),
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

            $planAdditionalUsers = $this->option('role-users')
                ? resolve(InstallInputFactory::class)->exampleRoleUsers((string) ($this->option('role-user-password') ?? ''))
                : [];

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
                $hasFrontend && (bool) $this->option('build-assets'),
                (bool) $this->option('remove-installer'),
                $clearCache || $freshInstall ? ['all'] : resolve(InstallCacheOptionResolver::class)->defaultKeys(
                    resolve(InstallCacheOptionResolver::class)->availableOptions(fn (string $command): bool => $this->getApplication()?->has($command) === true),
                ),
            );

            $this->info(__('capell-core::install.review.plan_hint'));

            return $this->finishPlanOnlyInstall($inputData);
        }

        $this->logInstallDebug('resolving admin user');

        try {
            [$userId, $resolvedNewUser, $exitCode] = $userPrompter->resolveUserInput(
                $userEmailOption,
                $newUser,
                $freshInstall,
                $this->shouldUseFreshDemoDefaults(),
            );
        } catch (NonInteractiveInputRequiredException $nonInteractiveInputRequiredException) {
            // Name every missing option in one run instead of failing again at the role-user step.
            throw $this->roleUserPasswordIsMissing()
                ? $nonInteractiveInputRequiredException->withAlsoRequired('Pass --role-user-password=<password> when using --role-users.')
                : $nonInteractiveInputRequiredException;
        }

        if ($exitCode !== null) {
            $this->logInstallDebug('admin user resolution failed', [
                'exit_code' => $exitCode,
            ]);

            return $exitCode;
        }

        if (! $this->administratorCredentialsAreSafe($resolvedNewUser)) {
            return CommandAlias::FAILURE;
        }

        $this->editAdministrator = false;
        $this->signInLinkEmail = $userPrompter->generatedPasswordEmailFor($resolvedNewUser);
        $this->logInstallDebug('resolved admin user', [
            'user_id' => $userId,
            'new_user_email' => $resolvedNewUser?->email,
        ]);

        [$additionalUsers, $additionalUsersExitCode] = $userPrompter->resolveAdditionalUsersInput(
            (bool) $this->option('role-users'),
            $this->option('role-user-password'),
            resolve(InstallInputFactory::class),
        );
        if ($additionalUsersExitCode !== null) {
            $this->logInstallDebug('additional user resolution failed', [
                'exit_code' => $additionalUsersExitCode,
            ]);

            return $additionalUsersExitCode;
        }

        $this->logInstallDebug('resolved additional users', [
            'count' => count($additionalUsers),
        ]);

        $developerToolingChoice = $this->toolingChoice ??= resolve(InstallPostInstallOptionResolver::class)->resolveDeveloperToolingChoice(
            developerToolingRequested: (bool) $this->option('developer-tooling'),
            skipBoostInstall: (bool) $this->option('no-boost-install'),
            developerToolingInstalled: resolve(DeveloperToolingInstallationState::class)->isInstalled(),
            interactive: $this->promptsForExtras(),
            useFreshDemoDefaults: $this->shouldUseFreshDemoDefaults(),
        );
        $this->logInstallDebug('resolved developer tooling', [
            'install_developer_tooling' => $developerToolingChoice->installDeveloperTooling,
            'configure_boost_developer_tooling' => $developerToolingChoice->configureBoostDeveloperTooling,
        ]);

        $runNpmBuild = ! $this->option('no-frontend-build') && ($hasFrontend && ($this->option('build-assets') || $this->buildsFrontendByDefault()) || ($this->buildAssetsChoice ??= resolve(InstallPostInstallOptionResolver::class)->shouldRunNpmBuild(
            hasFrontend: $hasFrontend,
            interactive: $this->promptsForExtras(),
            useFreshDemoDefaults: $this->shouldUseFreshDemoDefaults(),
        )));
        $removeInstallerPackage = $this->removeInstallerChoice ??= resolve(InstallPostInstallOptionResolver::class)->shouldRemoveInstallerPackage(
            installerPackageInstalled: CapellCore::hasPackage($this->installerPackageName()),
            removeInstallerOption: (bool) $this->option('remove-installer'),
            interactive: $this->promptsForExtras(),
            useFreshDemoDefaults: $this->shouldUseFreshDemoDefaults(),
        );
        $this->logInstallDebug('resolved post-install side effects', [
            'run_npm_build' => $runNpmBuild,
            'remove_installer_package' => $removeInstallerPackage,
        ]);

        $cacheOptions = resolve(InstallCacheOptionResolver::class);
        $cachesToClear = $this->cacheChoices ??= ($this->basicInstall || $this->option('minimal') || (! $this->input->isInteractive() && ! $clearCache && ! $freshInstall))
            ? $cacheOptions->defaultKeys($cacheOptions->availableOptions(fn (string $command): bool => $this->getApplication()?->has($command) === true))
            : array_values($cacheOptions->resolve(
                (bool) $clearCache,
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

        $this->outputInstallReview($inputData, $runNpmBuild, $removeInstallerPackage, $cachesToClear);
        $this->outputPlan($inputData, collapse: true);
        $this->outputFreshInstallWarning($inputData);

        if (! $this->reviewInstallation($inputData)) {
            foreach ($originalTableConfig as $key => $value) {
                config()->set($key, $value);
            }

            $this->info(__('capell-core::install.review.cancelled'));

            return CommandAlias::SUCCESS;
        }

        if ($this->restartReview) {
            foreach ($originalTableConfig as $key => $value) {
                config()->set($key, $value);
            }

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

        if ($this->configureHomepage) {
            resolve(InstallPostInstallOptionResolver::class)->configureWelcomeRoute(
                resolve(WelcomeRouteInstaller::class),
                $installWelcomeRoute,
                function (string $message): void {
                    $this->recordManualInstallChange($message);
                },
                function (string $message): void {
                    $this->warn($message);
                },
            );
        }

        return $this->runInstallOrchestration(
            inputData: $inputData,
            reporter: $reporter,
            seedDefaultData: $seedDefaultData,
            runNpmBuild: $runNpmBuild,
            removeInstallerPackage: $removeInstallerPackage,
            cachesToClear: $cachesToClear,
        );
    }

    private function roleUserPasswordIsMissing(): bool
    {
        $password = $this->option('role-user-password');

        return ! $this->input->isInteractive()
            && (bool) $this->option('role-users')
            && (! is_string($password) || $password === '');
    }

    /**
     * @param  list<string>  $packages
     * @return array<string, string>
     */
    private function chooseCollisionTableNames(array $packages): array
    {
        $collisions = FindTableCollisionsAction::run($packages);
        $prefixOption = $this->option('table-prefix');
        $prefix = is_string($prefixOption) && $prefixOption !== '' ? $prefixOption : null;
        $aliases = [];
        foreach ((array) $this->option('table-alias') as $option) {
            $parts = explode('=', (string) $option, 2);
            throw_unless(count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '', RuntimeException::class, (string) __('capell-core::install.tables.invalid_option'));
            $aliases[$parts[0]] = $parts[1];
        }

        if ($collisions !== [] && $prefix === null && $aliases === [] && $this->input->isInteractive()) {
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
    private function outputInstallReview(InstallInputData $inputData, bool $runNpmBuild, bool $removeInstaller, array $cachesToClear): void
    {
        $patchLabels = [];
        if ($this->option('update-app-url')) {
            $patchLabels[] = __('capell-core::install.simple.app_url_change', ['url' => InstallSiteUrl::publicUrl($inputData->siteUrl)]);
        } elseif ($inputData->siteUrl !== $this->defaultSiteUrl()) {
            $patchLabels[] = __('capell-core::install.simple.app_url_keep');
        }

        if (filled($this->option('save-profile'))) {
            $patchLabels[] = __('capell-core::install.simple.profile_change', ['name' => (string) $this->option('save-profile')]);
        }

        $patchLabels = [...$patchLabels, ...($this->configureHomepage
            ? [__('capell-core::install.review.homepage_env', ['value' => $inputData->installWelcomeRoute ? 'true' : 'false'])]
            : [])];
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
                $prompted = $reviewed === null && ! ($this->basicInstall || $this->option('minimal') || ! $this->input->isInteractive() || $this->shouldUseFreshDemoDefaults() || $this->option('plan'));
                $accepted = $reviewed ?? ($prompted
                    ? confirm(label: $confirmation->label, default: $confirmation->default, hint: $confirmation->hint ?? '')
                    : $confirmation->default);
                $this->reviewedPatchChoices[spl_object_id($confirmation)] = $accepted;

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

        $review = BuildInstallReviewAction::run($inputData, $runNpmBuild, $removeInstaller, $cachesToClear, $patchLabels);
        $this->newLine();
        $this->renderInstallReview($review->items, $review->lists);
        $this->newLine();
    }

    /**
     * The options that name packages, content or tooling by hand, which a fixed --minimal install refuses.
     *
     * @return list<string>
     */
    private function minimalConflicts(): array
    {
        $conflicts = [];

        foreach (['customise', 'demo', 'packages', 'package-mode', 'all-packages', 'profile', 'preset', 'recommendation', 'recommendation-action', 'developer-tooling', 'install-welcome-route'] as $option) {
            if ($this->option($option) || $this->optionWasProvidedOnCommandLine($option)) {
                $conflicts[] = '--' . $option;
            }
        }

        return $conflicts;
    }

    /** Only the detailed flow asks about tooling, the homepage, the installer package and the frontend build. */
    private function promptsForExtras(): bool
    {
        return $this->input->isInteractive() && ! $this->basicInstall && ! $this->option('minimal');
    }

    /**
     * The default, --minimal and flag-driven or non-interactive installs end with a built frontend, so serving
     * the site needs no second command. Only the detailed --customise flow asks instead.
     */
    private function buildsFrontendByDefault(): bool
    {
        if ($this->option('no-frontend-build')) {
            return false;
        }

        if ($this->basicInstall) {
            return true;
        }

        if ($this->option('minimal')) {
            return true;
        }

        return ! $this->promptsForExtras();
    }

    private function resolveSiteName(): ?string
    {
        $siteName = $this->option('site-name');

        if (! is_string($siteName) || trim($siteName) === '') {
            $asksForSiteName = $this->basicInstall || (bool) $this->option('customise');

            if (! $asksForSiteName || ! $this->input->isInteractive() || $this->option('plan')) {
                return null;
            }

            $siteName = text(
                label: __('capell-core::install.site.name_label'),
                default: InstallSiteName::fallback(),
                required: true,
                validate: InstallSiteName::validationError(...),
                hint: __('capell-core::install.site.name_hint'),
            );
        }

        $siteName = trim($siteName);
        $validationError = InstallSiteName::validationError($siteName);
        throw_if($validationError !== null, InvalidArgumentException::class, $validationError ?? '');

        return $siteName;
    }

    /**
     * The default interactive install adds sample content when the chosen site type starts with it,
     * without asking, unless the site is already installed: adding sample pages to a site people
     * have already been editing would surprise them.
     */
    private function askSampleContent(): void
    {
        if (! $this->basicInstall || ! $this->input->isInteractive() || $this->option('minimal') || $this->siteAlreadyInstalled()) {
            return;
        }

        $this->input->setOption('demo', $this->sampleContentDefault ?? true);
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

        foreach (['customise', 'plan', 'demo', 'fresh', 'profile', 'recommendation', 'recommendation-action', 'packages', 'package-mode', 'all-packages', 'seed', 'role-users', 'clear-cache', 'remove-installer', 'install-welcome-route', 'developer-tooling', 'production'] as $option) {
            if ($this->option($option) || $this->optionWasProvidedOnCommandLine($option)) {
                return false;
            }
        }

        return ! $this->input->hasParameterOption('--fresh');
    }

    private function persistPromptedPatchDecisions(): void
    {
        foreach ($this->promptedPatchDecisions as $decision) {
            $decision['patch']->rememberDecision($decision['accepted']);
        }

        $this->promptedPatchDecisions = [];
    }

    private function reviewInstallation(InstallInputData $input): bool
    {
        if (! $this->input->isInteractive() || ! $this->option('customise')) {
            return $this->confirmInstallReview();
        }

        $choice = select(label: __('capell-core::install.simple.continue'), options: [
            'install' => __('capell-core::install.simple.install_custom'),
            'site' => __('capell-core::install.simple.site'),
            'packages' => __('capell-core::install.simple.packages'),
            'administrator' => __('capell-core::install.simple.administrator'),
            'customise' => __('capell-core::install.simple.customise'),
            'app-url' => __('capell-core::install.simple.app_url'),
            'profile' => __('capell-core::install.simple.profile'),
            'cancel' => __('capell-core::install.simple.cancel'),
        ], default: 'install', hint: __('capell-core::install.simple.hint'));

        if ($choice === 'cancel') {
            return false;
        }

        if ($choice === 'install') {
            return true;
        }

        $this->input->setOption('url', $input->siteUrl);
        $this->input->setOption('site-name', $input->siteName);
        $this->input->setOption('packages', implode(',', array_unique([...$input->packages, ...$input->extraPackages])));
        $this->input->setOption('theme', $input->selectedThemeKey);
        if ($input->newUser instanceof NewUserData) {
            $this->input->setOption('email', $input->newUser->email);

            // A generated password is never carried as if the person chose it, so the
            // edited install still ends with a sign-in link for the account.
            if ($this->signInLinkEmail !== $input->newUser->email) {
                $this->input->setOption('name', $input->newUser->name);
                $this->input->setOption('password', $input->newUser->password);
            }
        }

        if ($input->userId !== null) {
            $userClass = config('auth.providers.users.model');
            $this->input->setOption('user', $userClass::findOrFail($input->userId)->email);
        }

        if ($choice === 'site') {
            $this->input->setOption('url', text(label: __('capell-core::install.site.url_label'), default: $input->siteUrl, required: true, validate: InstallSiteUrl::validationError(...), hint: __('capell-core::install.site.url_hint')));
        } elseif ($choice === 'app-url') {
            $this->input->setOption('update-app-url', ! $this->option('update-app-url'));
        } elseif ($choice === 'profile') {
            $this->input->setOption('save-profile', text(label: __('capell-core::install.simple.profile_name'), required: true, validate: ['name' => 'regex:/^[a-z0-9][a-z0-9-]*$/']));
        } else {
            if ($choice !== 'administrator') {
                $this->input->setOption('customise', true);
            }

            if ($choice === 'customise') {
                $this->toolingChoice = null;
                $this->buildAssetsChoice = null;
                $this->removeInstallerChoice = null;
                $this->homepageChoice = null;
                $this->cacheChoices = null;
                $this->reviewedPatchChoices = [];
                $this->promptedPatchDecisions = [];
            }

            if ($choice === 'packages' || $choice === 'customise') {
                $this->suiteDownloadPackages = [];
                $this->suiteThemeKey = null;
                $this->input->setOption('packages', null);
                $this->input->setOption('theme', null);
            }

            if ($choice === 'administrator') {
                $this->editAdministrator = true;
                foreach (['user', 'name', 'email', 'password'] as $option) {
                    $this->input->setOption($option, null);
                }
            }
        }

        $this->restartReview = true;

        return true;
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

    private function installReporter(): ProgressReporter
    {
        return $this->installReporter ??= MakeInstallProgressReporterAction::run($this, $this->input->isInteractive());
    }

    /** @param array<string> $cachesToClear */
    private function runInstallOrchestration(
        InstallInputData $inputData,
        ProgressReporter $reporter,
        bool $seedDefaultData,
        bool $runNpmBuild,
        bool $removeInstallerPackage,
        array $cachesToClear,
    ): int {
        $this->orchestratedSeedDefaultData = $seedDefaultData;
        // A fresh install starts from an empty database, whatever it holds now.
        $this->pagesBeforeInstall = $inputData->freshInstall ? 0 : $this->countPages();
        $this->orchestratedBuildAssets = $runNpmBuild;
        $this->orchestratedFrontendExpected = in_array('capell-app/frontend', [...$inputData->packages, ...$inputData->extraPackages], true);

        try {
            $this->logInstallDebug('running install orchestration');
            OrchestrateInstallAction::run(
                $inputData,
                new InstallOrchestrationData(
                    outputPlan: false,
                    runNpmBuild: $runNpmBuild,
                    removeInstaller: $removeInstallerPackage,
                    cachesToClear: $cachesToClear,
                    resumeCommand: BuildInstallResumeCommandAction::run($inputData, $this->options()),
                    passwordOmitted: $this->option('password') !== null,
                ),
                $reporter,
                $this,
            );
            $this->logInstallDebug('install orchestration finished');
        } catch (Throwable $throwable) {
            report($throwable);
            $this->failureExplained = true;
            if ($reporter instanceof StepProgressReporter) {
                $reporter->abandon();
            }

            resolve(InstallCommandPresenter::class)->renderFailure($throwable, $this->getOutput());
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
            publish: (bool) $this->option('publish'),
            suiteKey: $this->suiteKey,
            // A minimal install is a developer building the site in code, so guided setup opens on the developer track.
            guidedSetupTrack: $this->option('minimal') ? GuidedSetupTrack::Developer : null,
        );
    }

    private function bootInstallCommand(): ?int
    {
        $this->logInstallDebug('starting command', [
            'interactive' => $this->input->isInteractive(),
        ]);

        if ($this->option('production')) {
            if ($this->input->hasParameterOption('--fresh')) {
                $this->error('Refusing --fresh in --production mode (data-destructive). Drop --fresh or rerun without --production.');
                $this->logInstallDebug('production mode rejected --fresh');

                return CommandAlias::FAILURE;
            }

            $this->input->setInteractive(false);
            $this->logInstallDebug('production mode enabled', [
                'interactive' => false,
            ]);
        }

        [$installProfile, $installProfileExitCode] = $this->resolveInstallProfile();
        if ($installProfileExitCode !== null) {
            return $installProfileExitCode;
        }

        $this->installProfile = $installProfile;
        $this->applyInstallProfileDefaults();

        $recommendationExitCode = $this->applyInstallRecommendationDefaults();
        if ($recommendationExitCode !== null) {
            return $recommendationExitCode;
        }

        $this->applyDefaultSiteTypeForEmailOnlyInstall();

        $presetExitCode = $this->applyInstallPresetDefaults();
        if ($presetExitCode !== null) {
            return $presetExitCode;
        }

        $publishExitCode = $this->validatePublishOption();
        if ($publishExitCode !== null) {
            return $publishExitCode;
        }

        // --email alone asks install to choose the password and sign the person in with a link, which is
        // never a known credential; whether a link is possible is decided once the packages are known.
        if ($this->option('name') === null && $this->option('password') === null && filled($this->option('email'))) {
            return null;
        }

        $newUser = $this->userPrompter()->newUserFromOptions($this->option('name'), $this->option('email'), $this->option('password'));
        if (! $newUser instanceof NewUserData && $this->shouldUseFreshDemoDefaults()) {
            $newUser = FreshInstallDefaults::adminUser();
        }

        return $this->administratorCredentialsAreSafe($newUser) ? null : CommandAlias::FAILURE;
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
            $this->input->setOption('update-app-url', true);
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
        $freshOption = $this->option('fresh');

        if ($freshOption === null || $freshOption === false) {
            if ($this->input->hasParameterOption('--fresh')) {
                return [true, false];
            }

            return [false, false];
        }

        if (in_array($freshOption, [true, '', '1', 'true'], true)) {
            return [true, false];
        }

        if ($freshOption === 'force') {
            return [true, true];
        }

        throw new InvalidArgumentException('The --fresh option only accepts "force" when a value is supplied.');
    }

    private function confirmFreshInstall(bool $forceFreshInstall): bool
    {
        if ($forceFreshInstall) {
            return true;
        }

        if ((bool) $this->option('no-interaction')) {
            $this->warn('Fresh install requires confirmation. Use --fresh=force for non-interactive runs.');

            return false;
        }

        if (confirm('Warning: this will delete all your data. Are you sure?', false)) {
            return true;
        }

        $this->warn('Fresh install cancelled.');
        $this->line(__('capell-core::install.failure.cancelled'));
        $this->line(__('capell-core::install.failure.cancelled_next'));

        return false;
    }

    private function administratorCredentialsAreSafe(?NewUserData $user): bool
    {
        if (CanCreateInstallAdministratorAction::run($user, (bool) $this->option('allow-demo-credentials'))) {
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
                'user' => $this->input->getOption('user'),
                'name' => $this->input->getOption('name'),
                'email' => $this->input->getOption('email'),
                'password' => $this->input->getOption('password'),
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
     * @return array{?InstallProfileData, ?int}
     */
    private function resolveInstallProfile(): array
    {
        $profileKey = $this->option('profile');

        if (! is_string($profileKey) || $profileKey === '') {
            return [null, null];
        }

        $profile = resolve(InstallProfileRepository::class)->find($profileKey);

        if (! $profile instanceof InstallProfileData) {
            $this->error(sprintf('Unknown install profile [%s].', $profileKey));

            return [null, CommandAlias::FAILURE];
        }

        return [$profile, null];
    }

    private function applyInstallProfileDefaults(): void
    {
        if (! $this->installProfile instanceof InstallProfileData) {
            return;
        }

        if ($this->installProfile->packages !== []
            && ! $this->optionWasProvidedOnCommandLine('packages')
            && ! $this->optionWasProvidedOnCommandLine('package-mode')
            && ! $this->optionWasProvidedOnCommandLine('all-packages')
        ) {
            $available = fn (string $name): bool => CapellCore::hasPackage($name) || TrustedCorePackages::contains($name);
            $this->suiteDownloadPackages = array_values(array_filter($this->installProfile->packages, fn (string $name): bool => ! $available($name)));
            $this->input->setOption('packages', implode(',', array_filter($this->installProfile->packages, $available)));
        }

        if ($this->installProfile->theme !== null && ! $this->optionWasProvidedOnCommandLine('theme')) {
            $this->input->setOption('theme', $this->installProfile->theme);
        }

        if ($this->installProfile->languages !== [] && ! $this->optionWasProvidedOnCommandLine('languages')) {
            $this->input->setOption('languages', implode(',', $this->installProfile->languages));
        }

        if ($this->installProfile->seedDefaultData !== null && ! $this->optionWasProvidedOnCommandLine('no-seed-default-data')) {
            $this->input->setOption('no-seed-default-data', ! $this->installProfile->seedDefaultData);
        }

        if ($this->installProfile->seedDatabase !== null && ! $this->optionWasProvidedOnCommandLine('seed')) {
            $this->input->setOption('seed', $this->installProfile->seedDatabase);
        }

        if ($this->installProfile->buildAssets !== null && ! $this->optionWasProvidedOnCommandLine('build-assets')) {
            $this->input->setOption('build-assets', $this->installProfile->buildAssets);
        }

        if ($this->installProfile->siteUrl !== null && ! $this->optionWasProvidedOnCommandLine('url')) {
            $this->input->setOption('url', $this->installProfile->siteUrl);
        }

        if ($this->installProfile->sites !== [] && ! $this->optionWasProvidedOnCommandLine('sites')) {
            $this->input->setOption('sites', implode(',', $this->installProfile->sites));
        }

        if ($this->installProfile->demo !== null && ! $this->optionWasProvidedOnCommandLine('demo')) {
            $this->input->setOption('demo', $this->installProfile->demo);
        }
    }

    private function applyInstallRecommendationDefaults(): ?int
    {
        $key = $this->option('recommendation');
        $action = $this->option('recommendation-action');

        if ((! is_string($key) || trim($key) === '') && (! is_string($action) || trim($action) === '')) {
            return null;
        }

        $actionValue = is_string($action) && trim($action) !== ''
            ? trim($action)
            : 'confirm';
        if (! in_array($actionValue, ['select', 'confirm', 'custom', 'skip'], true)) {
            $this->error('The --recommendation-action option must be select, confirm, custom, or skip.');

            return CommandAlias::FAILURE;
        }

        if ($actionValue === 'skip') {
            if (! $this->optionWasProvidedOnCommandLine('packages') && ! $this->optionWasProvidedOnCommandLine('package-mode')) {
                $this->input->setOption('packages', '');
            }

            return null;
        }

        if ($actionValue === 'custom') {
            if (! $this->optionWasProvidedOnCommandLine('packages')) {
                $this->error('Custom recommendations require --packages=<package-name,package-name>.');

                return CommandAlias::FAILURE;
            }

            return null;
        }

        if (! is_string($key) || trim($key) === '') {
            $this->error('Pass --recommendation=<key> for a selected or confirmed recommendation.');

            return CommandAlias::FAILURE;
        }

        $recommendation = resolve(InstallRecommendationRepository::class)->find(trim($key));
        if ($recommendation === null) {
            $this->error(sprintf('Unknown install recommendation [%s].', $key));

            return CommandAlias::FAILURE;
        }

        if (! $this->optionWasProvidedOnCommandLine('packages')) {
            $this->input->setOption('packages', implode(',', $recommendation->packages));
        }

        if ($recommendation->theme !== null && ! $this->optionWasProvidedOnCommandLine('theme')) {
            $this->input->setOption('theme', $recommendation->theme);
        }

        if ($recommendation->demo !== null && ! $this->optionWasProvidedOnCommandLine('demo')) {
            $this->input->setOption('demo', $recommendation->demo);
        }

        return null;
    }

    /**
     * Ask "What are you building?" only when nothing on the command line already decided the package list.
     * Unregistered, non-core extensions cannot go through --packages, so they join the Composer downloads.
     */
    private function applyInteractiveSuiteSelection(): void
    {
        $alreadyDecided = filled($this->option('packages')) || $this->installProfile instanceof InstallProfileData
            || $this->option('plan')
            || $this->shouldUseFreshDemoDefaults()
            || filled($this->option('preset'))
            || filled($this->option('recommendation'))
            || filled($this->option('recommendation-action'))
            || $this->optionWasProvidedOnCommandLine('packages')
            || $this->optionWasProvidedOnCommandLine('package-mode')
            || $this->optionWasProvidedOnCommandLine('all-packages');

        if ($alreadyDecided || ! $this->input->isInteractive()) {
            return;
        }

        [$freshInstall] = $this->freshInstallOptions();
        $selection = resolve(InstallSuitePrompter::class)->prompt($freshInstall, $this->resolvedSiteUrl, compact: $this->basicInstall);
        if ($selection === null) {
            if ($this->basicInstall) {
                $this->input->setOption('packages', 'capell-app/admin,capell-app/frontend');
            }

            return;
        }

        $this->applySuiteSelection($selection, $freshInstall);
    }

    /**
     * Turn a suite selection, whether answered at the prompt or named with --preset, into the
     * package, theme and sample-content settings the rest of the flow reads. Unregistered,
     * non-core extensions cannot go through --packages, so they join the Composer downloads.
     */
    private function applySuiteSelection(InstallSuiteSelectionData $selection, bool $freshInstall, bool $withPackages = true): void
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
            });
        }

        $this->suiteThemeKey = $selection->theme;
        $this->suiteKey = $selection->suiteKey;

        // A fresh install with --demo takes the unattended known-credentials path, so a suite
        // must never opt a fresh install into it; sample content stays an explicit --demo choice there.
        if ($this->basicInstall) {
            $this->sampleContentDefault = $selection->demo;
        } elseif ($selection->demo !== null && ! $freshInstall && ! $this->optionWasProvidedOnCommandLine('demo')) {
            $this->input->setOption('demo', $selection->demo);
        }
    }

    /**
     * --preset=<name> answers "What are you building?" without asking. It supplies the same
     * packages, theme and sample-content default as that answer; --packages, --package-mode,
     * --all-packages, --theme and --demo given on the command line still win.
     */
    private function applyInstallPresetDefaults(): ?int
    {
        $key = $this->option('preset');

        if (! is_string($key) || trim($key) === '') {
            return null;
        }

        $conflicts = array_values(array_filter(
            ['profile', 'recommendation', 'recommendation-action'],
            fn (string $option): bool => $this->option($option) || $this->optionWasProvidedOnCommandLine($option),
        ));

        if ($conflicts !== []) {
            $options = implode(', ', array_map(fn (string $option): string => '--' . $option, $conflicts));
            $this->error(__('capell-core::install.preset.conflict', ['options' => $options]));
            $this->line(__('capell-core::install.preset.conflict_remove', ['options' => $options]));

            return CommandAlias::FAILURE;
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
        [$freshInstall] = $this->freshInstallOptions();
        $this->applySuiteSelection(
            $preset->selection(),
            $freshInstall,
            withPackages: ! ($this->optionWasProvidedOnCommandLine('packages')
                || $this->optionWasProvidedOnCommandLine('package-mode')
                || $this->optionWasProvidedOnCommandLine('all-packages')),
        );

        return null;
    }

    /** Runs after the optional spec import, so the imported site's draft pages go live with the rest. */
    private function publishInstalledSite(InstallInputData $inputData): void
    {
        /** @var class-string<Model&Authenticatable> $userModel */
        $userModel = config('auth.providers.users.model');
        $actor = $inputData->userId !== null
            ? $userModel::query()->find($inputData->userId)
            : $userModel::query()->where('email', $inputData->newUser?->email)->first();

        throw_unless($actor instanceof Authenticatable, RuntimeException::class, (string) __('capell-core::install.publish.no_user'));

        $result = PublishInstalledSiteAction::run($actor);
        $this->line(match (true) {
            $result->published > 0 => trans_choice('capell-core::install.publish.done', $result->published, ['count' => $result->published]),
            $result->alreadyPublished > 0 => trans_choice('capell-core::install.publish.none_needed', $result->alreadyPublished, ['count' => $result->alreadyPublished]),
            default => (string) __('capell-core::install.publish.none_found'),
        });
    }

    /**
     * An unattended install given only --email asks for an account to sign in to, which needs Admin. When
     * nothing else chose the packages, it starts from the default site type, as the interactive question does,
     * so a fresh application gets Admin and Frontend instead of a site nobody can sign in to.
     */
    private function applyDefaultSiteTypeForEmailOnlyInstall(): void
    {
        if ($this->input->isInteractive()
            || blank($this->option('email'))
            || $this->option('name') !== null
            || $this->option('password') !== null
        ) {
            return;
        }

        foreach (['preset', 'packages', 'profile', 'recommendation', 'recommendation-action', 'package-mode', 'all-packages', 'minimal', 'spec'] as $option) {
            if ($this->option($option) || $this->optionWasProvidedOnCommandLine($option)) {
                return;
            }
        }

        if (resolve(InstallRecommendationRepository::class)->find(InstallSuitePrompter::DEFAULT_SUITE_KEY) !== null) {
            $this->input->setOption('preset', InstallSuitePrompter::DEFAULT_SUITE_KEY);
        }
    }

    /** A private site spec holds its first page back, so publishing it would only reveal "Coming soon". */
    private function validatePublishOption(): ?int
    {
        if ($this->option('publish') && ! DetectInitialInstallationAction::run() && ! InstallRunState::hasPendingInitialInstallation()) {
            $this->error(__('capell-core::install.publish.already_installed'));

            return CommandAlias::FAILURE;
        }

        $spec = $this->option('spec');

        if (! $this->option('publish') || ! is_string($spec) || $spec === '' || ! IsPrivateSiteSpecFileAction::run($spec)) {
            return null;
        }

        $this->error(__('capell-core::install.publish.private_spec'));

        return CommandAlias::FAILURE;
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
            packageModeOption: $this->option('package-mode'),
            allPackages: (bool) $this->option('all-packages'),
            useFreshDemoPackageDefaults: $this->shouldUseFreshDemoPackageDefaults(),
        );
    }

    private function shouldUseFreshDemoPackageDefaults(): bool
    {
        if (! $this->shouldUseFreshDemoDefaults()) {
            return false;
        }

        if (! $this->input->isInteractive()) {
            return true;
        }

        $packageMode = $this->input->hasOption('package-mode')
            ? $this->input->getOption('package-mode')
            : null;

        return $packageMode === 'all';
    }

    /**
     * @return array<int, string>
     */
    private function resolveLanguages(): array
    {
        $languages = $this->parseListOption('languages');

        if ($languages !== null) {
            return $languages;
        }

        // Sample content is one site in the application's language. More languages are opt-in with --languages.
        return [config('app.locale', 'en')];
    }

    /**
     * @return array<int, string>
     */
    private function resolveSites(): array
    {
        $sites = $this->parseListOption('sites');

        if ($sites !== null) {
            return $sites;
        }

        // Sample content is one site. More sites are opt-in with --sites.
        return [$this->siteName ?? config('app.name', 'Capell Application')];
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
                packageMode: $this->option('package-mode'),
                allPackages: (bool) $this->option('all-packages'),
                useFreshDemoPackageDefaults: $this->shouldUseFreshDemoPackageDefaults(),
            ),
            ...$this->suiteDownloadPackages,
        ]));
    }

    private function installerPackageName(): string
    {
        return 'capell-app/installer';
    }

    private function userPrompter(): InstallUserPrompter
    {
        return new InstallUserPrompter(
            interactive: $this->input->isInteractive(),
            writeError: function (string $message): void {
                $this->error($message);
            },
            writeLine: function (string $message): void {
                $this->line($message);
            },
            logDebug: function (string $message, array $context): void {
                $this->logInstallDebug($message, $context);
            },
            requireInteractiveOrFail: function (string $requirement, string $hint): void {
                $this->requireInteractiveOrFail($requirement, $hint);
            },
            askEmailOnly: $this->basicInstall,
            signInLinksAvailable: fn (): bool => $this->adminInstalledByThisRun || $this->getApplication()?->has(self::SIGN_IN_LINK_COMMAND) === true,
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

        try {
            $exitCode = resolve(ArtisanSubprocessRunner::class)->run(
                [self::SIGN_IN_LINK_COMMAND, $this->signInLinkEmail, '--no-interaction'],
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
            'fresh_option' => $this->input->hasOption('fresh')
                ? $this->input->getOption('fresh')
                : null,
            'demo_option' => $this->input->hasOption('demo')
                ? $this->input->getOption('demo')
                : null,
            'package_mode_option' => $this->input->hasOption('package-mode')
                ? $this->input->getOption('package-mode')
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
