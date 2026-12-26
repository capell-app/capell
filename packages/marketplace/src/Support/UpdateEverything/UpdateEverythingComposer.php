<?php

declare(strict_types=1);

namespace Capell\Marketplace\Support\UpdateEverything;

use Capell\Admin\Support\Upgrade\ComposerUpdateCommand;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\Support\Process\RuntimeBinaryResolver;
use Capell\Marketplace\Actions\UpdateMarketplaceExtensionAction;
use Capell\Marketplace\Data\ExtensionListingData;
use Capell\Marketplace\Data\MarketplaceComposerResultData;
use Capell\Marketplace\Services\MarketplaceClient;
use Capell\Marketplace\Support\MarketplaceComposerAuthWorkspace;
use Capell\Marketplace\Support\MarketplaceComposerEnvironment;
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
        $this->workspace->sweep();
        $credentials = $this->credentials();

        if ($credentials === []) {
            $home = storage_path('framework/composer');
            $this->workspace->ensureDirectory($home);

            return $this->run($home, $dryRun, $timeoutSeconds);
        }

        $home = $this->workspace->create();

        try {
            $this->workspace->writeAuthFile($home, $credentials);

            return $this->run($home, $dryRun, $timeoutSeconds);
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
     * What Composer needs to download the paid extensions. A site without them never asks. One that is refused is left
     * out here, and Composer then says which package it could not read.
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
                $acquisition = resolve(UpdateMarketplaceExtensionAction::class)->authorise($listing->composerName)['acquisition'];
                $credentials = array_replace_recursive($credentials, $acquisition->composerAuth ?? []);
            } catch (Throwable) {
                // No newer version, or no right to it.
            }
        }

        return $credentials;
    }
}
