<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

use Capell\Core\Actions\Install\BuildInstallFrontendAssetsAction;
use Capell\Core\Actions\Install\ClearCachesAction;
use Capell\Core\Actions\Install\PrepareInstallApplicationAction;
use Capell\Core\Actions\Install\RunArtisanCommandAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Install\Cli\FilamentAdminInstallPreflight;
use Capell\Core\Support\Process\KnownArtisanCommands;
use RuntimeException;

/** What follows the last step of an installation and needs the packages it added. */
final readonly class InstallClosingWork
{
    /** Changes to the application's own files that a new package asks for, and Filament's published files. */
    public const string APPLICATION = 'close:application';

    public const string ASSETS = 'close:assets';

    /** The record of each site's error page, and then the drawn pages: two pieces, because both load much code. */
    public const string ERROR_PAGE_RECORDS = 'close:error-page-records';

    public const string ERROR_PAGES = 'close:error-pages';

    public const string CACHES = 'close:caches';

    public const string PACKAGE_LIST = 'close:package-list';

    public function __construct(
        private FilamentAdminInstallPreflight $filamentPreflight,
        private ClearCachesAction $clearCaches,
    ) {}

    public static function includes(string $work): bool
    {
        return in_array($work, [self::APPLICATION, self::ASSETS, self::ERROR_PAGE_RECORDS, self::ERROR_PAGES, self::CACHES, self::PACKAGE_LIST], true);
    }

    public static function label(string $work): string
    {
        return (string) match ($work) {
            self::APPLICATION => __('capell-core::install.closing.application'),
            self::ASSETS => __('capell-core::install.closing.assets'),
            self::ERROR_PAGE_RECORDS => __('capell-core::install.closing.error_page_records'),
            self::ERROR_PAGES => __('capell-core::install.closing.error_pages'),
            self::CACHES => __('capell-core::install.closing.caches'),
            self::PACKAGE_LIST => __('capell-core::install.closing.package_list'),
            default => $work,
        };
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<string> changes a person has to make by hand
     */
    public function run(string $work, InstallInputData $inputData, ProgressReporter $reporter, array $options): array
    {
        return match ($work) {
            self::APPLICATION => $this->finishApplication($inputData, $reporter, $options),
            self::ASSETS => $this->buildAssets($reporter, $options),
            self::ERROR_PAGE_RECORDS => $this->makeErrorPages($reporter, '--records-only'),
            self::ERROR_PAGES => $this->makeErrorPages($reporter, '--after-build'),
            self::CACHES => $this->clearCaches($reporter, $options),
            self::PACKAGE_LIST => $this->rebuildPackageList($reporter),
            default => throw new RuntimeException(sprintf('Unknown closing work: %s', $work)),
        };
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private function finishApplication(InstallInputData $inputData, ProgressReporter $reporter, array $options): array
    {
        $manualChanges = [];
        $answers = is_array($options['patchAnswers'] ?? null) ? $options['patchAnswers'] : [];
        PrepareInstallApplicationAction::run(
            inputData: $inputData,
            hasFilamentAdminPanelProvider: $this->filamentPreflight->hasInstalledPanelProvider(),
            interactive: ($options['interactive'] ?? false) === true,
            useFreshDemoDefaults: ($options['useFreshDemoDefaults'] ?? false) === true,
            reporter: $reporter,
            // Every question was put before the first step, and those answers count here too.
            confirmPatch: static fn (InstallPatchConfirmation $confirmation): ?bool => is_bool($answers[$confirmation->label] ?? null) ? $answers[$confirmation->label] : null,
            recordManualInstallChange: static function (string $message) use (&$manualChanges): void {
                $manualChanges[] = $message;
            },
        );

        // An embedded install leaves the host's published Filament files to the host.
        if (! InstallMode::isEmbedded() && KnownArtisanCommands::has('filament:upgrade')) {
            RunArtisanCommandAction::run('filament:upgrade', reporter: $reporter, silent: true);
        }

        return $manualChanges;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private function buildAssets(ProgressReporter $reporter, array $options): array
    {
        BuildInstallFrontendAssetsAction::run($reporter, ($options['frontendExpected'] ?? false) === true, false);

        return [];
    }

    /** @return list<string> */
    private function makeErrorPages(ProgressReporter $reporter, string $part): array
    {
        if (KnownArtisanCommands::has('capell:generate-error-pages')) {
            RunArtisanCommandAction::run('capell:generate-error-pages', [$part => true], $reporter, true);
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private function clearCaches(ProgressReporter $reporter, array $options): array
    {
        $caches = is_array($options['caches'] ?? null) ? $options['caches'] : [];
        $this->clearCaches->handle(array_values(array_filter($caches, is_string(...))), $reporter, false);

        return [];
    }

    /** @return list<string> */
    private function rebuildPackageList(ProgressReporter $reporter): array
    {
        $this->clearCaches->handle(['packages'], $reporter);

        return [];
    }
}
