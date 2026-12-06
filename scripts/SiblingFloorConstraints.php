<?php

declare(strict_types=1);

use Composer\Semver\Comparator;
use Composer\Semver\VersionParser;

/**
 * Checks that each foundation package's Composer floor on a sibling admits only
 * sibling releases that contain the sibling classes it uses.
 *
 * The foundation packages are published as separate Composer packages. A site
 * that upgrades one of them (for example by requiring capell-app/marketplace)
 * keeps its locked siblings whenever the floor allows it. A floor below the
 * release that added a class the package uses lets Composer pair the two, and
 * the site then fails at boot with "Class not found".
 *
 * For every `capell-app/<sibling>` requirement of a package under packages/,
 * the check reads the sibling classes the package names in `use` statements
 * and fully qualified references, finds the sibling's first release tag at or
 * above the floor (`<sibling>/v<version>`) and reports each class file that
 * release does not contain. A class removed again or never published yet (no
 * file in the sibling at HEAD) is ignored: the stable-API checks own removals.
 */
final class SiblingFloorConstraints
{
    /**
     * @param  Closure(): list<string>  $listTags  Every release tag, e.g. `admin/v1.0.87`.
     * @param  Closure(string, string): bool  $fileExistsAtTag  Whether the repository path exists at the tag.
     * @return list<string>
     */
    public static function failures(string $root, Closure $listTags, Closure $fileExistsAtTag): array
    {
        $packages = self::packages($root);
        $tags = self::tagsBySibling($listTags());
        $parser = new VersionParser;
        $failures = [];

        foreach ($packages as $directory => $package) {
            foreach ($package['require'] as $name => $constraint) {
                $sibling = self::siblingDirectory($packages, $name);
                if ($sibling === null) {
                    continue;
                }

                if ($sibling === $directory) {
                    continue;
                }

                if (! isset($tags[$sibling])) {
                    continue;
                }

                $floor = self::floor($parser, $constraint);
                $floorTag = self::firstTagAtOrAbove($tags[$sibling], $floor);

                if ($floorTag === null) {
                    continue;
                }

                $missing = [];

                foreach (self::siblingClassPaths($root, $directory, $sibling, $packages[$sibling]['namespaces']) as $class => $path) {
                    if (! $fileExistsAtTag($floorTag['tag'], $path)) {
                        $missing[$class] = $path;
                    }
                }

                if ($missing === []) {
                    continue;
                }

                $needed = $floorTag['version'];

                foreach ($missing as $path) {
                    // A class no release contains yet arrives in the sibling's next release.
                    $first = self::firstTagContaining($tags[$sibling], $floor, $path, $fileExistsAtTag)
                        ?? self::nextPatch($tags[$sibling]);

                    if (Comparator::greaterThan($first, $needed)) {
                        $needed = $first;
                    }
                }

                ksort($missing);

                $failures[] = sprintf(
                    'packages/%s/composer.json: %s %s admits %s, which lacks %s. Raise the floor to ^%s.',
                    $directory,
                    $name,
                    $constraint,
                    $floorTag['tag'],
                    implode(', ', array_keys($missing)),
                    $needed,
                );
            }
        }

        return $failures;
    }

    /**
     * @return array<string, array{name: string, require: array<string, string>, namespaces: list<string>}>
     */
    private static function packages(string $root): array
    {
        $packages = [];

        foreach (glob($root . '/packages/*/composer.json') ?: [] as $manifest) {
            /** @var array{name?: string, require?: array<string, string>, autoload?: array{psr-4?: array<string, string>}} $json */
            $json = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
            $namespaces = [];

            foreach ($json['autoload']['psr-4'] ?? [] as $namespace => $path) {
                if (rtrim($path, '/') === 'src') {
                    $namespaces[] = $namespace;
                }
            }

            $packages[basename(dirname($manifest))] = [
                'name' => $json['name'] ?? '',
                'require' => $json['require'] ?? [],
                'namespaces' => $namespaces,
            ];
        }

        ksort($packages);

        return $packages;
    }

    /** @param array<string, array{name: string, require: array<string, string>, namespaces: list<string>}> $packages */
    private static function siblingDirectory(array $packages, string $name): ?string
    {
        foreach ($packages as $directory => $package) {
            if ($package['name'] === $name) {
                return $directory;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $tags
     * @return array<string, non-empty-list<array{tag: string, version: string}>>
     */
    private static function tagsBySibling(array $tags): array
    {
        $bySibling = [];

        foreach ($tags as $tag) {
            if (preg_match('#^([a-z0-9-]+)/v(\d+\.\d+\.\d+)$#', $tag, $matches) !== 1) {
                continue;
            }

            $bySibling[$matches[1]][] = ['tag' => $tag, 'version' => $matches[2]];
        }

        foreach ($bySibling as &$releases) {
            usort($releases, fn (array $a, array $b): int => version_compare($a['version'], $b['version']));
        }

        return $bySibling;
    }

    private static function floor(VersionParser $parser, string $constraint): string
    {
        $version = $parser->parseConstraints($constraint)->getLowerBound()->getVersion();

        return implode('.', array_slice(explode('.', $version), 0, 3));
    }

    /**
     * @param  list<array{tag: string, version: string}>  $releases
     * @return array{tag: string, version: string}|null
     */
    private static function firstTagAtOrAbove(array $releases, string $floor): ?array
    {
        foreach ($releases as $release) {
            if (Comparator::greaterThanOrEqualTo($release['version'], $floor)) {
                return $release;
            }
        }

        return null;
    }

    /**
     * @param  list<array{tag: string, version: string}>  $releases
     * @param  Closure(string, string): bool  $fileExistsAtTag
     */
    private static function firstTagContaining(array $releases, string $floor, string $path, Closure $fileExistsAtTag): ?string
    {
        foreach ($releases as $release) {
            if (Comparator::greaterThanOrEqualTo($release['version'], $floor) && $fileExistsAtTag($release['tag'], $path)) {
                return $release['version'];
            }
        }

        return null;
    }

    /** @param non-empty-list<array{tag: string, version: string}> $releases */
    private static function nextPatch(array $releases): string
    {
        [$major, $minor, $patch] = array_map(intval(...), explode('.', $releases[array_key_last($releases)]['version']));

        return sprintf('%d.%d.%d', $major, $minor, $patch + 1);
    }

    /**
     * Sibling classes the package names, mapped to their repository paths.
     *
     * @param  list<string>  $namespaces
     * @return array<string, string>
     */
    private static function siblingClassPaths(string $root, string $directory, string $sibling, array $namespaces): array
    {
        $classes = [];
        $source = $root . '/packages/' . $directory . '/src';

        if (! is_dir($source)) {
            return [];
        }

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo) {
                continue;
            }

            if ($file->getExtension() !== 'php') {
                continue;
            }

            $contents = (string) file_get_contents($file->getPathname());

            foreach ($namespaces as $namespace) {
                $pattern = '#(?<![\w\\\\])\\\\?' . preg_quote($namespace, '#') . '((?:\w+\\\\)*\w+)#';

                if (preg_match_all($pattern, $contents, $matches) === false) {
                    continue;
                }

                foreach ($matches[1] as $relative) {
                    $path = 'packages/' . $sibling . '/src/' . str_replace('\\', '/', $relative) . '.php';

                    // Only classes the sibling still ships; namespace prefixes and removed classes are skipped.
                    if (is_file($root . '/' . $path)) {
                        $classes[$namespace . $relative] = $path;
                    }
                }
            }
        }

        return $classes;
    }
}
