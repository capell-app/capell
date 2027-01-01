<?php

declare(strict_types=1);

namespace Capell\Marketplace\Actions\UpdateEverything;

use Capell\Admin\Actions\Upgrade\ReadLatestUpgradeSnapshotAction;
use Capell\Admin\Data\Upgrade\UpgradeAdvisorySnapshotData;
use Capell\Admin\Data\Upgrade\UpgradeNoticeData;
use Capell\Core\Actions\Upgrade\RunCapellUpgradeAction;
use Capell\Core\Console\Commands\UpgradeCommand;
use Capell\Core\Enums\CacheEnum;
use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Enums\Upgrade\UpgradeLockState;
use Capell\Core\Enums\Upgrade\UpgradeStage;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\UpgradeRun;
use Capell\Core\Models\UpgradeRunEvent;
use Capell\Core\Support\Composer\ComposerProcessEnvironment;
use Capell\Core\Support\Composer\ComposerStateSnapshot;
use Capell\Core\Support\Database\DatabasePlatformRegistry;
use Capell\Core\Support\Database\QueryDialects\SessionActivityStatements;
use Capell\Core\Support\Json\JsonCodec;
use Capell\Core\Support\Process\ArtisanProcessEnvironment;
use Capell\Core\Support\Process\ArtisanSubprocessRunner;
use Capell\Core\Support\Upgrade\DatabaseUpgradeLock;
use Capell\Core\Support\Upgrade\MachineIdentity;
use Capell\Core\Support\Upgrade\UpgradeLockHolder;
use Capell\Core\Support\Upgrade\UpgradeProcessProof;
use Capell\Marketplace\Actions\RedactMarketplaceDiagnosticContextAction;
use Capell\Marketplace\Actions\RestoreComposerStateAction;
use Capell\Marketplace\Actions\SnapshotComposerStateAction;
use Capell\Marketplace\Contracts\MarketplaceComposerScriptRunner;
use Capell\Marketplace\Data\MarketplaceComposerResultData;
use Capell\Marketplace\Data\UpdateEverythingRunData;
use Capell\Marketplace\Enums\UpdateEverythingStage;
use Capell\Marketplace\Enums\UpdateEverythingStatus;
use Capell\Marketplace\Exceptions\UpdateEverythingFailedException;
use Capell\Marketplace\Jobs\AbstractMarketplaceOperationJob;
use Capell\Marketplace\Support\MarketplaceComposerAuthWorkspace;
use Capell\Marketplace\Support\MarketplaceComposerEnvironment;
use Capell\Marketplace\Support\UpdateEverything\ComposerChanges;
use Capell\Marketplace\Support\UpdateEverything\DatabaseCopy;
use Capell\Marketplace\Support\UpdateEverything\SitePages;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingComposer;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingRight;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingStore;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Throwable;

/**
 * Does the work of one run, as the only process that may.
 *
 * The step it is at is stored before the step starts, and every step can be done twice, so another process can take
 * the run up where this one was stopped. Composer replaces the very code that runs here. Whatever has to use the new
 * code therefore runs in a process of its own.
 */
final class RunUpdateEverythingAction
{
    use AsFake;
    use AsObject;

    /** A run whose process keeps dying is not taken up for ever. */
    public const int MAX_STARTS = 3;

    private const int PAGE_TRIES = 3;

    private const int UPGRADE_SECONDS = 1800;

    private const int COMMAND_SECONDS = 600;

    private const int LOCK_WAIT_SECONDS = 30;

    private const int DETAIL_LENGTH = 3000;

    public function __construct(
        private readonly UpdateEverythingStore $store,
        private readonly UpdateEverythingComposer $composer,
        private readonly DatabaseCopy $copy,
        private readonly SitePages $pages,
        private readonly ArtisanSubprocessRunner $artisan,
        private readonly Filesystem $files,
    ) {}

