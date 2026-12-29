<?php

declare(strict_types=1);

use Capell\Core\Actions\Assets\PlaceFinishedStylesAction;
use Capell\Core\Actions\Extensions\PutExtensionFilesInPlaceAction;
use Capell\Core\Contracts\AdminExtensionFiles;
use Capell\Core\Data\Health\HealthCheckResultData;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Enums\Health\HealthStatus;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Assets\FinishedStylesheetRegistry;
use Capell\Core\Support\Health\ExtensionFilesHealthCheck;
use Capell\Core\Support\Process\PhpMemoryLimit;
use Capell\Core\Support\Upgrade\PutExtensionFilesInPlaceUpgradeTask;
use Capell\Tests\Support\Fakes\FakeProcessFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;

beforeEach(function (): void {
    $this->publishes = [ServiceProvider::$publishes, ServiceProvider::$publishGroups];
    $this->paths = [public_path(), storage_path()];
    $this->folder = storage_path('framework/testing/extension-files-' . bin2hex(random_bytes(6)));
    File::ensureDirectoryExists($this->folder . '/public');
    app()->usePublicPath($this->folder . '/public');
    app()->useStoragePath($this->folder . '/storage');
    // The panel's own files have their test in Admin.
    app()->offsetUnset(AdminExtensionFiles::class);
});

afterEach(function (): void {
    [ServiceProvider::$publishes, ServiceProvider::$publishGroups] = $this->publishes;
    app()->usePublicPath($this->paths[0]);
    app()->useStoragePath($this->paths[1]);
    File::deleteDirectory($this->folder);
});

/**
 * An extension with one script, declared the way any Laravel package declares it.
 *
 * @return string where the script is served from
 */
function standInExtension(string $name, string $folder, string $tag = 'stand-in-assets', ?string $to = null): string
{
    $root = $folder . '/packages/' . basename($name);
    File::ensureDirectoryExists($root . '/resources/dist/js');
    File::put($root . '/resources/dist/js/page.js', 'version 2');
    CapellCore::registerPackage($name, path: $root);
    $to ??= public_path('vendor/' . basename($name));

    app()->register(new class(app(), $root . '/resources/dist', $to, $tag) extends ServiceProvider
    {
        public function __construct($app, private readonly string $from, private readonly string $to, private readonly string $tag)
        {
            parent::__construct($app);
        }

        public function boot(): void
        {
            $this->publishes([$this->from => $this->to], $this->tag);
        }
    }, force: true);

    return $to . '/js/page.js';
}

/** The work of the fresh process runs in this one. */
function freshProcessRunsHere(): FakeProcessFactory
{
    return FakeProcessFactory::bind()->push(onRun: static function (): void {
        Artisan::call('capell:extension-files');
    });
}

function extensionFilesHealth(): HealthCheckResultData
{
    return new ExtensionFilesHealthCheck(app())->run();
}

it('puts the public files of an extension in place when the command installs it', function (): void {
    // Bug caught: capell:extension-install reported success while /vendor/<extension>/... answered 404 on every page.
    $script = standInExtension('vendor/stand-in', $this->folder);
    $processes = freshProcessRunsHere();

    artisanCommand('capell:extension-install', ['extension' => 'vendor/stand-in'])->assertSuccessful();

    expect($script)->toBeFile()
        ->and(File::get($script))->toBe('version 2')
        ->and(array_slice($processes->commands()[0], 1))->toBe([...PhpMemoryLimit::arguments(), 'artisan', 'capell:extension-files', '--no-interaction']);
});

it('keeps the extension installed and names the command that mends it when the files cannot be put in place', function (): void {
    Exceptions::fake();
    standInExtension('vendor/stand-in', $this->folder);
    FakeProcessFactory::bind()->push(exitCode: 1, output: 'disk full');

    artisanCommand('capell:extension-install', ['extension' => 'vendor/stand-in'])
        ->expectsOutputToContain(PutExtensionFilesInPlaceAction::COMMAND)
        ->assertSuccessful();

    expect(CapellCore::isPackageInstalled('vendor/stand-in'))->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), 'disk full'));
});

it('replaces an older copy when Capell is upgraded', function (): void {
    $script = standInExtension('vendor/stand-in', $this->folder);
    CapellCore::markPackageInstalled('vendor/stand-in');
    File::ensureDirectoryExists(dirname($script));
    File::put($script, 'version 1');
    freshProcessRunsHere();

    expect(iterator_to_array(app()->tagged('capell.upgrade-tasks')))->toContainEqual(new PutExtensionFilesInPlaceUpgradeTask)
        ->and(new PutExtensionFilesInPlaceUpgradeTask()->run(new UpgradeContext([], [], [])))->toBeTrue()
        ->and(File::get($script))->toBe('version 2');
});

