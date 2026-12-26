<?php

declare(strict_types=1);

namespace Capell\Admin\Support\ProblemReports;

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

    public static function namespacePattern(): string
    {
        return '\\\\?(?:' . self::NAMESPACES . ')(?:\\\\\w+)+';
    }
}
