<?php

declare(strict_types=1);

namespace Capell\Marketplace\Tests\Support;

use Capell\Admin\Enums\CapellPermission;
use Capell\Core\Support\Composer\ComposerStateSnapshot;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Marketplace\Actions\EvaluateMarketplaceEnvironmentReadinessAction;
use Capell\Marketplace\Actions\RestoreComposerStateAction;
use Capell\Marketplace\Actions\SnapshotComposerStateAction;
use Capell\Marketplace\Contracts\MarketplaceComposerScriptRunner;
use Capell\Marketplace\Data\MarketplaceComposerResultData;
use Capell\Marketplace\Data\MarketplaceEnvironmentReadinessData;
use Capell\Marketplace\Data\MarketplaceReadinessCheckData;
use Capell\Marketplace\Data\UpdateEverythingRunData;
use Capell\Marketplace\Enums\MarketplaceInstallCapability;
use Capell\Marketplace\Enums\MarketplaceReadinessStatus;
use Capell\Marketplace\Enums\UpdateEverythingCopy;
use Capell\Marketplace\Enums\UpdateEverythingStatus;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingHost;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingStore;
use Closure;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use LogicException;
use Override;
use Spatie\Permission\Models\Permission;

/** A site that can update itself, with its files in a folder of its own. Each test takes one thing away. */
final class UpdateEverythingSite
{
    public const string LIST = "Loading composer repositories with package information\n"
        . "Lock file operations: 1 install, 2 updates, 0 removals\n"
        . "  - Upgrading acme/helper (1.0.0 => 1.1.0)\n"
        . "  - Upgrading capell-app/core (v1.0.99 => v1.0.100)\n"
        . "  - Locking acme/new (2.0.0)\n"
        . "Installing dependencies from lock file (including require-dev)\n"
        . "Package operations: 1 install, 2 updates, 0 removals\n"
        . "  - Upgrading capell-app/core (v1.0.99 => v1.0.100)\n";

    public ScriptedProcessFactory $processes;

    public int $homeStatus = 200;

    public int $adminStatus = 200;

    /** @var list<string> */
    public array $cookies = [];

    public int $restores = 0;

    /** How often the site's own scripts after Composer ran. */
    public int $scripts = 0;

    /** What putting the old versions back does. It works when this is null. */
    public ?Closure $restore = null;

    public readonly string $directory;

    public function __construct()
    {
        $this->directory = sys_get_temp_dir() . '/capell-update-' . bin2hex(random_bytes(8));
        $files = new Filesystem;

        foreach (['app', 'framework/cache', 'framework/views', 'bootstrap/cache', 'root/vendor/composer'] as $path) {
            $files->ensureDirectoryExists($this->directory . '/' . $path);
        }

        $files->put($this->directory . '/root/composer.json', '{"require":{"capell-app/core":"^1.0"}}');
        $files->put($this->directory . '/root/composer.lock', '{"packages":[]}');

        app()->useStoragePath($this->directory);
        app()->useBootstrapPath($this->directory . '/bootstrap');

        $this->processes = new ScriptedProcessFactory(['--dry-run' => [0, self::LIST]]);
        app()->instance(ProcessFactoryInterface::class, $this->processes);

        $this->readiness();
        $this->host();

        $this->replaceAction(
            SnapshotComposerStateAction::class,
            fn (): ComposerStateSnapshot => ComposerStateSnapshot::capture(new Filesystem, $this->directory . '/root'),
        );
        $this->replaceAction(RestoreComposerStateAction::class, function (mixed ...$arguments): bool {
            $this->restores++;

            return $this->restore instanceof Closure ? ($this->restore)(...$arguments) : true;
        });

        app()->instance(MarketplaceComposerScriptRunner::class, new readonly class($this) implements MarketplaceComposerScriptRunner
        {
            public function __construct(private UpdateEverythingSite $site) {}

            #[Override]
            public function replayRootScript(string $event, int $timeoutSeconds): ?MarketplaceComposerResultData
            {
                $this->site->scripts++;

                return null;
            }
        });

        Sleep::fake();

        Http::fake(function ($request) {
            $this->cookies[] = implode('', $request->header('Cookie'));

            return Http::response('', str_contains((string) $request->url(), 'login') ? $this->adminStatus : $this->homeStatus);
        });
    }

    public function readiness(string $key = '', MarketplaceReadinessStatus $status = MarketplaceReadinessStatus::Pass): void
    {
        $checks = array_map(
            static fn (string $check): MarketplaceReadinessCheckData => new MarketplaceReadinessCheckData($check, $check === $key ? $status : MarketplaceReadinessStatus::Pass, $check),
            ['process_execution', 'php_binary', 'composer_binary', 'release_root_writable', 'queue_worker', 'shared_cache', 'timeout_chain', 'deploy_publisher'],
        );

        $this->replaceAction(
            EvaluateMarketplaceEnvironmentReadinessAction::class,
            static fn (): MarketplaceEnvironmentReadinessData => new MarketplaceEnvironmentReadinessData(MarketplaceInstallCapability::Automated, $checks),
        );
    }

    public function host(?int $disk = null, ?int $memory = null, bool $keepsOldCode = false): void
    {
        app()->instance(UpdateEverythingHost::class, new class($disk, $memory, $keepsOldCode) extends UpdateEverythingHost
        {
            public function __construct(private readonly ?int $disk, private readonly ?int $memory, private readonly bool $keepsOldCode) {}

            #[Override]
            public function freeDiskBytes(): ?int
            {
                return $this->disk;
            }

            #[Override]
            public function keepsOldCode(): bool
            {
                return $this->keepsOldCode;
            }

            #[Override]
            public function availableMemoryBytes(): ?int
            {
                return $this->memory;
            }
        });
    }

    /** An account that may run upgrades, signed in. */
    public function signInOwner(): mixed
    {
        Permission::findOrCreate(CapellPermission::RunUpgrades->name(), 'web');
        test()->actingAsAdmin();
        test()->authenticatedUser()->givePermissionTo(CapellPermission::RunUpgrades->name());

        return test()->authenticatedUser();
    }

    public function store(): UpdateEverythingStore
    {
        return resolve(UpdateEverythingStore::class);
    }

    public function run(): UpdateEverythingRunData
    {
        return $this->store()->read() ?? throw new LogicException('No run is stored.');
    }

    /** @param  array<string, mixed>  $values */
    public function stored(UpdateEverythingStatus $status, array $values = []): UpdateEverythingRunData
    {
        $run = new UpdateEverythingRunData(...[
            'id' => 'the-run',
            'status' => $status,
            'userId' => auth()->id() ?? 0,
            'copy' => UpdateEverythingCopy::Person,
            'secret' => 'the-secret',
            'pages' => ['home' => ['url' => 'http://localhost', 'status' => 200], 'admin' => ['url' => 'http://localhost/admin/login', 'status' => 200]],
            ...$values,
        ]);
        $this->store()->write($run);

        return $run;
    }

    public function remove(): void
    {
        new Filesystem()->deleteDirectory($this->directory);
    }

    /** @param  class-string  $action */
    private function replaceAction(string $action, Closure $answer): void
    {
        app()->instance($action, new readonly class($answer)
        {
            public function __construct(private Closure $answer) {}

            public function handle(mixed ...$arguments): mixed
            {
                return ($this->answer)(...$arguments);
            }
        });
    }
}
