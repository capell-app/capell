<?php

declare(strict_types=1);

use Capell\Core\Support\Console\StoredCommandList;
use Composer\Autoload\ClassLoader;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Sleep;
use Symfony\Component\Console\Exception\CommandNotFoundException;

/** Writes a command class of its own name that Composer can find, as in a package. */
function storedCommand(object $test, string $body, string $attribute = ''): string
{
    $class = 'StoredCommand' . bin2hex(random_bytes(6));
    $file = $test->folder . '/' . $class . '.php';
    File::put($file, sprintf("<?php\n%s\nclass %s extends Illuminate\\Console\\Command\n{\n%s\n    public function handle(): int { \$this->line('ran ' . static::class . ' ' . json_encode(\$this->options()['size'] ?? null)); return 0; }\n}\n", $attribute, $class, $body));
    $test->loader->addClassMap([$class => $file]);

    return $class;
}

/** The console of a process that starts now, with the commands a provider registers. */
function startedConsole(array ...$registered): Artisan
{
    Artisan::forgetBootstrappers();
    app()->forgetInstance(StoredCommandList::class);
    foreach ($registered as $commands) {
        (new class(app()) extends ServiceProvider {})->commands($commands);
    }

    $console = new Artisan(app(), resolve(Dispatcher::class), 'test');
    $console->setContainerCommandLoader();

    return $console;
}

beforeEach(function (): void {
    $this->bootstrappers = new ReflectionProperty(Artisan::class, 'bootstrappers')->getValue();
    $this->bootstrapPath = app()->bootstrapPath();
    $this->folder = storage_path('framework/testing/stored-commands-' . bin2hex(random_bytes(6)));
    File::ensureDirectoryExists($this->folder . '/cache');
    app()->useBootstrapPath($this->folder);
    $this->loader = array_values(ClassLoader::getRegisteredLoaders())[0];
});

afterEach(function (): void {
    new ReflectionProperty(Artisan::class, 'bootstrappers')->setValue(null, $this->bootstrappers);
    app()->useBootstrapPath($this->bootstrapPath);
    app()->forgetInstance(StoredCommandList::class);
    File::deleteDirectory($this->folder);
});

