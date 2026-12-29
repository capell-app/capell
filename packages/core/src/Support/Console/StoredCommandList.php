<?php

declare(strict_types=1);

namespace Capell\Core\Support\Console;

use Closure;
use Composer\Autoload\ClassLoader;
use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Command\LazyCommand;
use Throwable;

/**
 * The names of the commands that service providers register, written with the package cache. Laravel loads the class of
 * every command to learn its name, whichever command runs. With the list a class is loaded when its command is used.
 *
 * An entry counts only while the file of its class is the one it was read from. A command that is new, changed or not
 * on the list is loaded as Laravel does it.
 *
 * @internal
 *
 * @phpstan-type Entry array{file: string, names: list<string>, description: string, hidden: bool, mapped: bool}
 */
final class StoredCommandList
{
    public const string FILE = 'capell-commands.php';

    /** @var array<string, Entry>|null */
    private ?array $entries = null;

    public function __construct(
        private readonly Application $app,
        private readonly Filesystem $files,
    ) {}

    /** Called as the console starts, before it asks the providers for their commands. */
    public function apply(): void
    {
        if ($this->entries() === []) {
            return;
        }

        $property = new ReflectionProperty(Artisan::class, 'bootstrappers');
        /** @var array<array-key, Closure> $bootstrappers */
        $bootstrappers = $property->getValue();

        foreach ($bootstrappers as $key => $bootstrapper) {
            if (new ReflectionFunction($bootstrapper)->getClosureScopeClass()?->getName() !== ServiceProvider::class) {
                continue;
            }

            $commands = $this->commandsOf($bootstrapper);
            if ($commands !== null) {
                $bootstrappers[$key] = function (Artisan $artisan) use ($commands): void {
                    $this->add($artisan, $commands);
                };
            }
        }

        $property->setValue(null, $bootstrappers);
    }

    /** Writes the list for the commands this process knows of. Those it does not know keep their entry while it is true. */
    public function store(): void
    {
        $known = [];
        /** @var array<array-key, Closure> $bootstrappers */
        $bootstrappers = new ReflectionProperty(Artisan::class, 'bootstrappers')->getValue();
        foreach ($bootstrappers as $bootstrapper) {
            foreach ($this->commandsOf($bootstrapper) ?? [] as $command) {
                if (is_string($command)) {
                    $known[$command] = true;
                }
            }
        }

        // Another process may have written it since this one started, as Composer's scripts do during an update.
        $this->entries = null;

        $entries = [];
        foreach (array_keys($known + $this->entries()) as $command) {
            $entry = $this->entry($command) ?? (isset($known[$command]) ? $this->read($command) : null);
            if ($entry !== null) {
                $entries[$command] = $entry;
            }
        }

        ksort($entries);
        $this->files->replace($this->path(), '<?php return ' . var_export($entries, true) . ';' . PHP_EOL);
        $this->entries = $entries;
    }

    public function path(): string
    {
        return $this->app->bootstrapPath('cache/' . self::FILE);
    }

    /**
     * What a provider gave to ServiceProvider::commands(), which Laravel keeps in a closure.
     *
     * @return array<array-key, mixed>|null
     */
    private function commandsOf(Closure $bootstrapper): ?array
    {
        $function = new ReflectionFunction($bootstrapper);
        $commands = in_array($function->getClosureScopeClass()?->getName(), [ServiceProvider::class, self::class], true)
            ? $function->getStaticVariables()['commands'] ?? null
            : null;

        return is_array($commands) ? $commands : null;
    }

    /** @param array<array-key, mixed> $commands */
    private function add(Artisan $artisan, array $commands): void
    {
        foreach ($commands as $command) {
            $entry = is_string($command) ? $this->entry($command) : null;

            if ($entry === null) {
                $artisan->resolve($command);
            } elseif ($entry['mapped']) {
                // As Laravel does for a class that carries its name, so an application's own command still replaces it.
                (function () use ($entry, $command): void {
                    foreach ($entry['names'] as $name) {
                        $this->commandMap[$name] = $command;
                    }
                })->call($artisan);
            } else {
                $artisan->addCommand($this->waiting($artisan, $command, $entry));
            }
        }
    }

