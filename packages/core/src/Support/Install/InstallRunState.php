<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

use Capell\Core\Actions\Install\DetectInitialInstallationAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\Install\InstallStoppedStepData;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Data\PackageData;
use Capell\Core\Exceptions\InstallAlreadyRunningException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Models\Site;
use Capell\Core\Support\Packages\TrustedCorePackages;
use Closure;
use Composer\InstalledVersions;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

final class InstallRunState
{
    // Stands in for the provider an install will scaffold before its path is known.
    private const string SCAFFOLD_TARGET = '';

    private const int LOCK_TIMEOUT_SECONDS = 10;

    /** Names the running installation to the commands it starts. */
    private const string RUN_ENVIRONMENT_KEY = 'CAPELL_INSTALL_RUN';

    /** @var list<array{message: string, count: int}> */
    public array $doctorWarnings = [];

    /** @var Collection<string, PackageData>|null */
    private ?Collection $selectedPackages = null;

    public function __construct(
        public readonly InstallInputData $inputData,
        public readonly ProgressReporter $reporter,
        private ?int $resolvedUserId = null,
        private bool $packageMetadataRefreshed = false,
        public readonly ?string $resumeCommand = null,
        public readonly bool $passwordOmitted = false,
        /** Each step has a process of its own, which starts with every package the earlier ones added. */
        public readonly bool $stepsHaveOwnProcess = false,
    ) {}

    public static function rememberInitialInstallation(bool $initial): void
    {
        if (! $initial) {
            return;
        }

        self::exclusively(static function (): void {
            $state = self::originState();
            $identity = self::installationIdentity();
            if (is_string($state['initial_installation'] ?? null)) {
                throw_unless(self::isOwnWork($state, $identity), RuntimeException::class, (string) __('capell-core::install.existing.changed'));

                return;
            }

            throw_unless(DetectInitialInstallationAction::run(), RuntimeException::class, 'The installation database is no longer empty. Restart the installer before continuing.');
            // Nothing of an installation that ended long ago says anything about this one.
            $administrator = $state['new_administrator'] ?? null;
            self::saveOriginState(['initial_installation' => $identity, 'new_administrator' => $administrator]);
            self::clearJournal();
        });
    }

    /**
     * A person who has everything deleted starts again: what an earlier run finished, or left in the database,
     * says nothing about this one.
     */
    public static function startAgain(bool $initial): void
    {
        self::exclusively(static function () use ($initial): void {
            $administrator = self::originState()['new_administrator'] ?? null;
            self::saveOriginState($initial
                ? ['initial_installation' => self::installationIdentity(), 'new_administrator' => $administrator]
                : []);
            self::clearJournal();
        });
    }

    /**
     * Run an installation, unless another one is at work in this application. The processes of the steps inherit
     * the lock, so a step that outlives its installer holds back the next one too.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $installation
     * @return TResult
     */
    public static function alone(Closure $installation): mixed
    {
        $lockPath = base_path('storage/framework/cache/capell-install.lock');
        File::ensureDirectoryExists(dirname($lockPath));
        $handle = fopen($lockPath, 'c');
        throw_unless(is_resource($handle), RuntimeException::class, 'Unable to open the install lock: ' . $lockPath);

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new InstallAlreadyRunningException((string) __('capell-core::install.existing.running'));
        }

