<?php

declare(strict_types=1);

namespace Capell\Core\Support\ProblemReports;

use Composer\InstalledVersions;
use ReflectionClass;

/**
 * Which code may be named in a public report: published packages everybody can read. A class, file or package
 * of the application itself can carry a customer's or a project's name, so it is only counted or left out.
 */
final class PublicCode
{
    private const string NAMESPACES = 'Capell|Illuminate|Laravel|Livewire|Filament|Symfony|Spatie|BezhanSalleh|Composer|Doctrine|Carbon|Monolog|Psr|GuzzleHttp|League';

    private const string VENDORS = 'capell-app|laravel|livewire|filament|symfony|spatie|bezhansalleh|composer|doctrine|nesbot|monolog|psr|guzzlehttp|league';

    public static function isClass(string $class): bool
    {
        $class = ltrim($class, '\\');

        // PHP's own errors, such as TypeError, have no namespace and say nothing about the site.
        return preg_match('~^(?:' . self::NAMESPACES . ')(?:\\\\\w+)+$~', $class) === 1
            || (preg_match('~^\w+$~', $class) === 1 && class_exists($class, false) && new ReflectionClass($class)->isInternal());
    }

    /** "laravel/framework/src/Foo.php:12" for a file of a published package, null for any other file. */
    public static function location(string $path, int|string $line): ?string
    {
        $path = str_replace('\\', '/', $path);

        return preg_match('~/vendor/((?:' . self::VENDORS . ')/[a-z0-9._-]+/(?:[\w-]+/)*[\w.-]+\.php)$~', $path, $match) === 1
            ? $match[1] . ':' . (int) $line
            : null;
    }

    /** A package of Capell, or one of the makers above that is installed here. */
    public static function isPackage(string $name): bool
    {
        return preg_match('~^(?:' . self::VENDORS . ')/[a-z0-9]+(?:[._-][a-z0-9]+)*$~', $name) === 1
            && (str_starts_with($name, 'capell-app/') || InstalledVersions::isInstalled($name));
    }

    /** The version of a release, or null: a development version is named after a branch, which can be called anything. */
    public static function version(?string $version): ?string
    {
        return $version !== null && preg_match('~^v?\d+(?:\.\w+)*(?:-(?:alpha|beta|rc)[.\d]*)?$~i', $version) === 1 ? $version : null;
    }

    /** Where capell-app/capell is installed it brings Core along, and only the whole has a version. */
    public static function capellVersion(): ?string
    {
        foreach (['capell-app/capell', 'capell-app/core'] as $package) {
            $version = InstalledVersions::isInstalled($package) ? self::version(InstalledVersions::getPrettyVersion($package)) : null;

            if ($version !== null) {
                return $version;
            }
        }

        return null;
    }

    public static function namespacePattern(): string
    {
        return '\\\\?(?:' . self::NAMESPACES . ')(?:\\\\\w+)+';
    }
}
