<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Assets;

use Capell\Core\Support\Assets\FinishedStylesheetRegistry;
use Capell\Core\Support\Install\FilamentThemeViteConfig;
use Illuminate\Filesystem\Filesystem;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Puts the finished stylesheets of the installed packages where a Vite build would put its own, so a site without
 * Node.js is styled. Pages and the admin read them through the same manifest, and a later build replaces them.
 *
 * A build that this action did not make is the site's own and is never touched. A site with a lockfile builds its own
 * styles, so an empty build directory, as in every new release directory, does not start using the finished ones.
 *
 * @method static bool run(bool $onlyRefresh = false)
 */
class PlaceFinishedStylesAction
{
    use AsFake;
    use AsObject;

    /** Beside the manifest. Vite empties the directory when it builds, which takes this note with it. */
    public const string NOTE = 'capell-finished-styles.json';

    /** Laravel's own entries. A theme can link them, and a page fails when the manifest lacks one it links. */
    private const array APPLICATION_ENTRIES = ['resources/css/app.css', 'resources/js/app.js'];

    /** A new Laravel application has none of these: the first install with Node.js writes one. */
    private const array LOCKFILES = ['package-lock.json', 'pnpm-lock.yaml', 'yarn.lock', 'bun.lock', 'bun.lockb'];

    public function __construct(
        private readonly Filesystem $files,
        private readonly FinishedStylesheetRegistry $stylesheets,
    ) {}

    /**
     * @param  bool  $onlyRefresh  replace finished styles that are in use already, but do not start using them
     * @return bool false when nothing was put in place
     */
    public function handle(bool $onlyRefresh = false): bool
    {
        $stylesheets = $this->stylesheets->all();

        if ($stylesheets === []) {
            return false;
        }

        $placed = false;
        $mayStart = ! $onlyRefresh && ! $this->siteBuildsItsOwn();

        foreach ($this->buildDirectories() as $directory => $entries) {
            $wanted = $entries === null ? $stylesheets : array_intersect_key($stylesheets, array_flip($entries));
            $manifest = $directory . '/manifest.json';
            $mayPlace = $this->files->exists($manifest) ? $this->isFinished($directory) : $mayStart;

            if ($wanted === []) {
                continue;
            }

            if (! $mayPlace) {
                continue;
            }

            $this->place($directory, $wanted, withApplicationEntries: $entries === null);
            $placed = true;
        }

        return $placed;
    }

    /** Whether the styles in this build directory are the finished ones, and not a build of the site's own. */
    public function isFinished(string $directory): bool
    {
        $manifest = $directory . '/manifest.json';

        return $this->files->isFile($manifest)
            && ($this->note($directory)['manifest'] ?? null) === hash('xxh128', $this->files->get($manifest));
    }

    private function siteBuildsItsOwn(): bool
    {
        return array_any(self::LOCKFILES, fn (string $lockfile): bool => $this->files->isFile(base_path($lockfile)));
    }

    /** @return array<string, list<string>|null> public directory => the entries it holds, null for all */
    private function buildDirectories(): array
    {
        $directories = [public_path('build') => null];
        $themeDirectory = FilamentThemeViteConfig::themeBuildDirectory();

        if ($themeDirectory !== null && $themeDirectory !== 'build') {
            $directories[public_path($themeDirectory)] = [FilamentThemeViteConfig::THEME_PATH];
        }

        return $directories;
    }

    /** @param array<string, string> $stylesheets */
    private function place(string $directory, array $stylesheets, bool $withApplicationEntries): void
    {
        $contents = array_map($this->files->get(...), $stylesheets);

        if ($withApplicationEntries) {
            foreach (self::APPLICATION_ENTRIES as $entry) {
                $contents[$entry] ??= '/* ' . $entry . ' is not built yet: that needs Node.js. */' . PHP_EOL;
            }
        }

        $chunks = [];

        foreach ($contents as $entry => $content) {
            $extension = pathinfo($entry, PATHINFO_EXTENSION);
            $file = sprintf('assets/%s-%s.%s', pathinfo($entry, PATHINFO_FILENAME), substr(hash('xxh128', $content), 0, 8), $extension);
            $this->write($directory . '/' . $file, $content);
            $chunks[$entry] = ['file' => $file, 'src' => $entry, 'isEntry' => true];
        }

        ksort($chunks);
        $manifest = json_encode($chunks, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
        $files = array_column($chunks, 'file');
        $before = $this->note($directory);

        // The manifest goes last: until then pages go on naming files that are still there. Pages stored with the
        // styles before these still ask for those, so one set is kept and only older ones go.
        $current = $before['files'] ?? $files;
        $previous = $current === $files ? ($before['previous'] ?? []) : $current;
        $this->write($directory . '/' . self::NOTE, json_encode([
            'manifest' => hash('xxh128', $manifest),
            'files' => $files,
            'previous' => $previous,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->write($directory . '/manifest.json', $manifest);

        foreach (array_diff($before['previous'] ?? [], $files, $previous) as $file) {
            $this->files->delete($directory . '/' . $file);
        }
    }

    private function write(string $path, string $content): void
    {
        $this->files->ensureDirectoryExists(dirname($path));
        $this->files->replace($path, $content, 0o666 & ~umask());
    }

    /** @return array{manifest?: string, files?: list<string>, previous?: list<string>} */
    private function note(string $directory): array
    {
        $path = $directory . '/' . self::NOTE;
        $note = $this->files->isFile($path) ? json_decode($this->files->get($path), true) : null;

        if (! is_array($note) || ! is_string($note['manifest'] ?? null)) {
            return [];
        }

        // Only names this action writes: the note decides what is deleted.
        $names = static fn (mixed $files): array => array_values(array_filter(
            is_array($files) ? $files : [],
            static fn (mixed $file): bool => is_string($file) && preg_match('#\Aassets/[A-Za-z0-9._-]+\.(?:css|js)\z#', $file) === 1,
        ));

        return ['manifest' => $note['manifest'], 'files' => $names($note['files'] ?? []), 'previous' => $names($note['previous'] ?? [])];
    }
}