    public function handle(string $runId): void
    {
        $this->store->whileWorking(function () use ($runId): bool {
            $run = $this->store->read();

            if (! $run instanceof UpdateEverythingRunData || $run->id !== $runId) {
                return false;
            }

            // Installing, updating or removing one extension holds the same lock.
            $lock = Cache::lock('capell-marketplace:composer-install', $run->status === UpdateEverythingStatus::Looking ? 1200 : 7200);

            // The process that was stopped still holds it. This one has its place: the file lock says that it is gone.
            if ($run->status === UpdateEverythingStatus::Running) {
                $lock->forceRelease();
            }

            if (! $lock->get()) {
                // A closed site keeps what it says, and the scheduler asks again in a minute.
                if (in_array($run->status, [UpdateEverythingStatus::Looking, UpdateEverythingStatus::Queued], true)) {
                    $this->end($run, UpdateEverythingStatus::Refused, 'busy');
                }

                return false;
            }

            try {
                match ($run->status) {
                    UpdateEverythingStatus::Looking => $this->look($run),
                    UpdateEverythingStatus::Queued => $this->begin($run),
                    UpdateEverythingStatus::Running, UpdateEverythingStatus::Closed => $this->takeUp($run),
                    default => null,
                };
            } finally {
                $lock->release();
            }

            return true;
        });
    }

    private function look(UpdateEverythingRunData $run): void
    {
        try {
            $this->assertPossible($run);
            $this->findChanges($run);
        } catch (UpdateEverythingFailedException $exception) {
            $this->end($run, UpdateEverythingStatus::Refused, $exception->reason, $exception->detail);

            return;
        } catch (Throwable $throwable) {
            report($throwable);
            $this->end($run, UpdateEverythingStatus::Refused, 'unknown', $throwable->getMessage());

            return;
        }

        if ($run->changes === []) {
            $this->end($run, UpdateEverythingStatus::Refused, 'nothing_to_update');

            return;
        }

        $run->status = UpdateEverythingStatus::Ready;
        $this->store->write($run);
    }

    /** Everything is asked once more, because the list may be half an hour old. */
    private function begin(UpdateEverythingRunData $run): void
    {
        $agreed = $run->changes;

        try {
            $this->assertPossible($run);

            throw_if(app()->isDownForMaintenance(), UpdateEverythingFailedException::class, 'closed_already');

            $this->findChanges($run);
        } catch (UpdateEverythingFailedException $exception) {
            $this->end($run, UpdateEverythingStatus::Refused, $exception->reason, $exception->detail);

            return;
        } catch (Throwable $throwable) {
            report($throwable);
            $this->end($run, UpdateEverythingStatus::Refused, 'unknown', $throwable->getMessage());

            return;
        }

        if ($run->changes !== $agreed) {
            $this->end($run, $run->changes === [] ? UpdateEverythingStatus::Refused : UpdateEverythingStatus::Ready, $run->changes === [] ? 'nothing_to_update' : 'list_changed');

            return;
        }

        $run->status = UpdateEverythingStatus::Running;
        $run->stage = UpdateEverythingStage::Close;
        $run->starts = 1;

        $this->store->write($run);
        $this->work($run);
    }

    private function takeUp(UpdateEverythingRunData $run): void
    {
        if ($run->status === UpdateEverythingStatus::Closed) {
            // A person asks again. Composer has to fetch the release that mends what failed, and what was done is skipped.
            $run->stage = UpdateEverythingStage::Close;
            $run->starts = 0;
            // What the last try could not do, this one may.
            $run->notes = [];
        }

        $run->starts++;
        $run->status = UpdateEverythingStatus::Running;
        $run->continueRequested = false;
        $run->reason = null;
        $run->detail = null;
        $run->command = null;

        $this->store->write($run);

        if ($run->starts > 2 * self::MAX_STARTS) {
            // Going back is stopped every time as well, so a person has to do it.
            $this->stayClosed($run);

            return;
        }

        if ($run->starts > self::MAX_STARTS) {
            $this->fail($run, 'stopped_often');

            return;
        }

        $this->work($run);
    }

    private function work(UpdateEverythingRunData $run): void
    {
        $stage = $run->stage ?? UpdateEverythingStage::Close;

        try {
            while ($stage instanceof UpdateEverythingStage) {
                $run->stage = $stage;
                $this->store->write($run);
                $this->perform($stage, $run);
                $stage = $stage->next();
            }
        } catch (UpdateEverythingFailedException $exception) {
            $this->fail($run, $exception->reason, $exception->detail);

            return;
        } catch (Throwable $throwable) {
            report($throwable);
            $this->fail($run, 'unknown', $throwable->getMessage());

            return;
        }

        $this->end($run, UpdateEverythingStatus::Succeeded);
        $this->tidyUp($run);
    }

