<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Composer\InstalledVersions;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use JsonException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * Deletes the files a removed package left for the web server, which hands them to visitors without starting PHP.
 *
 * Composer can remove a package while none of its code runs, so a package that writes such files leaves a note in
 * NOTES_DIRECTORY, one JSON file of its own:
 *
 *     {"package": "vendor/name", "root": "/absolute/directory", "directories": ["name or pattern", ...]}
 *
 * `directories` names directories directly inside `root`, with `*` and `?` as in a shell. Only those are deleted, and
 * only when Composer no longer has the package.
 *
 * @method static void run()
 */
final class DeletePublicFilesOfRemovedPackagesAction
{
    use AsFake;
    use AsObject;

    /** Below the storage directory, which a deployment keeps from one release to the next. */
    public const string NOTES_DIRECTORY = 'framework/capell-public-files';

    public function __construct(private readonly Application $app, private readonly Filesystem $files) {}

    /** @throws RuntimeException naming what is still there */
    public function handle(): void
    {
        $left = [];

        foreach ($this->files->glob($this->app->storagePath(self::NOTES_DIRECTORY . '/*.json')) as $note) {
            [$package, $root, $patterns] = $this->read($note);

            if ($package === null) {
                continue;
            }

            if (InstalledVersions::isInstalled($package)) {
                continue;
            }

            $kept = array_filter($this->directories($root, $patterns), fn (string $directory): bool => ! $this->delete($directory));

            if ($kept === []) {
                $this->files->delete($note);
            }

            $left = [...$left, ...array_values($kept)];
        }

        throw_if($left !== [], RuntimeException::class, (string) __('capell-core::extensions.public_files_left', ['paths' => implode(', ', $left)]));
    }

    /** @return array{0: string|null, 1: string, 2: list<string>} */
    private function read(string $note): array
    {
        try {
            $data = json_decode($this->files->get($note), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [null, '', []];
        }

        $package = is_array($data) ? ($data['package'] ?? null) : null;
        $root = is_array($data) ? ($data['root'] ?? null) : null;
        $directories = is_array($data) ? ($data['directories'] ?? null) : null;

        if (! is_string($package) || ! is_string($root) || ! is_array($directories)) {
            return [null, '', []];
        }

        // A bare "*" or a path would reach further than the directories the package made.
        $patterns = array_filter($directories, static fn (mixed $pattern): bool => is_string($pattern)
            && preg_match('/[a-z0-9]/i', $pattern) === 1
            && ! str_contains($pattern, '/')
            && ! str_contains($pattern, '..'));

        return [$package, rtrim($root, '/'), array_values($patterns)];
    }

    /**
     * @param  list<string>  $patterns
     * @return list<string>
     */
    private function directories(string $root, array $patterns): array
    {
        if ($root === '' || ! $this->files->isDirectory($root)) {
            return [];
        }

        return array_values(array_filter(
            $this->files->directories($root),
            static fn (string $directory): bool => array_any($patterns, static fn (string $pattern): bool => fnmatch($pattern, basename($directory), FNM_PERIOD)),
        ));
    }

    private function delete(string $directory): bool
    {
        is_link($directory) ? @unlink($directory) : $this->files->deleteDirectory($directory);
        clearstatcache();

        return ! file_exists($directory) && ! is_link($directory);
    }
}
