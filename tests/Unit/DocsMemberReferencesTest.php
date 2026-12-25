<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Facade;

/**
 * The classes of this monorepo. scripts/check-docs-class-references.php checks that the guides name real ones.
 *
 * @return array<string, list<string>> short name => full names
 */
function docsMemberClasses(string $root): array
{
    $classes = [];

    foreach (glob($root . '/packages/*/composer.json') ?: [] as $composerFile) {
        $composer = json_decode((string) file_get_contents($composerFile), true, flags: JSON_THROW_ON_ERROR);

        foreach ($composer['autoload']['psr-4'] as $namespace => $path) {
            $source = dirname($composerFile) . '/' . trim((string) $path, '/');

            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                    $classes[$file->getBasename('.php')][] = $namespace . str_replace('/', '\\', substr($file->getPathname(), strlen($source) + 1, -4));
                }
            }
        }
    }

    return $classes;
}

/** @param  ReflectionClass<object>  $class */
function docsMemberExists(ReflectionClass $class, string $member): bool
{
    if ($member === 'class' || $class->hasMethod($member) || $class->hasConstant($member) || $class->hasProperty($member)) {
        return true;
    }

    if ($class->isSubclassOf(Facade::class)) {
        $behind = $class->getMethod('getFacadeAccessor')->invoke(null);

        return is_string($behind) && (class_exists($behind) || interface_exists($behind)) && docsMemberExists(new ReflectionClass($behind), $member);
    }

    if ($class->isSubclassOf(Model::class)) {
        if ($class->hasMethod('scope' . ucfirst($member))) {
            return true;
        }

        if (method_exists(EloquentBuilder::class, $member)) {
            return true;
        }

        if (method_exists(QueryBuilder::class, $member)) {
            return true;
        }

        return preg_match('/@property(?:-read|-write)? .*\$' . $member . '\b/', (string) $class->getDocComment()) === 1;
    }

    return $class->hasMethod('hasMacro') && $class->getMethod('hasMacro')->invoke(null, $member) === true;
}

/** "the removed X::y()", "X::y() and X::z() were removed" and "X::y(), which was removed" name what is gone on purpose. */
function docsSaysRemoved(string $before, string $after): bool
{
    return preg_match('/\bremoved `\\\\?$/', $before) === 1
        || preg_match('/^[^`]*`(?:(?:,| and| or|, and|, or) `[^`]*`)*(?:, which)? (?:was|were|has been|have been) removed\b/', $after) === 1;
}

/**
 * A short name is read as this monorepo's own class. Write another package's class of the same name out in full.
 *
 * @param  array<string, string>  $guides  path => contents
 * @return list<string> "path:line Class::member" for each member that does not exist
 */