it('brings the finished styles of a new release to a site without extensions', function (): void {
    $source = $this->folder . '/frontend.css';
    $styles = new FinishedStylesheetRegistry;
    $styles->register('resources/css/capell/frontend.css', $source);

    app()->instance(FinishedStylesheetRegistry::class, $styles);
    File::put($source, '.page{color:red}');
    PlaceFinishedStylesAction::run();
    File::put($source, '.page{color:blue}');
    $processes = FakeProcessFactory::bind();

    expect(new PutExtensionFilesInPlaceUpgradeTask()->run(new UpgradeContext([], [], [])))->toBeTrue()
        ->and($processes->commands())->toBe([])
        ->and(File::get(public_path('build/manifest.json')))->toContain(substr(hash('xxh128', '.page{color:blue}'), 0, 8));
});

it('finishes the upgrade with a note when the files cannot be put in place', function (): void {
    Exceptions::fake();
    standInExtension('vendor/stand-in', $this->folder);
    CapellCore::markPackageInstalled('vendor/stand-in');
    FakeProcessFactory::bind()->push(exitCode: 1);
    $context = new UpgradeContext([], [], []);

    expect(new PutExtensionFilesInPlaceUpgradeTask()->run($context))->toBeTrue()
        ->and(implode(' ', $context->takeNotes()))->toContain(PutExtensionFilesInPlaceAction::COMMAND);
});

it("leaves alone what is not an active extension's own public file", function (): void {
    $off = standInExtension('vendor/off', $this->folder);
    $examples = standInExtension('vendor/examples', $this->folder, tag: 'examples-pictures');
    $owners = standInExtension('vendor/outside', $this->folder, to: public_path('images'));
    CapellCore::markPackageInstalled('vendor/examples');
    CapellCore::markPackageInstalled('vendor/outside');
    File::ensureDirectoryExists(dirname($owners));
    File::put($owners, "the owner's own");

    artisanCommand('capell:extension-files')->assertSuccessful();

    expect($off)->not->toBeFile()
        ->and($examples)->not->toBeFile()
        ->and(File::get($owners))->toBe("the owner's own")
        ->and(extensionFilesHealth()->status)->toBe(HealthStatus::Healthy);
});

it('puts the files of the other extensions in place when one cannot be written, and names that one', function (): void {
    $blocked = standInExtension('vendor/blocked', $this->folder);
    $script = standInExtension('vendor/stand-in', $this->folder);
    CapellCore::markPackageInstalled('vendor/blocked');
    CapellCore::markPackageInstalled('vendor/stand-in');
    File::ensureDirectoryExists(public_path('vendor'));
    File::put(dirname($blocked, 2), 'a file where the directory goes');

    artisanCommand('capell:extension-files')
        ->expectsOutputToContain('vendor/blocked')
        ->assertFailed();

    expect($script)->toBeFile()
        ->and(extensionFilesHealth()->summary)->toContain('vendor/blocked')->not->toContain('vendor/stand-in');
});

it('names the active extension whose files are missing or older than the package', function (): void {
    $script = standInExtension('vendor/stand-in', $this->folder);
    CapellCore::markPackageInstalled('vendor/stand-in');
    // A site from before this check has noted nothing yet, so the first look asks a fresh process.
    $processes = FakeProcessFactory::bind()->push(onRun: static function (): void {
        Artisan::call('capell:extension-files', ['--list' => true]);
    });

    $missing = extensionFilesHealth();

    expect($missing->status)->toBe(HealthStatus::Warning)
        ->and($missing->summary)->toContain('vendor/stand-in')
        ->and($missing->remediation)->toContain(PutExtensionFilesInPlaceAction::COMMAND)
        ->and($script)->not->toBeFile();

    Artisan::call('capell:extension-files');
    expect(extensionFilesHealth()->status)->toBe(HealthStatus::Healthy);

    File::put($script, 'version 1');
    expect(extensionFilesHealth()->summary)->toContain('vendor/stand-in')
        ->and($processes->commands())->toHaveCount(1);
});

it('says so when it cannot find out which files the extensions need', function (): void {
    standInExtension('vendor/stand-in', $this->folder);
    CapellCore::markPackageInstalled('vendor/stand-in');
    FakeProcessFactory::bind()->push(exitCode: 1);

    expect(extensionFilesHealth()->status)->toBe(HealthStatus::Warning)
        ->and(extensionFilesHealth()->summary)->toBe(__('capell-core::extensions.files.unknown'));
});
