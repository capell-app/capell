<?php

declare(strict_types=1);

namespace Capell\Core\Support\Locale;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Override;

/**
 * The translator asks its list of locales for lines in PHP files only. A sentence kept in de.json is looked up in the
 * locale in use and nowhere else, so for these the loader puts the language's sentences under those of the region.
 *
 * It extends the framework's loader because extensions ask for that class before they add their own folder.
 */
final class LanguageFallbackLoader extends FileLoader
{
    public static function from(FileLoader $loader, Filesystem $files): self
    {
        $own = new self($files, $loader->paths());
        array_map($own->addJsonPath(...), $loader->jsonPaths());

        foreach ($loader->namespaces() as $namespace => $path) {
            $own->addNamespace($namespace, $path);
        }

        return $own;
    }

    /**
     * @param  string  $locale
     * @param  string  $group
     * @param  string|null  $namespace
     * @return array<array-key, mixed>
     */
    #[Override]
    public function load($locale, $group, $namespace = null): array
    {
        if ($group !== '*' || $namespace !== '*') {
            return parent::load($locale, $group, $namespace);
        }

        return array_replace(...array_map(
            fn (string $candidate): array => parent::load($candidate, $group, $namespace),
            array_reverse(LanguageFallback::chain($locale)),
        ));
    }
}