    private function perform(UpdateEverythingStage $stage, UpdateEverythingRunData $run): void
    {
        match ($stage) {
            UpdateEverythingStage::Close => $this->close($run),
            UpdateEverythingStage::Copy => $run->copyLocation ??= $this->copyDatabase($run),
            UpdateEverythingStage::Composer => $this->updatePackages($run),
            UpdateEverythingStage::Start => $this->assertNewCodeStarts(),
            UpdateEverythingStage::Upgrade => $this->upgradeDatabase($run),
            UpdateEverythingStage::Check => $this->assertPagesAnswer($run, 'pages_broken'),
            UpdateEverythingStage::Open => $this->open(),
        };
    }

    private function assertPossible(UpdateEverythingRunData $run): void
    {
        throw_unless(UpdateEverythingRight::stillHeldBy($run->userId), UpdateEverythingFailedException::class, 'no_right');

        $obstacles = ListUpdateEverythingObstaclesAction::run();

        throw_if($obstacles !== [], UpdateEverythingFailedException::class, 'obstacles', implode("\n", array_map(
            static fn (string $obstacle): string => (string) __('capell-marketplace::update_everything.obstacles.' . $obstacle),
            $obstacles,
        )));

        // Without an answer now, nothing could tell afterwards whether the site still works.
        $run->pages = $this->pages->ask();
        $broken = $this->pages->broken($run->pages);

        throw_if($broken !== [], UpdateEverythingFailedException::class, 'pages_unreachable', implode("\n", $broken));
    }

    private function findChanges(UpdateEverythingRunData $run): void
    {
        $result = $this->composer->update(dryRun: true, timeoutSeconds: AbstractMarketplaceOperationJob::composerTimeoutSeconds());

        if (! $result->successful()) {
            $words = $this->composerWords($result);

            throw new UpdateEverythingFailedException(preg_match('/\(HTTP 40[13]\)/', $words) === 1 ? 'no_download_right' : 'composer_refused', $words);
        }

        // Composer writes its list to the error stream.
        $run->changes = ComposerChanges::parse($result->errorOutput . "\n" . $result->output);
        $run->heldBack = $this->heldBack($run->changes);
    }

    /**
     * @param  list<array{name: string, from: string|null, to: string|null}>  $changes
     * @return list<array{name: string, stays: string, exists: string}>
     */
    private function heldBack(array $changes): array
    {
        $snapshot = ReadLatestUpgradeSnapshotAction::run();

        if (! $snapshot instanceof UpgradeAdvisorySnapshotData) {
            return [];
        }

        $after = array_column($changes, 'to', 'name');
        $heldBack = [];

        foreach ($snapshot->updates as $update) {
            $notice = UpgradeNoticeData::fromPayload($update);

            foreach ($notice->composerNames as $name) {
                $version = $after[$name] ?? CapellCore::getInstalledPrettyVersion($name);

                if (is_string($version) && $notice->recommendedVersion !== ''
                    && version_compare(ltrim($version, 'v'), ltrim($notice->recommendedVersion, 'v'), '<')) {
                    $heldBack[$name] = ['name' => $name, 'stays' => $version, 'exists' => $notice->recommendedVersion];
                }
            }
        }

        return array_values($heldBack);
    }

    private function close(UpdateEverythingRunData $run): void
    {
        if (app()->isDownForMaintenance()) {
            return;
        }

        // The site was in use since the copy, on a database that is still the old one, so a new copy is the better way back.
        if (! $run->databaseChanged && $run->copyLocation !== null) {
            $run->copyLocation = null;
            $this->store->write($run);
        }

        // The page is drawn now and served without Laravel, so visitors see it while Composer replaces Laravel.
        $exitCode = Artisan::call('down', [
            '--secret' => $run->secret,
            '--render' => 'capell-marketplace::update-everything.closed',
            '--retry' => 60,
            '--refresh' => 30,
        ]);

        throw_if($exitCode !== 0 || ! app()->maintenanceMode()->active(), UpdateEverythingFailedException::class, 'could_not_close', Artisan::output());
    }

    private function copyDatabase(UpdateEverythingRunData $run): ?string
    {
        try {
            return $this->copy->make($run->copy);
        } catch (Throwable $throwable) {
            throw new UpdateEverythingFailedException('no_copy', $throwable->getMessage());
        }
    }