        try {
            return $installation();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public static function checkpointInitialInstallation(): void
    {
        self::exclusively(static function (): void {
            $state = self::originState();
            if (is_string($state['initial_installation'] ?? null)) {
                $state['initial_installation'] = self::installationIdentity();
                self::saveOriginState($state);
                self::clearJournal();
            }
        });
    }

    /**
     * Follow what the installer itself writes to the tables that identify an installation, in this
     * process and in the ones it starts. A step that is cut off leaves the database as one of these
     * writes left it, so the next run can tell its own half-finished work from somebody else's.
     */
    public static function followOwnWrites(): void
    {
        $run = bin2hex(random_bytes(16));
        self::exclusively(static function () use ($run): void {
            $state = self::originState();
            if (is_string($state['initial_installation'] ?? null)) {
                self::saveOriginState([...$state, 'run' => $run]);
            }
        });
        putenv(self::RUN_ENVIRONMENT_KEY . '=' . $run);
        $_SERVER[self::RUN_ENVIRONMENT_KEY] = $run;
        self::listenForOwnWrites();
    }

    /** Called when the application starts, so that a command the installer runs is followed as well. */
    public static function listenForOwnWrites(): void
    {
        if (self::run() === null || app()->bound(self::RUN_ENVIRONMENT_KEY)) {
            return;
        }

        app()->instance(self::RUN_ENVIRONMENT_KEY, true);
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query): void {
            if (preg_match('/^\s*(?:select|pragma|show|explain|savepoint|release)\b/i', $query->sql) === 1) {
                return;
            }

            if (! str_contains($query->sql, new Site()->getTable()) && ! str_contains($query->sql, new CapellExtension()->getTable())) {
                return;
            }

            try {
                $state = self::originState();
                $run = self::run();
                if ($run !== null && is_string($state['run'] ?? null) && hash_equals($state['run'], $run)) {
                    File::append(self::journalPath(), self::installationIdentity() . "\n");
                }
            } catch (Throwable) {
                // The table is between two shapes; the next write, or the end of the step, records it.
            }
        });
    }

    public static function stopFollowingOwnWrites(): void
    {
        self::exclusively(static function (): void {
            $state = self::originState();
            if (array_key_exists('run', $state)) {
                unset($state['run']);
                self::saveOriginState($state);
            }
        });
        putenv(self::RUN_ENVIRONMENT_KEY);
        unset($_SERVER[self::RUN_ENVIRONMENT_KEY]);
    }

    public static function hasPendingInitialInstallation(): bool
    {
        $state = self::originState();

        return is_string($state['initial_installation'] ?? null) && self::isOwnWork($state, self::installationIdentity());
    }

    /** Every step ran, but the command was cut off before it built the assets and said how to sign in. */
    public static function awaitsClosingWork(): bool
    {
        $identity = self::originState()['closing'] ?? null;

        return is_string($identity) && hash_equals($identity, self::installationIdentity());
    }

    public static function recordCompletedStep(string $stepKey, InstallInputData $input): void
    {
        self::exclusively(static function () use ($stepKey, $input): void {
            $state = self::originState();
            if (! is_string($state['initial_installation'] ?? null) && ! is_string($state['closing'] ?? null)) {
                return;
            }

            $choices = self::choicesIdentity($input);
            $steps = ($state['choices'] ?? null) === $choices && is_array($state['completed_steps'] ?? null) ? $state['completed_steps'] : [];
            $state['choices'] = $choices;
            $state['completed_steps'] = array_values(array_unique([...$steps, $stepKey]));
            self::saveOriginState($state);
        });
    }

    /**
     * The steps an interrupted installation with the same answers need not repeat. The general steps are
     * cheap and put the application right again, so only the work on a package counts until all are done.
     *
     * @return list<string>
     */
    public static function stepsAlreadyCompleted(InstallInputData $input): array
    {
        $state = self::originState();
        $sameChoices = ($state['choices'] ?? null) === self::choicesIdentity($input);
        $steps = array_values(array_filter(is_array($state['completed_steps'] ?? null) ? $state['completed_steps'] : [], is_string(...)));

        if (self::awaitsClosingWork()) {
            throw_unless($sameChoices, RuntimeException::class, (string) __('capell-core::install.existing.refused'));

            return $steps;
        }

        return $sameChoices && self::hasPendingInitialInstallation()
            ? array_values(array_filter($steps, InstallPlan::isPackageLifecycleStep(...)))
            : [];
    }

    /** The account this installation makes has a password nobody has seen, so a later run still owes it a sign-in link. */
    public static function rememberNewAdministrator(string $email): void
    {
        self::exclusively(static function () use ($email): void {
            self::saveOriginState([...self::originState(), 'new_administrator' => $email]);
        });
    }

    public static function newAdministratorAwaitsLink(string $email): bool
    {
        return (self::originState()['new_administrator'] ?? null) === $email
            && (self::hasPendingInitialInstallation() || self::awaitsClosingWork());
    }

    /**
     * Whether a first install has started here and not finished, whatever the database holds
     * right now. Unlike hasPendingInitialInstallation() this stays true in the middle of a step,
     * while the install is still writing the rows that method compares.
     */
    public static function initialInstallationUnderway(): bool
    {
        return is_string(self::originState()['initial_installation'] ?? null);
    }

    /**
     * Whether this process belongs to a first install that is still running its steps. The installer draws a new
     * site's stored pages once its styles are built, so nothing has to draw them after each change before that.
     */
    public static function runsStepsOfInitialInstallation(): bool
    {
        return self::run() !== null && self::initialInstallationUnderway();
    }

    public static function completeInitialInstallation(bool $closingWorkFollows = false): void
    {
        self::exclusively(static function () use ($closingWorkFollows): void {
            $state = self::originState();
            if ($closingWorkFollows && is_string($state['initial_installation'] ?? null)) {
                $state['closing'] = self::installationIdentity();
            }

            unset($state['initial_installation'], $state['run']);
            self::saveOriginState($state);
            self::clearJournal();
        });
    }

    public static function completeClosingWork(): void
    {
        self::exclusively(static function (): void {
            self::saveOriginState([]);
        });
    }

    public static function recordStoppedStep(InstallStoppedStepData $step): void
    {
        self::exclusively(static function () use ($step): void {
            $state = self::progressState();
            $state['stopped_step'] = $step->toArray();
            self::saveProgressState($state);
        });
    }

    public static function stoppedStep(): ?InstallStoppedStepData
    {
        $step = self::progressState()['stopped_step'] ?? null;

        if (! is_array($step) || ! is_string($step['key'] ?? null) || ! is_string($step['label'] ?? null) || ! is_string($step['resumeCommand'] ?? null)) {
            return null;
        }

        return new InstallStoppedStepData($step['key'], $step['label'], $step['resumeCommand'], ($step['passwordOmitted'] ?? false) === true);
    }

    public static function clearStoppedStep(): void
    {
        self::exclusively(static function (): void {
            $state = self::progressState();
            unset($state['stopped_step']);
            self::saveProgressState($state);
        });
    }

    /** @param list<string> $paths */
    public static function recordScaffoldedPanelProviders(array $paths): void
    {
        self::exclusively(static function () use ($paths): void {
            foreach ($paths as $path) {
                if (is_file($path)) {
                    $state = self::progressState();
                    self::savePanelProvider($path, true, is_string($state['panel_scaffold_run'] ?? null) ? $state['panel_scaffold_run'] : null);
                    self::carryScaffoldThemeDecline($path);

                    return;
                }
            }
        });
    }

    /**
     * Persist the answer to the Capell theme prompt for a provider, or for the
     * provider this install will scaffold when no path exists yet.
     */
    public static function rememberPanelThemeDecision(?string $path, bool $accepted): void
    {
        self::exclusively(static function () use ($path, $accepted): void {
            $state = self::progressState();
            $key = self::themeDecisionKey($path);
            $declined = array_values(array_filter(self::declinedPanelThemes($state), static fn (string $declinedKey): bool => $declinedKey !== $key));

            if (! $accepted) {
                $declined[] = $key;
            }

            $state['declined_panel_themes'] = $declined;
            self::saveProgressState($state);
        });
    }

    public static function panelThemeDeclined(?string $path): bool
    {
        return in_array(self::themeDecisionKey($path), self::declinedPanelThemes(self::progressState()), true);
    }

    /**
     * Save a panel provider and record its identity as one step that no other
     * installer process can interleave with. The callback verifies and writes
     * the provider bytes; the recorded identity is the hash of $contents.
     *
     * @param  Closure(): void  $write
     */
    public static function commitPanelProviderSave(string $path, string $original, string $contents, Closure $write): void
    {
        self::exclusively(static function () use ($path, $original, $contents, $write): void {
            $write();
            self::recordSave($path, $original, $contents);
        });
    }

    /** @return list<string> */
    public static function scaffoldedPanelProviders(): array
    {
        $record = self::panelProviderRecord();
        $path = self::authorisedPanelProvider();

        return $record !== null && $record['pending'] && $path !== null ? [self::panelProviderKey($path)] : [];
    }

    public static function authorisedPanelProvider(): ?string
    {
        $record = self::panelProviderRecord();

        if ($record === null) {
            return null;
        }

        $path = str_starts_with($record['path'], DIRECTORY_SEPARATOR) ? $record['path'] : base_path($record['path']);
        $hash = is_file($path) ? hash_file('sha256', $path) : false;

        return $hash !== false && hash_equals($record['hash'], $hash) ? (realpath($path) ?: $path) : null;
    }

    public static function hasPanelProviderRecord(): bool
    {
        $state = self::progressState();

        return array_key_exists('panel_provider', $state) || ($state['scaffolded_panel_providers'] ?? []) !== [];
    }

    /**
     * Record the identity of the bytes a save intended, never whatever the file
     * holds afterwards, so a concurrent replacement is not adopted.
     */
    public static function recordPanelProviderSave(string $path, string $original, ?string $contents = null): void
    {
        self::exclusively(static function () use ($path, $original, $contents): void {
            self::recordSave($path, $original, $contents ?? $original);
        });
    }

    public static function retireScaffoldedPanelProviders(?string $runId = null): void
    {
        self::exclusively(static function () use ($runId): void {
            $record = self::panelProviderRecord();

            if ($record === null || ($runId !== null && $record['run'] !== null && $record['run'] !== $runId)) {
                return;
            }

            // Completing a step retires pending work, not ownership of the panel it serves.
            $state = self::progressState();
            $state['panel_provider'] = [...$record, 'pending' => false];
            unset($state['scaffolded_panel_providers']);
            self::saveProgressState($state);
        });
    }

    public static function usePanelScaffoldRun(string $runId): void
    {
        self::exclusively(static function () use ($runId): void {
            $state = self::progressState();
            $state['panel_scaffold_run'] = $runId;
            self::saveProgressState($state);
        });
    }

    public static function panelProviderKey(string $path): string
    {
        $absolutePath = realpath($path) ?: $path;
        $basePath = realpath(base_path()) ?: base_path();

        return str($absolutePath)->after($basePath . DIRECTORY_SEPARATOR)->toString();
    }

    /**
     * @return Collection<string, PackageData>
     */
    public function selectedPackages(): Collection
    {
        if ($this->selectedPackages instanceof Collection) {
            return $this->selectedPackages;
        }

        $this->selectedPackages = resolve(PackageWorkflowPlanner::class)->expandAndOrder(
            CapellCore::getPackages(),
            array_values(array_unique([
                ...$this->inputData->packages,
                ...$this->inputData->extraPackages,
            ])),
            $this->inputData->freshInstall,
        )->reject(fn (PackageData $package): bool => TrustedCorePackages::isCoreRuntimePackage($package->name));

        return $this->selectedPackages;
    }

    public function refreshSelectedPackages(): self
    {
        $this->selectedPackages = null;

        return $this;
    }

    public function packageMetadataIsRefreshed(): bool
    {
        return $this->packageMetadataRefreshed;
    }

    public function markPackageMetadataRefreshed(): self
    {
        $this->packageMetadataRefreshed = true;

        return $this;
    }

    public function setResolvedUser(Authenticatable $user): self
    {
        return $this->useResolvedUserId((int) $user->getAuthIdentifier());
    }

    public function useResolvedUserId(int $userId): self
    {
        $this->resolvedUserId = $userId;

        return $this;
    }

    public function resolvedUserId(): ?int
    {
        return $this->resolvedUserId;
    }

    public function resolvedUser(): Authenticatable
    {
        throw_if($this->resolvedUserId === null, RuntimeException::class, 'User must be resolved before this step. Run resolve-user first.');

        /** @var class-string<Model&Authenticatable> $userModel */
        $userModel = config('auth.providers.users.model');

        $user = $userModel::query()->find($this->resolvedUserId);

        if (! $user instanceof Authenticatable) {
            throw new RuntimeException(sprintf('Resolved user %d not found.', $this->resolvedUserId));
        }

        return $user;
    }

    /** @param array<string, mixed> $state */
    private static function isOwnWork(array $state, string $identity): bool
    {
        $known = is_file(self::journalPath()) ? file(self::journalPath(), FILE_IGNORE_NEW_LINES) : [];

        return in_array($identity, [$state['initial_installation'] ?? null, ...($known === false ? [] : $known)], true);
    }

    /** Read from the process itself: the request keeps a copy from before the installer set it. */
    private static function run(): ?string
    {
        $run = getenv(self::RUN_ENVIRONMENT_KEY);

        return is_string($run) && $run !== '' ? $run : null;
    }

    private static function clearJournal(): void
    {
        File::delete(self::journalPath());
    }

    private static function journalPath(): string
    {
        return base_path('storage/framework/capell-install-origin/own-writes');
    }

    private static function choicesIdentity(InstallInputData $input): string
    {
        return hash('sha256', serialize([
            InstalledVersions::getVersion('capell-app/core') ?? InstalledVersions::getVersion('capell-app/capell'),
            $input->siteUrl, $input->siteName, $input->languages, $input->demoContent, $input->demoSites, $input->demoLanguages,
            $input->selectedThemeKey, $input->seedDefaultData, $input->adminPanel,
        ]));
    }

    private static function installationIdentity(): string
    {
        $connection = config('database.default');
        $database = config('database.connections.' . (is_string($connection) ? $connection : ''));
        $records = [];
        foreach ([Site::class, CapellExtension::class] as $modelClass) {
            $model = new $modelClass;
            $records[$modelClass] = $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())
                ? $model->newQueryWithoutScopes()->orderBy($model->getKeyName())->get()->map(fn (Model $row): array => $row->getAttributes())->all()
                : null;
        }

        return hash('sha256', serialize([base_path(), $connection, $database, $records]));
    }

    /** @return array<string, mixed> */
    private static function originState(): array
    {
        $value = self::originStore()->get('initial-installation', []);

        return is_array($value) ? $value : [];
    }

    /** @param array<string, mixed> $state */
    private static function saveOriginState(array $state): void
    {
        throw_unless(self::originStore()->forever('initial-installation', $state), RuntimeException::class, 'Unable to persist installation provenance.');
    }

    private static function originStore(): Repository
    {
        return Cache::build(['driver' => 'file', 'path' => base_path('storage/framework/capell-install-origin')]);
    }

    private static function savePanelProvider(string $path, bool $pending, ?string $run, ?string $hash = null): void
    {
        $hash ??= hash_file('sha256', $path);
        throw_unless(is_string($hash), RuntimeException::class, 'Unable to read panel provider identity.');
        $state = self::progressState();
        $state['panel_provider'] = ['path' => self::panelProviderKey($path), 'hash' => $hash, 'pending' => $pending, 'run' => $run];
        unset($state['scaffolded_panel_providers']);
        self::saveProgressState($state);
    }

    private static function recordSave(string $path, string $original, string $contents): void
    {
        $record = self::panelProviderRecord();
        $wasOwned = $record !== null && $record['path'] === self::panelProviderKey($path) && hash_equals($record['hash'], hash('sha256', $original));
        self::savePanelProvider($path, $wasOwned && $record['pending'], $wasOwned ? $record['run'] : null, hash('sha256', $contents));
    }

    /**
     * Serialise install-state writes across installer processes. Callers never
     * nest: each public mutation takes the lock once and uses private helpers.
     * A holder that never releases fails this request after a bounded wait.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    private static function exclusively(Closure $callback): mixed
    {
        $lockPath = base_path('storage/framework/cache/capell-install-state.lock');
        File::ensureDirectoryExists(dirname($lockPath));
        $handle = fopen($lockPath, 'c');
        throw_unless(is_resource($handle), RuntimeException::class, 'Unable to open the install state lock: ' . $lockPath);

        $deadline = microtime(true) + self::LOCK_TIMEOUT_SECONDS;

        while (! flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($handle);

                throw new RuntimeException(sprintf(
                    'Another installer process has held the install state lock for more than %d seconds. Wait for it to finish, or stop it, then retry. Lock file: %s',
                    self::LOCK_TIMEOUT_SECONDS,
                    $lockPath,
                ));
            }

            Sleep::usleep(50_000);
        }

        try {
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private static function carryScaffoldThemeDecline(string $path): void
    {
        $state = self::progressState();
        $declined = self::declinedPanelThemes($state);

        if (! in_array(self::SCAFFOLD_TARGET, $declined, true)) {
            return;
        }

        $declined = array_filter($declined, static fn (string $key): bool => $key !== self::SCAFFOLD_TARGET);
        $state['declined_panel_themes'] = array_values(array_unique([...$declined, self::panelProviderKey($path)]));
        self::saveProgressState($state);
    }

    private static function themeDecisionKey(?string $path): string
    {
        return $path === null || $path === '' ? self::SCAFFOLD_TARGET : self::panelProviderKey(str_starts_with($path, DIRECTORY_SEPARATOR) ? $path : base_path($path));
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<string>
     */
    private static function declinedPanelThemes(array $state): array
    {
        $declined = $state['declined_panel_themes'] ?? [];

        return is_array($declined) ? array_values(array_filter($declined, is_string(...))) : [];
    }

    /** @return array{path: string, hash: string, pending: bool, run: ?string}|null */
    private static function panelProviderRecord(): ?array
    {
        $state = self::progressState();
        $record = $state['panel_provider'] ?? null;

        if (is_array($record) && is_string($record['path'] ?? null) && is_string($record['hash'] ?? null)) {
            return [
                'path' => $record['path'],
                'hash' => $record['hash'],
                'pending' => ($record['pending'] ?? false) === true,
                'run' => is_string($record['run'] ?? null) ? $record['run'] : null,
            ];
        }

        $legacy = $state['scaffolded_panel_providers'] ?? [];

        foreach (is_array($legacy) ? $legacy : [] as $path => $hash) {
            // Path-only records cannot establish ownership of the current file.
            if (is_string($path) && is_string($hash)) {
                return ['path' => $path, 'hash' => $hash, 'pending' => true, 'run' => null];
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function progressState(): array
    {
        $state = self::progressStore()->get('capell.install.state', []);

        return is_array($state) ? $state : [];
    }

    /** @param array<string, mixed> $state */
    private static function saveProgressState(array $state): void
    {
        throw_unless(self::progressStore()->forever('capell.install.state', $state), RuntimeException::class, 'Unable to persist panel provider ownership.');
    }

    private static function progressStore(): Repository
    {
        // File-backed install progress survives fresh invocations before database setup.
        return Cache::build([
            'driver' => 'file',
            'path' => base_path('storage/framework/cache/data'),
        ]);
    }
}
