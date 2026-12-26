<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Actions\Extensions\InstallAndSetUpExtensionAction;
use Capell\Core\Actions\Extensions\PutExtensionFilesInPlaceAction;
use Capell\Core\Actions\Install\DescribePackageInstallPlanAction;
use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Actions\Permissions\SyncAdminPermissionsAfterExtensionInstallAction;
use Capell\Core\Console\Commands\Concerns\DescribesCommandOptions;
use Capell\Core\Console\Commands\Concerns\HoldsInstallReceipts;
use Capell\Core\Data\PackageData;
use Capell\Core\Data\Permissions\AddedExtensionsData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Providers\CapellServiceProvider;
use Capell\Core\Support\Extensions\ExtensionLifecycleRepository;
use Capell\Core\Support\Install\ConsoleProgressReporter;
use Capell\Core\Support\Install\PackageWorkflowPlanner;
use Capell\Core\Support\Json\JsonCodec;
use Capell\Core\Support\Packages\TrustedCorePackages;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use InvalidArgumentException;

use function Laravel\Prompts\select;

use Symfony\Component\Console\Command\Command as CommandAlias;

class InstallExtensionCommand extends Command
{
    use DescribesCommandOptions;
    use HoldsInstallReceipts;

    /** @var string */
    protected $signature = 'capell:extension-install
        {extension? : Extension package name. Omit to choose from extensions that are not already installed}
        {--all : Install all extensions that are not already installed}
        {--include-installed : Re-run install workflow for an extension already marked installed}
        {--setup : Run the setup also for an extension that was on this site before. It can change pages, layouts and menus}
        {--dry-run : Show the install plan without running extension install commands}
        {--url= : Value forwarded to extensions that declare the url install param}
        {--languages=* : Values forwarded to extensions that declare the languages install param}
        {--sites=* : Values forwarded to extensions that declare the sites install param}
        {--user= : Value forwarded to extensions that declare the user install param}
        {--assets=* : Values forwarded to extensions that declare the assets install param}
        {--param=* : Dynamic install param as name=value, --name=value, package:name=value, or package:--name=value. Repeatable}
    ';

    /** @var string */
    protected $description = 'Install Extension.';

    public function handle(): int
    {
        $this->writeCommandIntro('install Capell extensions', $this->installExtensionIntroDetails());

        $extension = $this->extensionName();

        if ($extension !== null
            && ! $this->option('all')
            && ! $this->option('include-installed')
            && ! $this->availableExtensions(false)->has($extension)
            && $this->availableExtensions(true)->has($extension)) {
            $this->line((string) __('capell-core::extensions.already_installed', ['extension' => $extension]));

            return CommandAlias::SUCCESS;
        }

        try {
            $packages = $this->selectedPackages();
            $dynamicParams = $this->dynamicParams();
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->error($invalidArgumentException->getMessage());

            return CommandAlias::FAILURE;
        }

        $receiptsError = $this->option('dry-run') ? null : $this->holdInstallReceipts();
        if ($receiptsError !== null) {
            $this->error($receiptsError);

            return CommandAlias::FAILURE;
        }

        if ($packages->isEmpty()) {
            $this->warn('No extensions available to install.');

            return CommandAlias::SUCCESS;
        }

        $reporter = new ConsoleProgressReporter($this);
        $added = $this->option('dry-run') ? new AddedExtensionsData : AddedExtensionsData::before($packages);

        $unfinished = [];

        $packages->each(function (PackageData $package) use ($dynamicParams, $reporter, &$unfinished): void {
            $arguments = $this->argumentsForPackage($package, $package->getInstallParams(), $dynamicParams);

            if ($this->option('dry-run')) {
                $this->line(sprintf(
                    'Would install %s%s',
                    $package->name,
                    $arguments === [] ? '' : ' with ' . JsonCodec::encode($arguments),
                ));

                foreach (DescribePackageInstallPlanAction::run($package) as $step) {
                    $this->line('  - ' . $step);
                }

                return;
            }

            $this->line(sprintf('Installing extension: %s', $package->name));

            $unfinished[] = InstallAndSetUpExtensionAction::run(
                $package,
                $arguments,
                $this->argumentsForPackage($package, $package->getSetupParams(), $dynamicParams),
                $reporter,
                alwaysSetUp: $this->option('setup') && ($this->extensionName() === null || $this->extensionName() === $package->name),
            );
        });

        if (! $this->option('dry-run')) {
            $sync = SyncAdminPermissionsAfterExtensionInstallAction::run($added, function (string $line): void {
                $this->line($line);
            });

            if (! $sync->synced) {
                $this->warn('The extension is installed, but its admin permissions could not be created, so its screens are refused until you run: ' . SyncAdminPermissionsAfterExtensionInstallAction::recoveryCommand($added));
            }

            $filesInPlace = PutExtensionFilesInPlaceAction::run(function (string $line): void {
                $this->line($line);
            });

            if (! $filesInPlace) {
                $this->warn((string) __('capell-core::extensions.files.failed', ['command' => PutExtensionFilesInPlaceAction::COMMAND]));
            }
        }

        $unfinished = array_filter($unfinished);

        foreach ($unfinished as $sentence) {
            $this->error($sentence);
        }

        return $unfinished === [] ? CommandAlias::SUCCESS : CommandAlias::FAILURE;
    }