    private function updatePackages(UpdateEverythingRunData $run): void
    {
        $this->loadWhatIsNeededLater();

        // Kept from the first try: by the second one Composer may have changed the files already.
        if (! $this->snapshot($run) instanceof ComposerStateSnapshot) {
            SnapshotComposerStateAction::run()->saveTo($this->snapshotDirectory($run));
        }

        $before = SnapshotComposerStateAction::run();
        $wereInPlace = $run->databaseChanged && $run->packagesInPlace;
        $run->packagesInPlace = false;
        $this->store->write($run);

        $result = $this->composer->update(dryRun: false, timeoutSeconds: AbstractMarketplaceOperationJob::composerTimeoutSeconds());

        if (! $result->successful()) {
            // Without an answer from its sources Composer replaces nothing. The upgrade can still go on with what is in
            // place, and the site does not stay closed only because nothing newer could be fetched.
            throw_unless($wereInPlace && $before->matchesDisk(), UpdateEverythingFailedException::class, 'composer_failed', $this->composerWords($result));

            $run->notes[] = 'composer';
            Log::warning('Update everything: no newer versions could be fetched, so the update goes on with those in place.', [
                'run' => $run->id,
                'detail' => $this->readable($this->composerWords($result)),
            ]);
        }

        $run->packagesInPlace = true;

        $this->rebuildPackageList();

        if (! $this->replayRootScripts()) {
            $run->notes[] = 'scripts';
        }
    }

    /** The site's own scripts after Composer, which also put the admin's styles and scripts of these versions in place. */
    private function replayRootScripts(): bool
    {
        $scripts = resolve(MarketplaceComposerScriptRunner::class)
            ->replayRootScript(MarketplaceComposerScriptRunner::POST_AUTOLOAD_DUMP, self::COMMAND_SECONDS);

        return ! $scripts instanceof MarketplaceComposerResultData || $scripts->successful();
    }

    private function assertNewCodeStarts(): void
    {
        [$exitCode, $output] = $this->command(['capell:health-probe'], self::COMMAND_SECONDS);

        throw_if($exitCode !== 0, UpdateEverythingFailedException::class, 'does_not_start', $output);
    }

    private function upgradeDatabase(UpdateEverythingRunData $run): void
    {
        $lastUpgrade = (int) UpgradeRun::query()->max('id');

        // Stored before it is true. A process that dies in the next line must not lead to old code on a new database.
        $before = $run->databaseChanged;
        $run->databaseChanged = true;
        $this->store->write($run);

        [$exitCode, $output, $waited] = $this->commandUpgrade();

        if ($exitCode !== 0) {
            // Whoever held the lock may have changed the database, and the record of this upgrade does not say so.
            $run->databaseChanged = $before || $waited || ! $this->stoppedBeforeTheDatabase($lastUpgrade);

            throw new UpdateEverythingFailedException('upgrade_failed', $output);
        }

        [$exitCode] = $this->command(['capell:frontend-after-install', '--apply', '--no-interaction'], self::COMMAND_SECONDS);

        if ($exitCode !== 0) {
            $run->notes[] = 'styles';
        }
    }

    /**
     * An upgrade that was killed on this server does not stop the next one. Where its end cannot be seen, or a part of it
     * still works, a taken-up run waits instead of leaving the site closed.
     *
     * @return array{0: int, 1: string, 2: bool} The last one says whether another upgrade held the lock.
     */
    private function commandUpgrade(): array
    {
        $waited = 0;

        while (true) {
            $answer = $this->command(['capell:upgrade', '--force', '--no-interaction'], self::UPGRADE_SECONDS, [UpgradeCommand::STEP_OF_ANOTHER_PROGRAM => '1']);

            if ($answer[0] !== RunCapellUpgradeAction::UPGRADE_LOCKED || $waited > RunCapellUpgradeAction::UPGRADE_LOCK_SECONDS) {
                return [$answer[0], $answer[1], $waited > 0];
            }

            // Every try leaves a failed upgrade in the history, so the next one waits until the lock is free.
            do {
                Sleep::for(self::LOCK_WAIT_SECONDS)->seconds();
                $waited += self::LOCK_WAIT_SECONDS;
            } while ($waited <= RunCapellUpgradeAction::UPGRADE_LOCK_SECONDS && resolve(DatabaseUpgradeLock::class)->isHeld(CacheEnum::UpgradeLock->value));
        }
    }

