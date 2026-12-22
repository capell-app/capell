<?php

declare(strict_types=1);

namespace Capell\Admin\Support;

use Closure;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteAction;
use Livewire\Component;
use Livewire\Finder\Finder;
use PhpToken;
use ReflectionClass;
use ReflectionFunction;
use RuntimeException;

/**
 * The component a `Volt::route()` page shows. Volt registers a closure of its own for every page, so the
 * closure says nothing about whose page it is; the component it was given does.
 *
 * Volt is the application's own choice, so it is named by string and never required.
 */
final class VoltRouteComponent
{
    /** The route action attribute holding the component's name, because a cached closure is never read. */
    public const string ACTION = 'capell_volt_component';

    private const string MANAGER = 'Livewire\\Volt\\VoltManager';

    private const string DIRECTORIES = 'Livewire\\Volt\\MountedDirectories';

    private const string RESOLVER = 'Livewire\\Volt\\ComponentResolver';

    private const string FUNCTIONAL = 'Livewire\\Volt\\Contracts\\FunctionalComponent';

    /** @var array<string, array{modified: int|false, class: class-string}> Classes declared by this process, by source file. */
    private static array $declared = [];

    /** Keep the name beside the closure, so it is still known once the route is cached. */
    public static function record(Route $route): void
    {
        if (RouteAction::containsSerializedClosure($route->getAction())) {
            return;
        }

        $name = self::nameOf($route);
        if ($name !== null) {
            $route->action[self::ACTION] = $name;
        } else {
            unset($route->action[self::ACTION]);
        }
    }

    /** The name given to `Volt::route()`, or null when the route is not one of Volt's. */
    public static function nameOf(Route $route): ?string
    {
        if (RouteAction::containsSerializedClosure($route->getAction())) {
            $name = $route->getAction(self::ACTION);

            return is_string($name) ? $name : null;
        }

        $uses = $route->getAction('uses');
        if (! $uses instanceof Closure) {
            return null;
        }

        $closure = new ReflectionFunction($uses);
        $scope = $closure->getClosureScopeClass();
        if ($scope?->getName() !== self::MANAGER || $scope->getFileName() !== $closure->getFileName()) {
            return null;
        }

        $name = $closure->getClosureUsedVariables()['componentName'] ?? null;

        return is_string($name) ? $name : null;
    }

    /**
     * The component's class, when it has one of its own, and the file that holds it. Livewire looks for a
     * class or a single-file component first and asks Volt last, so the same order is followed here.
     *
     * @return array{0: class-string|null, 1: string}
     *
     * @throws RuntimeException when the component cannot be found
     */
    public static function source(string $component): array
    {
        /** @var Finder $finder */
        $finder = resolve('livewire.finder');
        $name = (string) $finder->normalizeName($component);

        $path = LivewireRouteComponentClass::sourcePath($component);
        if ($path !== null) {
            /** @var class-string $class */
            $class = LivewireRouteComponentClass::of($component);

            return [$class, self::realPath($path)];
        }

        // The name `queue` also matches the Queue facade. Livewire passes over a class that is not a component.
        $class = $finder->resolveClassComponentClassName($name);
        $class = is_subclass_of((string) $class, Component::class) ? $class : null;
        if ($class === null || is_subclass_of($class, self::FUNCTIONAL)) {
            $path = self::mountedPath($name);
            if ($path !== null && ! self::declaresClass($path)) {
                // A functional component has no class of its own. Reading it here would run its code on every
                // request, before the visitor's session has started, so only its file is looked at.
                return [null, $path];
            }

            $class = $path === null ? LivewireRouteComponentClass::of($component) : self::declaredClass($name, $path);
        }

        throw_if($class === null || ! class_exists($class) || ($path === null && is_subclass_of($class, self::FUNCTIONAL)), RuntimeException::class, sprintf('The component [%s] could not be found.', $component));

        if ($path !== null && is_subclass_of($class, self::FUNCTIONAL)) {
            return [null, $path];
        }

        $file = new ReflectionClass($class)->getFileName();
        throw_if($file === false, RuntimeException::class, sprintf('The component [%s] has no source file.', $component));

        return [$class, self::realPath($file)];
    }

    /** The view Volt shows for the name: the first match in the folders the application mounted. */
    private static function mountedPath(string $name): ?string
    {
        if (! app()->bound(self::DIRECTORIES)) {
            return null;
        }

        foreach (resolve(self::DIRECTORIES)->paths() as $directory) {
            $path = $directory->path . '/' . str_replace('.', '/', $name) . '.blade.php';
            if (is_file($path)) {
                return self::realPath($path);
            }
        }

        return null;
    }

    /** Only a view with a `new class` declares a component class of its own; any other is functional. */
    private static function declaresClass(string $path): bool
    {
        $attribute = 0;
        $new = false;
        foreach (PhpToken::tokenize((string) file_get_contents($path)) as $token) {
            if ($token->isIgnorable()) {
                continue;
            }

            if ($token->is(T_NEW)) {
                $new = true;
                $attribute = 0;
            } elseif ($new && ($token->is(T_ATTRIBUTE) || ($attribute > 0 && $token->is('[')))) {
                $attribute++;
            } elseif ($attribute > 0) {
                $attribute -= (int) $token->is(']');
            } elseif ($new && $token->is(T_CLASS)) {
                return true;
            } else {
                $new = $new && $token->is(T_READONLY);
            }
        }

        return false;
    }

    /** Volt declares another anonymous class each time it reads the file, which PHP never frees, so ask once. */
    private static function declaredClass(string $name, string $path): ?string
    {
        clearstatcache(true, $path);
        $modified = filemtime($path);
        $known = self::$declared[$path] ?? null;
        if ($known !== null && $known['modified'] === $modified) {
            return $known['class'];
        }

        $paths = array_map(static fn (object $directory): string => $directory->path, resolve(self::DIRECTORIES)->paths());
        $class = resolve(self::RESOLVER)->resolve($name, $paths);
        if (! is_string($class) || ! class_exists($class)) {
            return null;
        }

        self::$declared[$path] = ['modified' => $modified, 'class' => $class];

        return $class;
    }

    private static function realPath(string $path): string
    {
        return realpath($path) ?: $path;
    }
}