    /**
     * @return array<int, string>
     */
    private function installExtensionIntroDetails(): array
    {
        $details = $this->enabledOptionDetails([
            'all' => 'all available extensions',
            'include-installed' => 'installed extensions included',
            'setup' => 'the setup included',
            'dry-run' => 'a dry run',
        ]);

        if ($this->option('url')) {
            $details[] = 'a forwarded URL';
        }

        if ($this->option('languages') !== []) {
            $details[] = 'forwarded languages';
        }

        if ($this->option('sites') !== []) {
            $details[] = 'forwarded sites';
        }

        if ($this->option('user')) {
            $details[] = 'a forwarded user';
        }

        if ($this->option('assets') !== []) {
            $details[] = 'forwarded assets';
        }

        if ($this->option('param') !== []) {
            $details[] = 'custom forwarded parameters';
        }

        return $details;
    }

    /**
     * @return Collection<string, PackageData>
     */
    private function selectedPackages(): Collection
    {
        $extensionName = $this->extensionName();
        $includeInstalled = $this->option('include-installed');

        $packages = $this->availableExtensions($includeInstalled);

        if ($this->option('all')) {
            return resolve(PackageWorkflowPlanner::class)->order($packages);
        }

        if ($extensionName === null) {
            $extensionName = $this->promptForExtension($packages);
        }

        if (! $packages->has($extensionName) && TrustedCorePackages::contains($extensionName)) {
            throw new InvalidArgumentException(sprintf(
                CapellCore::hasPackage($extensionName)
                    ? '[%s] is part of Capell itself, not an extension. To finish adding it, run: php artisan capell:upgrade'
                    : '[%s] is part of Capell itself, and it is not on this site yet. Run: composer require %1$s, then: php artisan capell:upgrade',
                $extensionName,
            ));
        }

        if (! $packages->has($extensionName)) {
            throw new InvalidArgumentException(sprintf(
                'Extension [%s] is unknown. If it was removed, put its files back first: composer require %1$s',
                $extensionName,
            ));
        }

        return resolve(PackageWorkflowPlanner::class)->expandAndOrder(
            $packages,
            [$extensionName],
        );
    }

    /**
     * @return Collection<string, PackageData>
     */
    private function availableExtensions(bool $includeInstalled): Collection
    {
        return CapellCore::getPackages(withoutCore: false)
            ->reject(fn (PackageData $package): bool => $package->name === CapellServiceProvider::$packageName)
            ->reject(fn (PackageData $package): bool => $package->isCore())
            ->unless(
                $includeInstalled,
                fn (Collection $packages): Collection => $packages->reject(
                    fn (PackageData $package): bool => CapellCore::isPackageInstalled($package->name)
                        && ! InstallPackageAction::activationPending($package)
                        && ! resolve(ExtensionLifecycleRepository::class)->isSetupPending($package->name),
                ),
            );
    }