    /** The upgrade checks first and then migrates. Its own record says which of the two it had reached. */
    private function stoppedBeforeTheDatabase(int $lastUpgrade): bool
    {
        try {
            $upgrade = UpgradeRun::query()->where('id', '>', $lastUpgrade)->latest('id')->first();

            return $upgrade instanceof UpgradeRun
                && ! UpgradeRunEvent::query()
                    ->where('upgrade_run_id', $upgrade->getKey())
                    ->whereIn('stage', array_map(
                        static fn (UpgradeStage $stage): string => $stage->value,
                        array_filter(UpgradeStage::cases(), static fn (UpgradeStage $stage): bool => ! in_array($stage, [UpgradeStage::Readiness, UpgradeStage::Queue, UpgradeStage::Failed], true)),
                    ))
                    ->exists();
        } catch (Throwable) {
            // Not knowing is not the same as nothing having happened.
            return false;
        }
    }

    private function assertPagesAnswer(UpdateEverythingRunData $run, string $reason): void
    {
        $broken = [];

        // The first visit after an update builds what was cached before, and can take longer than a visitor would wait.
        for ($try = 1; $try <= self::PAGE_TRIES; $try++) {
            $broken = $this->pages->broken($this->pages->ask($run->secret), $run->pages);

            if ($broken === []) {
                return;
            }

            if ($try < self::PAGE_TRIES) {
                Sleep::for(5)->seconds();
            }
        }

        throw new UpdateEverythingFailedException($reason, implode("\n", $broken));
    }

    private function open(): void
    {
        app()->maintenanceMode()->deactivate();
        $this->files->delete(storage_path('framework/maintenance.php'));
    }

    private function fail(UpdateEverythingRunData $run, string $reason, ?string $detail = null): void
    {
        if ($run->databaseChanged) {
            $this->end($run, UpdateEverythingStatus::Closed, $reason, $detail, 'php artisan capell:update-everything --continue');

            return;
        }

        try {
            $snapshot = $this->snapshot($run);

            if ($snapshot instanceof ComposerStateSnapshot) {
                // From here on nobody knows which versions are in place, so whoever takes this up starts with Composer.
                $run->stage = UpdateEverythingStage::Composer;
                $this->store->write($run);

                if ($this->putBack($snapshot)) {
                    $this->rebuildPackageList();
                    $this->assertNewCodeStarts();
                    // What the new versions put in public and compiled from their views does not fit the old ones.
                    $this->replayRootScripts();
                    $this->command(['view:clear'], self::COMMAND_SECONDS);
                }
            }

            if (app()->isDownForMaintenance()) {
                $this->assertPagesAnswer($run, 'could_not_go_back');
            }
        } catch (Throwable $throwable) {
            report($throwable);
            $this->stayClosed($run, trim($detail . "\n\n" . $throwable->getMessage()));

            return;
        }

        $this->open();
        $this->end($run, UpdateEverythingStatus::WentBack, $reason, $detail);
    }

    private function stayClosed(UpdateEverythingRunData $run, ?string $detail = null): void
    {
        $this->end($run, UpdateEverythingStatus::Closed, 'could_not_go_back', $detail, $this->commandToGoBack($run));
    }

    /** It puts composer.json and composer.lock back too, because going back may have failed before it got to them. */
    private function commandToGoBack(UpdateEverythingRunData $run): string
    {
        $snapshot = $this->snapshot($run);

        // Kept before Composer starts, so without it Composer has changed nothing.
        if (! $snapshot instanceof ComposerStateSnapshot) {
            return 'php artisan up';
        }

        $kept = [$this->snapshotDirectory($run) . '/composer.json'];

        if ($snapshot->lockContents !== null) {
            $kept[] = $this->snapshotDirectory($run) . '/composer.lock';
        }

        return sprintf(
            'cp %s . && composer install%s && php artisan up',
            implode(' ', array_map(escapeshellarg(...), $kept)),
            $snapshot->hasDevelopmentPackages() ? '' : ' --no-dev',
        );
    }

    /** The old version of a paid extension has to be downloaded again as well. */
    private function putBack(ComposerStateSnapshot $snapshot): bool
    {
        return $this->composer->withHome(
            static fn (string $home): bool => RestoreComposerStateAction::run($snapshot, self::COMMAND_SECONDS, [], $home),
        );
    }

    /** What the old or new code had cached about its packages is not true for the other one. */
    private function rebuildPackageList(): void
    {
        $cache = app()->bootstrapPath('cache');

        foreach ([...$this->files->glob($cache . '/capell-*'), $cache . '/packages.php', $cache . '/services.php'] as $path) {
            $this->files->isDirectory($path) ? $this->files->deleteDirectory($path) : $this->files->delete($path);
        }

        [$exitCode, $output] = $this->command(['package:discover'], self::COMMAND_SECONDS);

        throw_if($exitCode !== 0, UpdateEverythingFailedException::class, 'does_not_start', $output);
    }

