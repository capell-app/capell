<?php

declare(strict_types=1);

namespace Capell\Frontend\Tests\Support;

use Capell\Tests\Support\OwnedApplicationPaths;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Console\VendorPublishCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

/** An application folder of its own for the real frontend install and upgrade, whose Laravel commands can be made to fail. */
final readonly class FrontendLifecycleHost
{
    private OwnedApplicationPaths $paths;

    public function __construct(Application $application)
    {
        $shared = $application->basePath() . DIRECTORY_SEPARATOR;
        $this->paths = new OwnedApplicationPaths($application);

        // Providers worked out where they publish to when they booted, in the folder every test shares.
        foreach (ServiceProvider::$publishGroups as $tag => $targets) {
            ServiceProvider::$publishGroups[$tag] = array_map(
                fn (string $target): string => str_starts_with($target, $shared)
                    ? $this->paths->root . DIRECTORY_SEPARATOR . substr($target, strlen($shared))
                    : $target,
                $targets,
            );
        }

        // The test case has added these without their migration files, which the commands run themselves.
        DB::table('settings')->where('group', 'frontend')->delete();
    }

    public static function replaceCommand(string $signature, int $exitCode): void
    {
        Artisan::registerCommand(new class($signature, $exitCode) extends Command
        {
            public function __construct(string $signature, private readonly int $exitCode)
            {
                $this->signature = $signature;
                parent::__construct();
            }

            public function handle(): int
            {
                return $this->exitCode;
            }
        });
    }

    /** Every other tag is still published. */
    public function failPublishing(string $tag): void
    {
        Artisan::registerCommand(new class(new Filesystem, $tag) extends VendorPublishCommand
        {
            public function __construct(Filesystem $files, private readonly string $failedTag)
            {
                parent::__construct($files);
            }

            public function handle(): int
            {
                if (in_array($this->failedTag, (array) $this->option('tag'), true)) {
                    return 7;
                }

                parent::handle();

                return self::SUCCESS;
            }
        });
    }

    public function failMigrating(): void
    {
        self::replaceCommand('migrate {--path=} {--force}', Command::FAILURE);
    }

    public function restore(): void
    {
        $this->paths->restore();
    }
}
