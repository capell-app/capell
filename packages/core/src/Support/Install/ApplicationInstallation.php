<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\SchemaProbeResult;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\TableName;
use Closure;
use Composer\InstalledVersions;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * Whether Capell is installed in this application, or only required with Composer.
 *
 * Until it is installed, the application keeps its own type names, policies and routes. Providers ask while
 * they boot, where no database may be read, so the answer comes from a small file. It is written after
 * package discovery from what the application's own files say, and put right from the database after
 * migrations and, at most once a minute, after a web request. Without a file Capell counts as installed.
 */
final class ApplicationInstallation
{
    private const int CHECK_AGAIN_AFTER_SECONDS = 60;

    /** @var array{installed: bool, checked_at: int}|false|null */
    private array|false|null $record = null;

    /** @var list<Closure(): void> */
    private array $waiting = [];

    private bool $registeredHere = false;

    public function __construct(private readonly Application $app, private readonly ?string $composerRoot = null) {}

    public function isInstalled(): bool
    {
        return $this->registeredHere || ($this->record()['installed'] ?? true) || InstallMode::isEmbedded();
    }

    /**
     * Runs the callback now, or once an installation begins in this process.
     *
     * @param  Closure(): void  $callback
     */
    public function whenInstalled(Closure $callback): void
    {
        if ($this->isInstalled()) {
            // Held back while providers registered, before the configuration said "embedded".
            $this->runWaiting();
            $callback();

            return;
        }

        $this->waiting[] = $callback;
    }

    /** From here on Capell is part of the application, for this process and for every one it starts. */
    public function begin(): void
    {
        $recorded = $this->record()['installed'] ?? null;

        if ($recorded === false || ($recorded === null && $this->isApplicationItself())) {
            $this->write(true);
        }

        $this->runWaiting();
    }

    /** Registers what is held back in this process only: a command of Capell's own needs it, installed or not. */
    public function runWaiting(): void
    {
        $this->registeredHere = true;

        if ($this->waiting === []) {
            return;
        }

        $waiting = $this->waiting;
        $this->waiting = [];

        foreach ($waiting as $callback) {
            $callback();
        }

        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }

    /** Composer has just changed the packages. Reads files only: a build step may have no database. */
    public function checkFiles(): void
    {
        if (($this->record()['installed'] ?? false) || ! $this->isApplicationItself()) {
            return;
        }

        $this->write(InstallMode::isEmbedded() || $this->filesNameCapell());
    }

    /** After a web request: finds an installation made elsewhere, without a query on every request. */
    public function checkAgain(): void
    {
        $record = $this->record();

        if ($record !== false && ($record['installed'] || $record['checked_at'] > Date::now()->getTimestamp() - self::CHECK_AGAIN_AFTER_SECONDS)) {
            return;
        }

        $this->checkDatabase();
    }

    public function checkDatabase(): void
    {
        if (($this->record()['installed'] ?? false) || ! $this->isApplicationItself()) {
            return;
        }

        $table = $this->app->make(RuntimeSchemaState::class)->tableResult(TableName::resolve('capell_extensions'), refresh: true);

        if ($table === SchemaProbeResult::Present) {
            $this->begin();

            return;
        }

        if ($table === SchemaProbeResult::Absent) {
            $this->write($this->record() === false && $this->filesNameCapell());

            return;
        }

        // A database that does not answer says nothing new; it is asked again after a minute, not at every request.
        if ($this->record() !== false) {
            $this->write(false);
        }
    }

    public function path(): string
    {
        return $this->app->storagePath('framework/cache/capell-installation.json');
    }

    /** @return array{installed: bool, checked_at: int}|false */
    private function record(): array|false
    {
        if ($this->record !== null) {
            return $this->record;
        }

        $contents = is_file($this->path()) ? @file_get_contents($this->path()) : false;
        $record = is_string($contents) ? json_decode($contents, true) : null;

        return $this->record = is_array($record) && is_bool($record['installed'] ?? null)
            ? ['installed' => $record['installed'], 'checked_at' => (int) ($record['checked_at'] ?? 0)]
            : false;
    }

    private function write(bool $installed): void
    {
        // Another process may have begun an installation since this one read the file.
        $this->record = null;
        if (! $installed && ($this->record()['installed'] ?? false)) {
            return;
        }

        $this->record = ['installed' => $installed, 'checked_at' => Date::now()->getTimestamp()];
        $directory = dirname($this->path());

        if (! is_dir($directory) || ! is_writable($directory)) {
            return;
        }

        $temporary = $this->path() . '.' . bin2hex(random_bytes(6));

        if (@file_put_contents($temporary, json_encode($this->record, JSON_THROW_ON_ERROR)) === false || ! @rename($temporary, $this->path())) {
            @unlink($temporary);
        }
    }

    /**
     * An installation leaves its migrations, its configuration, a panel and a changed User model in the
     * application, so one that names Capell nowhere has only required it.
     */
    private function filesNameCapell(): bool
    {
        $directories = array_values(array_filter(
            array_map($this->app->basePath(...), ['app', 'config', 'database', 'routes']),
            is_dir(...),
        ));

        try {
            $files = Finder::create()->files()->in($directories)->name(['*.php', '*.sql'])
                ->append(array_filter(array_map($this->app->basePath(...), ['bootstrap/app.php', 'bootstrap/providers.php']), is_file(...)));

            foreach ($files as $file) {
                if (stripos($file->getFilename(), 'capell') !== false || stripos((string) file_get_contents($file->getPathname()), 'capell') !== false) {
                    return true;
                }
            }

            return false;
        } catch (Throwable) {
            return true;
        }
    }

    /** False where Composer's root is another folder, as in a package's own test application. */
    private function isApplicationItself(): bool
    {
        $root = realpath($this->composerRoot ?? InstalledVersions::getRootPackage()['install_path']);

        return $root !== false && $root === realpath($this->app->basePath());
    }
}