function docsMissingMembers(array $guides): array
{
    static $classes = docsMemberClasses(dirname(__DIR__, 2));
    $missing = [];

    foreach ($guides as $path => $contents) {
        foreach (explode("\n", $contents) as $index => $line) {
            preg_match_all('/(?<![\w$\\\\])\\\\?((?:[A-Z]\w*\\\\)*[A-Z]\w*)::\$?([A-Za-z_]\w*+)(?!\*)/', $line, $references, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

            foreach ($references as [[$reference, $offset], [$name], [$member]]) {
                $candidates = array_filter(
                    $classes[basename(str_replace('\\', '/', $name))] ?? [],
                    static fn (string $class): bool => str_ends_with('\\' . $class, '\\' . $name) && (class_exists($class) || interface_exists($class) || trait_exists($class)),
                );

                if ($candidates === []) {
                    continue;
                }

                if (array_any($candidates, static fn (string $class): bool => docsMemberExists(new ReflectionClass($class), $member))) {
                    continue;
                }

                if (! docsSaysRemoved(substr($line, 0, $offset), substr($line, $offset + strlen($reference)))) {
                    $missing[] = sprintf('%s:%d %s', $path, $index + 1, $reference);
                }
            }
        }
    }

    return $missing;
}

it('finds no method, constant or case in the guides and AI skills that the code does not have', function (): void {
    $root = dirname(__DIR__, 2);
    $files = [
        $root . '/README.md',
        ...(glob($root . '/packages/*/README.md') ?: []),
        ...(glob($root . '/{docs,packages/*/docs}/{,*/,*/*/}*.md', GLOB_BRACE) ?: []),
        ...(glob($root . '/packages/*/resources/boost/{,*/,*/*/,*/*/*/}*.{md,php}', GLOB_BRACE) ?: []),
    ];
    $guides = [];

    foreach ($files as $file) {
        $guides[substr($file, strlen($root) + 1)] = (string) file_get_contents($file);
    }

    expect($guides)->toHaveKeys([
        'packages/core/README.md',
        'docs/getting-started/install.md',
        'packages/core/docs/extending-capell.md',
        'packages/core/resources/boost/guidelines/core.blade.php',
        'packages/core/resources/boost/skills/capell/references/testing.md',
    ]);

    // These two tell what changed, so they name what is gone.
    unset($guides['docs/operations/upgrading.md'], $guides['docs/performance/boot-optimization-candidates.md']);

    expect(docsMissingMembers($guides))->toBe([]);
});

it('names what a guide invents with its file and line', function (string $line, string $invented): void {
    expect(docsMissingMembers(['guide.md' => "# Guide\n" . $line]))->toBe(['guide.md:2 ' . $invented]);
})->with([
    'an enum case' => ['Use `RenderHookLocation::AssetTags`.', 'RenderHookLocation::AssetTags'],
    'a facade method' => ['CapellCore::thisDoesNotExist();', 'CapellCore::thisDoesNotExist'],
    'a model method' => ['Page::nonsense()', 'Page::nonsense'],
    'a method of a class in full' => [Page::class . '::nonsense()', Page::class . '::nonsense'],
    'a method that moved' => ['`CloudBootstrapCommand::forceAdminPasswordChange()`', 'CloudBootstrapCommand::forceAdminPasswordChange'],
    'a line about removing something else' => ['When the package is removed, call `RenderHookLocation::AssetTags`.', 'RenderHookLocation::AssetTags'],
    'the sentence before a removal' => ['Call `CapellCore::thisDoesNotExist()`. The old call was removed.', 'CapellCore::thisDoesNotExist'],
    'what replaces something removed' => ['`CapellCore::thisDoesNotExist()` replaces `CapellCore::registerWidget()`, which was removed.', 'CapellCore::thisDoesNotExist'],
]);

it('lets a guide name what exists, what another package owns and what is gone on purpose', function (string $line): void {
    expect(docsMissingMembers(['guide.md' => $line]))->toBe([]);
})->with([
    'a facade method' => ['CapellCore::subscriberManager()->subscribe(MySubscriber::class);'],
    'a query and a scope' => ['Page::query(); Page::where(); Blueprint::pageType();'],
    'attributes of a model' => ['`PageUrl::full_url` and `Layout::$containers`'],
    'a group of methods' => ['`TailwindAssetsRegistry::register*()`'],
    'a class of another package' => ['Acme\Shop\Models\Page::basket()'],
    'what was removed' => ['Never use the removed `CapellCore::registerWidget()`.'],
    'what a release removed' => ['`VendorAssetData::buildAsset()` and `VendorAssetData::npmDependency()` were removed.'],
]);

it('shows no test helper in the AI skills that only this monorepo has', function (): void {
    $skills = glob(dirname(__DIR__, 2) . '/packages/*/resources/boost/{,*/,*/*/,*/*/*/}*.{md,php}', GLOB_BRACE) ?: [];

    // pestphp/pest-plugin-livewire is a development package of this repository. Every install has Livewire::test().
    expect($skills)->not->toBeEmpty()
        ->and(array_filter($skills, static fn (string $skill): bool => str_contains((string) file_get_contents($skill), 'Pest\Livewire')))->toBe([]);
});