    /** @param Entry $entry */
    private function waiting(Artisan $artisan, string $command, array $entry): LazyCommand
    {
        return new LazyCommand(
            $entry['names'][0],
            array_slice($entry['names'], 1),
            $entry['description'],
            $entry['hidden'],
            static function () use ($artisan, $command): SymfonyCommand {
                $made = $artisan->getLaravel()->make($command);
                if ($made instanceof Command) {
                    $made->setLaravel($artisan->getLaravel());
                }

                return $made;
            },
        );
    }

    /** @return Entry|null */
    private function entry(string $command): ?array
    {
        $entry = $this->entries()[$command] ?? null;

        return $entry !== null && $entry['file'] === $this->fileOf($command) ? $entry : null;
    }

    /** @return array<string, Entry> */
    private function entries(): array
    {
        if ($this->entries !== null) {
            return $this->entries;
        }

        try {
            $entries = is_file($this->path()) ? require $this->path() : [];
        } catch (Throwable) {
            // Without the list every command is still there; its class is loaded as before.
            $entries = [];
        }

        return $this->entries = is_array($entries) ? $entries : [];
    }

    /**
     * Name, aliases and description as the class writes them down. A command that works any of them out when it is made
     * stays off the list, because the answer may be another one next time.
     *
     * @return Entry|null
     */
    private function read(string $command): ?array
    {
        $file = $this->fileOf($command);
        $loaded = class_exists($command, false);
        if ($file === null || ! is_subclass_of($command, SymfonyCommand::class)) {
            return null;
        }

        $class = new ReflectionClass($command);
        if ($loaded && $this->writtenSinceStart((string) $class->getFileName())) {
            return null;
        }

        $named = $class->getAttributes(AsCommand::class);
        if ($named !== []) {
            $names = explode('|', $named[0]->newInstance()->name);

            return $this->writesDown($class, $names) ? [
                'file' => $file,
                'names' => $names,
                'description' => '',
                'hidden' => false,
                'mapped' => true,
            ] : null;
        }

        if (new ReflectionMethod($command, 'isEnabled')->getDeclaringClass()->getName() !== SymfonyCommand::class) {
            return null;
        }

        try {
            $made = $this->app->make($command);
        } catch (Throwable) {
            return null;
        }

        $written = $class->getDefaultProperties();
        $signature = $written['signature'] ?? $written['name'] ?? null;
        if (! $made instanceof Command
            || ! is_string($signature)
            || preg_match('/^\s*([^\s{|]+)/', $signature, $found) !== 1
            || $found[1] !== $made->getName()
            || $made->getDescription() !== (string) ($written['description'] ?? '')
            || $made->isHidden() !== (bool) ($written['hidden'] ?? false)
            || $made->getAliases() !== ($written['aliases'] ?? [])
            || ! $this->writesDown($class, [$found[1], ...$made->getAliases()])) {
            return null;
        }

        return [
            'file' => $file,
            'names' => [$found[1], ...array_values($made->getAliases())],
            'description' => $made->getDescription(),
            'hidden' => $made->isHidden(),
            'mapped' => false,
        ];
    }

    /** A worker that updates a package may still hold the class of the version before, under the file of the new one. */
    private function writtenSinceStart(string $file): bool
    {
        clearstatcache(true, $file);
        $start = min((int) (defined('LARAVEL_START') ? LARAVEL_START : PHP_INT_MAX), (int) ($_SERVER['REQUEST_TIME'] ?? PHP_INT_MAX));

        return ! is_file($file) || filectime($file) >= $start;
    }

    /**
     * Whether the names stand in the file of the class. One that comes from a parent or a constant can change while that
     * file stays the same.
     *
     * @param  ReflectionClass<object>  $class
     * @param  array<array-key, string>  $names
     */
    private function writesDown(ReflectionClass $class, array $names): bool
    {
        $code = $this->files->get((string) $class->getFileName());

        return array_all($names, static fn (string $name): bool => $name === ''
            || preg_match('/(?<![\w:.-])' . preg_quote($name, '/') . '(?![\w:.-])/', $code) === 1);
    }

    /** Names one version of the file that holds the class, without loading it. */
    private function fileOf(string $class): ?string
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $file = $loader->findFile($class);
            if (is_string($file) && is_file($file)) {
                return filemtime($file) . '-' . filesize($file);
            }
        }

        return null;
    }
}
