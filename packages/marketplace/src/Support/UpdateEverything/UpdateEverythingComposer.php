<?php

declare(strict_types=1);

namespace Capell\Marketplace\Support\UpdateEverything;

use Capell\Admin\Support\Upgrade\ComposerUpdateCommand;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\Support\Process\RuntimeBinaryResolver;
use Capell\Marketplace\Actions\SnapshotComposerStateAction;
use Capell\Marketplace\Data\ExtensionListingData;
use Capell\Marketplace\Data\MarketplaceComposerResultData;
use Capell\Marketplace\Services\MarketplaceClient;
use Capell\Marketplace\Support\MarketplaceComposerAuthWorkspace;
use Capell\Marketplace\Support\MarketplaceComposerEnvironment;
use Closure;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Throwable;

/** The one Composer run for Core and every extension together, dry or real. */
final readonly class UpdateEverythingComposer
{
    public function __construct(
        private ProcessFactoryInterface $processes,
        private MarketplaceClient $marketplace,
        private RuntimeBinaryResolver $binaries = new RuntimeBinaryResolver,
        private MarketplaceComposerEnvironment $environment = new MarketplaceComposerEnvironment,
        private MarketplaceComposerAuthWorkspace $workspace = new MarketplaceComposerAuthWorkspace,
    ) {}

    /** @return list<string> */
    public function packages(): array
    {
        return array_values(CapellCore::getPackages()->map(static fn (object $package): string => (string) $package->name)->all());
    }

    public function update(bool $dryRun, int $timeoutSeconds): MarketplaceComposerResultData
    {
        return $this->withHome(fn (string $home): MarketplaceComposerResultData => $this->run($home, $dryRun, $timeoutSeconds));
    }

    /**
     * Give the work a Composer home that can download the paid extensions.
     *
     * @template TResult
     *
     * @param  Closure(string): TResult  $work
     * @return TResult
     */
    public function withHome(Closure $work): mixed
    {
        $this->workspace->sweep();
        $credentials = $this->credentials();

        if ($credentials === []) {
            $home = storage_path('framework/composer');
            $this->workspace->ensureDirectory($home);

            return $work($home);
        }

        $home = $this->workspace->create();

        try {
            $this->workspace->writeAuthFile($home, $credentials);

            return $work($home);
        } finally {
            $this->workspace->removeDirectory($home);
        }
    }

    private function run(string $home, bool $dryRun, int $timeoutSeconds): MarketplaceComposerResultData
    {
        $this->workspace->ensureDirectory($this->environment->cacheDirectory());

        $process = $this->processes->make(
            [
                ...$this->binaries->composer(),
                'update',
                ...ComposerUpdateCommand::packages($this->packages()),
                '--with-all-dependencies',
                '--no-interaction',
                '--no-scripts',
                '--no-plugins',
                '--no-audit',
                '--no-progress',
                '--no-ansi',
                ...(SnapshotComposerStateAction::run()->hasDevelopmentPackages() ? [] : ['--no-dev']),
                ...($dryRun ? ['--dry-run'] : []),
            ],
            base_path(),
            $this->environment->variables($home),
        );
        $process->setTimeout($timeoutSeconds);

        $timedOut = false;

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            $timedOut = true;
        }

        return new MarketplaceComposerResultData(
            exitCode: $timedOut ? 124 : ($process->getExitCode() ?? 1),
            output: $process->getOutput(),
            errorOutput: $process->getErrorOutput(),
            timedOut: $timedOut,
        )->redacted();
    }

    /**
     * What Composer needs to download the paid extensions. A site without them never asks. It is asked for an extension
     * that is up to date too, because Composer reads the list of every package it is told to update. One that is refused
     * is left out here, and Composer then says which address did not let it in.
     *
     * @return array<string, mixed>
     */
    private function credentials(): array
    {
        $credentials = [];

        try {
            $listings = $this->marketplace->extensionsByComposerNames($this->packages());
        } catch (Throwable) {
            return [];
        }

        foreach ($listings as $listing) {
            if (! $listing instanceof ExtensionListingData) {
                continue;
            }

            if (! $listing->isPaid) {
                continue;
            }

            try {
                $authorization = $this->marketplace->createUpgradeAuthorization(
                    composerName: $listing->composerName,
                    currentVersion: (string) CapellCore::getInstalledPrettyVersion($listing->composerName),
                );
                $credentials = array_replace_recursive($credentials, $authorization->composerAuth ?? []);
            } catch (Throwable) {
                // No right to it any more.
            }
        }

        return $credentials;
    }
}
