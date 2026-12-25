<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Extensions;

use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Actions\SetupPackageAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\PackageData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Extensions\ExtensionLifecycleRepository;
use Capell\Core\Support\Migration\MigrationFileScanner;
use Capell\Core\Support\TableName;
use DateTimeInterface;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Installs an extension on a site that is already in use, then runs the setup it declares, as `capell:install` does:
 * an extension can bring page types, menus or theme files that its screens need. A setup that fails leaves the
 * extension installed and marked, so Site Health names it and the same install command finishes it.
 *
 * The answer is null when all is done, or one sentence for the owner.
 *
 * @method static string|null run(PackageData $package, array<string, mixed> $arguments = [], array<string, mixed> $setupArguments = [], ?ProgressReporter $reporter = null, bool $allowLegacyCommand = true, bool $alwaysSetUp = false)
 */
final class InstallAndSetUpExtensionAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly ExtensionLifecycleRepository $lifecycle) {}

    /** @param  array<string, mixed>  $arguments */
    private function setUp(PackageData $package, array $arguments, ?ProgressReporter $reporter, bool $allowLegacyCommand): bool
    {
        if (! $this->declaresSetup($package)) {
            return true;
        }

        // Marked first, so a setup that is killed half-way is not taken for a finished one.
        $this->lifecycle->markSetupPending($package->name, true);

        try {
            SetupPackageAction::run($package, $arguments, $reporter, $allowLegacyCommand);
        } catch (Throwable $throwable) {
            report($throwable);

            return false;
        }

        $this->lifecycle->markSetupPending($package->name, false);

        return true;
    }

    public static function command(string $package): string
    {
        return 'php artisan capell:extension-install ' . $package;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $setupArguments
     */
    public function handle(
        PackageData $package,
        array $arguments = [],
        array $setupArguments = [],
        ?ProgressReporter $reporter = null,
        bool $allowLegacyCommand = true,
        bool $alwaysSetUp = false,
    ): ?string {
        // Members first, in the order the bundle names them, which is the order they are installed in.
        $new = [];

        if ($package->getKind() === 'bundle') {
            foreach ($package->getRequirements() as $member) {
                $member = CapellCore::getPackage($member);

                if (! $member->isInstalled() && $this->isNew($member)) {
                    $new[] = $member;
                }
            }
        }

        if ($alwaysSetUp || $this->isNew($package)) {
            $new[] = $package;
        } elseif (! $package->isInstalled() && $this->declaresSetup($package)) {
            $reporter?->report((string) __('capell-core::extensions.setup.kept', ['extension' => $package->name, 'command' => self::command($package->name)]));
        }

        if (! $this->needsOnlySetup($package)) {
            InstallPackageAction::run($package, $arguments, $reporter, $allowLegacyCommand);
        }

        $unfinished = [];

        foreach ($new as $added) {
            if (! $this->setUp($added, $setupArguments, $reporter, $allowLegacyCommand)) {
                $unfinished[] = $added->name;
            }
        }

        return $unfinished === [] ? null : (string) __('capell-core::extensions.setup.failed', [
            'extensions' => implode(', ', $unfinished),
            'command' => self::command($unfinished[0]),
        ]);
    }

    private function declaresSetup(PackageData $package): bool
    {
        return filled($package->getSetupCommand()) || filled($package->getSetupAction());
    }

    private function needsOnlySetup(PackageData $package): bool
    {
        return $package->isInstalled()
            && $this->lifecycle->isSetupPending($package->name)
            && ! InstallPackageAction::activationPending($package);
    }

    /**
     * Whether the extension has nothing on this site yet. One that was removed can have left its content, which is the
     * owner's: its setup could put back a page or a menu item they took away.
     */
    private function isNew(PackageData $package): bool
    {
        if ($this->lifecycle->isSetupPending($package->name) || $this->lifecycle->stoppedInstallBegan($package->name) instanceof DateTimeInterface) {
            return true;
        }

        if ($package->isInstalled()) {
            return false;
        }

        if ($this->lifecycle->wasRemoved($package->name)) {
            return false;
        }

        $repository = resolve('migrator')->getRepository();

        if ($package->path === null || ! $repository->repositoryExists()) {
            return true;
        }

        // Settings count too: a theme can have settings and no table of its own.
        $names = array_merge(...array_map(
            static fn (string $folder): array => MigrationFileScanner::names($package->path . '/database/' . $folder),
            ['migrations', 'settings'],
        ));

        return array_intersect($names, $repository->getRan()) === []
            && array_filter($names, TableName::migrationRecorded(...)) === [];
    }
}