    /** The site is open and updated. Nothing here can undo that, so a failure is only noted. */
    private function tidyUp(UpdateEverythingRunData $run): void
    {
        [$exitCode] = $this->command(['capell:runtime-refresh', '--no-interaction'], self::COMMAND_SECONDS);

        if ($exitCode !== 0) {
            $run->notes[] = 'refresh';
            $this->store->write($run);
        }

        // The list of waiting updates is from before the update.
        $this->command(['capell:marketplace:heartbeat'], self::COMMAND_SECONDS);
        $this->files->deleteDirectory($this->snapshotDirectory($run));
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     * @return array{0: int, 1: string}
     */
    private function command(array $arguments, int $timeoutSeconds, array $environment = []): array
    {
        $lines = [];

        try {
            $exitCode = $this->artisan->run($arguments, static function (string $line) use (&$lines): void {
                $lines[] = $line;
            }, $timeoutSeconds, $environment);
        } catch (Throwable $throwable) {
            $lines[] = $throwable->getMessage();
            $exitCode = 1;
        }

        return [$exitCode, implode("\n", $lines)];
    }

    private function composerWords(MarketplaceComposerResultData $result): string
    {
        return trim($result->errorOutput) !== '' ? $result->errorOutput : $result->output;
    }

    private function end(
        UpdateEverythingRunData $run,
        UpdateEverythingStatus $status,
        ?string $reason = null,
        ?string $detail = null,
        ?string $command = null,
    ): void {
        $run->status = $status;
        $run->reason = $reason;
        $run->detail = $this->readable($detail);
        $run->command = $command;

        $this->store->write($run);

        // For whoever looks after the server. The page can be out of reach for them while the site is closed.
        if ($status === UpdateEverythingStatus::Closed) {
            Log::error('Update everything: the site stays closed until somebody acts.', [
                'run' => $run->id,
                'reason' => $reason,
                'command' => $command,
            ]);
        }
    }

    private function readable(?string $detail): ?string
    {
        if ($detail === null || trim($detail) === '') {
            return null;
        }

        $redacted = RedactMarketplaceDiagnosticContextAction::run(['output' => $detail])['output'] ?? '';
        $plain = preg_replace('/\e\[[\d;]*m/', '', is_string($redacted) ? $redacted : '') ?? '';

        // The reason stands at the end of what a command prints.
        return Str::length($plain) > self::DETAIL_LENGTH ? '… ' . Str::substr(trim($plain), -self::DETAIL_LENGTH) : trim($plain);
    }

    private function snapshotDirectory(UpdateEverythingRunData $run): string
    {
        return $this->store->directory('before-' . $run->id);
    }

    private function snapshot(UpdateEverythingRunData $run): ?ComposerStateSnapshot
    {
        return ComposerStateSnapshot::loadFrom($this->files, $this->snapshotDirectory($run));
    }

    /**
     * PHP reads a class when it is first used. After Composer has run, that would be the new release's file inside the
     * old release's process, or no file at all, so what may still be used is read now.
     */
    private function loadWhatIsNeededLater(): void
    {
        $this->pages->ask('loaded');

        foreach ([
            RestoreComposerStateAction::class,
            RunCapellUpgradeAction::class,
            DatabaseUpgradeLock::class,
            UpgradeProcessProof::class,
            MachineIdentity::class,
            UpgradeLockHolder::class,
            UpgradeLockState::class,
            SessionActivityStatements::class,
            DatabasePlatformRegistry::class,
            DatabaseFamily::class,
            UpgradeCommand::class,
            CacheEnum::class,
            SnapshotComposerStateAction::class,
            RedactMarketplaceDiagnosticContextAction::class,
            UpdateEverythingFailedException::class,
            UpgradeRun::class,
            UpgradeRunEvent::class,
            UpgradeStage::class,
            Sleep::class,
            Str::class,
            ComposerProcessEnvironment::class,
            ArtisanProcessEnvironment::class,
            JsonCodec::class,
            Log::class,
            MarketplaceComposerAuthWorkspace::class,
            MarketplaceComposerEnvironment::class,
            ProcessTimedOutException::class,
            ProcessFailedException::class,
        ] as $class) {
            class_exists($class) || enum_exists($class);
        }

        resolve(MarketplaceComposerScriptRunner::class);

        // Reads the classes that a query needs.
        UpgradeRun::query()->latest('id')->first()?->events()->first();
    }
}