/** Stores the list in a process of its own, so that this one has not loaded the classes. */
function storeCommandList(object $test, string ...$classes): void
{
    $script = $test->folder . '/store.php';
    $map = var_export(array_combine($classes, array_map(static fn (string $class): string => $test->folder . '/' . $class . '.php', $classes)), true);
    File::put($script, '<?php $loader = require ' . var_export(dirname(__DIR__, 5) . '/vendor/autoload.php', true) . '; $loader->addClassMap(' . $map . ');
        $app = new Illuminate\Foundation\Application(' . var_export($test->folder, true) . '); $app->useBootstrapPath(' . var_export($test->folder, true) . ');
        (new class($app) extends Illuminate\Support\ServiceProvider {})->commands(' . var_export($classes, true) . ');
        (new Capell\Core\Support\Console\StoredCommandList($app, new Illuminate\Filesystem\Filesystem))->store();');
    exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=-1 ' . escapeshellarg($script) . ' 2>&1', $output, $status);

    expect($status)->toBe(0, implode("\n", $output));
}

// Bug caught: every command loaded the class of every other one, which took a site with many packages near PHP's limit.
it('loads a command when it is used and not when another one runs', function (): void {
    $used = storedCommand($this, "protected \$signature = 'stored:used {--size=}'; protected \$description = 'Used'; protected \$aliases = ['stored:other-name'];");
    $idle = storedCommand($this, "protected \$signature = 'stored:idle';");
    $named = storedCommand($this, '', "#[Symfony\\Component\\Console\\Attribute\\AsCommand(name: 'stored:named|stored:nickname')]");
    storeCommandList($this, $used, $idle, $named);

    $console = startedConsole([$used, $idle, $named]);

    expect($console->has('stored:idle'))->toBeTrue()
        ->and($console->call('stored:other-name', ['--size' => '3']))->toBe(0)
        ->and($console->output())->toContain('ran ' . $used . ' "3"')
        ->and(class_exists($idle, false))->toBeFalse()
        ->and(class_exists($named, false))->toBeFalse()
        ->and($console->call('stored:nickname'))->toBe(0)
        ->and($console->all()['stored:used']->getDescription())->toBe('Used');
});

it('follows a command whose file changed after the list was stored', function (): void {
    $class = storedCommand($this, "protected \$signature = 'stored:before';");
    storeCommandList($this, $class);
    File::replaceInFile('stored:before', 'stored:after-a-change', $this->folder . '/' . $class . '.php');

    $console = startedConsole([$class]);

    expect($console->has('stored:after-a-change'))->toBeTrue()
        ->and($console->has('stored:before'))->toBeFalse();
});

// Bug caught: a worker that had used a command stored its old name for the new class, and building the cache again kept it.
it('does not store the old name of a command whose package this process has just updated', function (): void {
    $class = storedCommand($this, "protected \$signature = 'stored:old-name';");
    storeCommandList($this, $class);
    startedConsole([$class])->call('stored:old-name');

    Sleep::sleep(1);
    File::replaceInFile('stored:old-name', 'stored:new-name-after-update', $this->folder . '/' . $class . '.php');
    clearstatcache();
    resolve(StoredCommandList::class)->store();

    expect(File::getRequire($this->folder . '/cache/' . StoredCommandList::FILE))->not->toHaveKey($class);

    storeCommandList($this, $class);
    expect(File::get($this->folder . '/cache/' . StoredCommandList::FILE))->toContain('stored:new-name-after-update')->not->toContain('stored:old-name');
});

it('asks a command itself for a name that its own file does not hold', function (): void {
    $parent = storedCommand($this, "protected \$signature = 'stored:from-parent';");
    $file = $this->folder . '/' . $parent . 'Child.php';
    File::put($file, sprintf('<?php class %1$sChild extends %1$s {}', $parent));
    $this->loader->addClassMap([$parent . 'Child' => $file]);
    storeCommandList($this, $parent, $parent . 'Child');

    expect(File::getRequire($this->folder . '/cache/' . StoredCommandList::FILE))->toHaveKey($parent)->not->toHaveKey($parent . 'Child');
});

it('asks a command itself what it works out when it is made', function (): void {
    $described = storedCommand($this, "protected \$signature = 'stored:described'; public function getDescription(): string { return 'Told at ' . (getenv('STORED_COMMAND_TIME') ?: 'the start'); }");
    $disabled = storedCommand($this, "protected \$signature = 'stored:disabled'; public function isEnabled(): bool { return false; }");
    storeCommandList($this, $described, $disabled);
    putenv('STORED_COMMAND_TIME=noon');

    try {
        $console = startedConsole([$described, $disabled]);

        expect($console->all()['stored:described']->getDescription())->toBe('Told at noon')
            ->and($console->has('stored:disabled'))->toBeFalse();
    } finally {
        putenv('STORED_COMMAND_TIME');
    }
});

it('has every command when the stored list cannot be read', function (string $content): void {
    $class = storedCommand($this, "protected \$signature = 'stored:unreadable';");
    File::put($this->folder . '/cache/' . StoredCommandList::FILE, $content);

    expect(startedConsole([$class])->has('stored:unreadable'))->toBeTrue();
})->with(['cut off' => ["<?php return array('a' =>"], 'something else' => ['<?php return 1;'], 'empty' => ['']]);

it('keeps the command of the application where it has the name of one from a library', function (bool $applicationNamesIt): void {
    $attribute = "#[Symfony\\Component\\Console\\Attribute\\AsCommand(name: 'stored:shared')]";
    $library = storedCommand($this, '', $attribute);
    $own = $applicationNamesIt ? storedCommand($this, '', $attribute) : storedCommand($this, "protected \$signature = 'stored:shared';");
    storeCommandList($this, $library);

    $console = startedConsole([$library], [$own]);
    $console->call('stored:shared');

    expect($console->output())->toContain('ran ' . $own);
})->with(['by attribute' => [true], 'by signature' => [false]]);

it('does not find a command whose package is gone', function (): void {
    $class = storedCommand($this, "protected \$signature = 'stored:gone';");
    storeCommandList($this, $class);

    startedConsole()->find('stored:gone');
})->throws(CommandNotFoundException::class);