    private function extensionName(): ?string
    {
        $extension = $this->argument('extension');

        return is_string($extension) && trim($extension) !== ''
            ? trim($extension)
            : null;
    }

    /**
     * @param  Collection<string, PackageData>  $packages
     */
    private function promptForExtension(Collection $packages): string
    {
        throw_if($packages->isEmpty(), InvalidArgumentException::class, 'No extensions available to install.');

        throw_unless($this->input->isInteractive(), InvalidArgumentException::class, 'Pass an extension package name or use --all.');

        return (string) select(
            label: 'Install Extension (extensions are not already installed)',
            options: $packages
                ->mapWithKeys(fn (PackageData $package): array => [$package->name => $package->getShortName()])
                ->all(),
            scroll: 12,
        );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function dynamicParams(): array
    {
        $params = ['*' => []];

        foreach ($this->option('param') as $rawParam) {
            if (! is_string($rawParam)) {
                continue;
            }

            if (trim($rawParam) === '') {
                continue;
            }

            [$target, $name, $value] = $this->parseDynamicParam($rawParam);

            $params[$target][$name] = $value;
        }

        return $params;
    }

    /**
     * @return array{0: string, 1: string, 2: mixed}
     */
    private function parseDynamicParam(string $rawParam): array
    {
        $target = '*';
        $nameAndValue = trim($rawParam);

        if (str_contains($nameAndValue, ':')) {
            [$possibleTarget, $possibleNameAndValue] = explode(':', $nameAndValue, 2);

            if ($possibleTarget !== '' && $possibleNameAndValue !== '') {
                $target = $possibleTarget;
                $nameAndValue = $possibleNameAndValue;
            }
        }

        if (str_contains($nameAndValue, '=')) {
            [$name, $value] = explode('=', $nameAndValue, 2);
        } else {
            $name = $nameAndValue;
            $value = true;
        }

        $name = ltrim(trim($name), '-');
        if ($name === '') {
            throw new InvalidArgumentException(sprintf('Invalid dynamic extension install param [%s].', $rawParam));
        }

        return [$target, $name, $this->normalizeDynamicValue($value)];
    }

    private function normalizeDynamicValue(mixed $value): mixed
    {
        if (! is_string($value) || ! str_contains($value, ',')) {
            return $value;
        }

        return collect(explode(',', $value))
            ->map(fn (string $item): string => trim($item))
            ->filter(fn (string $item): bool => $item !== '')
            ->values()
            ->all();
    }

    /**
     * @param  array<array-key, string>  $declared
     * @param  array<string, array<string, mixed>>  $dynamicParams
     * @return array<string, mixed>
     */
    private function argumentsForPackage(PackageData $package, array $declared, array $dynamicParams): array
    {
        $arguments = [];

        foreach ($declared as $param) {
            if ($param === '') {
                continue;
            }

            $value = $this->valueForPackageParam($package, $param, $dynamicParams);
            if ($value === null) {
                continue;
            }

            if ($value === []) {
                continue;
            }

            if ($value === '') {
                continue;
            }

            $arguments['--' . $param] = $value;
        }

        return $arguments;
    }

    /**
     * @param  array<string, array<string, mixed>>  $dynamicParams
     */
    private function valueForPackageParam(PackageData $package, string $param, array $dynamicParams): mixed
    {
        $packageTargets = [
            $package->name,
            str($package->name)->afterLast('/')->toString(),
        ];

        foreach ($packageTargets as $target) {
            if (array_key_exists($param, $dynamicParams[$target] ?? [])) {
                return $dynamicParams[$target][$param];
            }
        }

        if (array_key_exists($param, $dynamicParams['*'] ?? [])) {
            return $dynamicParams['*'][$param];
        }

        return $this->commonOptionValue($param);
    }

    private function commonOptionValue(string $param): mixed
    {
        return match ($param) {
            'url', 'user' => $this->option($param) !== '' ? $this->option($param) : null,
            'languages', 'sites', 'assets' => $this->option($param) !== [] ? $this->option($param) : null,
            default => null,
        };
    }
}
