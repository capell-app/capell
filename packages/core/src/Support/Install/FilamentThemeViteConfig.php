<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

use Capell\Core\Support\Patching\JavascriptComments;

/**
 * The skeleton builds the admin panel's theme through its own Vite config into public/build/filament
 * (capell-skeleton #26). When it does, the panel must read that build directory and the application's
 * vite.config.js must not build the theme a second time.
 */
final class FilamentThemeViteConfig
{
    public const string CONFIG_PATH = 'vite.config.filament.js';

    public const string THEME_PATH = 'resources/css/filament/admin/theme.css';

    public static function buildsAdminTheme(): bool
    {
        return self::themeBuildDirectory() !== null;
    }

    /** The public build directory the dedicated config writes the theme to, or null when it does not build it. */
    public static function themeBuildDirectory(): ?string
    {
        $path = base_path(self::CONFIG_PATH);
        $contents = is_file($path) ? file_get_contents($path) : false;
        if (! is_string($contents)) {
            return null;
        }

        // Only an active build input counts: a commented-out theme path builds nothing.
        $code = JavascriptComments::blank($contents);

        // Laravel's plugin takes the input as an array or a single string.
        $buildsTheme = preg_match('/\binput\s*:\s*(\[[^\]]*?\]|[\'"][^\'"]*[\'"])/s', $code, $matches) === 1
            && preg_match('/[\'"]' . preg_quote(self::THEME_PATH, '/') . '[\'"]/', $matches[1]) === 1;
        if (! $buildsTheme) {
            return null;
        }

        // laravel-vite-plugin writes to public/build unless buildDirectory names another directory.
        return preg_match('/\bbuildDirectory\s*:\s*[\'"]([^\'"]+)[\'"]/', $code, $directory) === 1
            ? trim($directory[1], '/')
            : 'build';
    }
}
