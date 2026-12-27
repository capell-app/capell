<?php

declare(strict_types=1);

namespace Capell\Core\Support\Security;

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\Deployment\ReleaseRootWriteGuard;
use Capell\Core\Support\Hosting\MultiNodeTopologyGuard;
use Capell\Core\Support\Json\JsonCodec;
use Capell\Core\Support\Locale\HtmlLanguageAttribute;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Date;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

final class LockdownStaticCacheSwitcher
{
    private const string MARKER_FILE = '.capell-lockdown-cache.json';

    /** Stored error and maintenance pages. Lists elsewhere name these files, and each is written again when its site changes. */
    private const array STANDING_PAGE_DIRECTORIES = ['error', 'maintenance'];

    /** What a stored copy of a page can be. Anything else in the folder is not ours to throw away. */
    private const array PAGE_COPY_EXTENSIONS = ['html', 'json', 'xml'];

    public function __construct(
        private readonly Filesystem $files,
        private readonly MultiNodeTopologyGuard $topologyGuard,
        private readonly ReleaseRootWriteGuard $releaseRootWriteGuard,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function activate(): array
    {
        $this->topologyGuard->assertNodeLocalOperationIsAllowed('Lockdown static cache activation');

        $root = $this->pageCacheRoot();
        $this->assertReleaseRootIsWritable($root);
        $preservedRoot = null;

        if ($this->files->exists($this->markerPath($root))) {
            return $this->state($root, null, alreadyActive: true);
        }

        if ($this->files->exists($root)) {
            $preservedRoot = $this->preservedRoot($root);

            throw_unless($this->files->move($root, $preservedRoot), RuntimeException::class, 'The live page cache could not be moved aside for lockdown.');
        }

        try {
            $this->files->makeDirectory($root, 0755, true);

            $html = $this->lockdownHtml();
            $this->writeFile($root . DIRECTORY_SEPARATOR . 'index.html', $html);

            if ($preservedRoot !== null) {
                $this->mirrorCachedHtmlPaths($preservedRoot, $root, $html);
            }

            $state = [...$this->state($root, $preservedRoot, alreadyActive: false), 'page_hash' => hash('sha256', $html)];
            $this->writeFile($this->markerPath($root), JsonCodec::encode($state, JSON_PRETTY_PRINT));
        } catch (Throwable $throwable) {
            $this->restoreLiveCache($root, $preservedRoot);

            throw $throwable;
        }

        return $state;
    }

    /**
     * Stored pages follow changes made during a Lockdown: each is stored again on its next visit.
     *
     * @param  array<string, mixed>  $lockdownData
     */
    public function deactivate(array $lockdownData): void
    {
        $this->topologyGuard->assertNodeLocalOperationIsAllowed('Lockdown static cache deactivation');

        $staticCache = $lockdownData['static_cache'] ?? [];

        if (! is_array($staticCache)) {
            return;
        }

        $root = $this->stringValue($staticCache['root'] ?? null) ?? $this->pageCacheRoot();
        $this->assertReleaseRootIsWritable($root);
        $preservedRoot = $this->stringValue($staticCache['preserved_root'] ?? null);

        $isLockdownFolder = $this->files->exists($this->markerPath($root));
        $isUpToDate = $preservedRoot === null
            || $this->bringUpToDate($root, $preservedRoot, $isLockdownFolder, $this->lockdownPageHash($root, $staticCache));

        if ($isLockdownFolder) {
            $this->files->deleteDirectory($root);
        }

        if (! $isUpToDate) {
            // Something in it could not be brought up to date, so it stays aside.
            return;
        }

        if ($preservedRoot !== null && $this->files->exists($preservedRoot) && ! $this->files->exists($root)) {
            $this->files->move($preservedRoot, $root);
        }
    }

    private function bringUpToDate(string $root, string $preservedRoot, bool $isLockdownFolder, ?string $lockdownPageHash): bool
    {
        if ($isLockdownFolder) {
            return $this->takeOverStandingPages($root, $preservedRoot, $lockdownPageHash) && $this->removePageCopies($preservedRoot);
        }

        // The folder was cleared or removed during the Lockdown, so what stands in it now is the current state.
        return $this->replaceLockdownPages($root, $preservedRoot, $lockdownPageHash)
            && $this->removePageCopies($preservedRoot, withStandingPages: true);
    }

    /**
     * The page of the Lockdown as it was written, known also when its own file is gone.
     *
     * @param  array<array-key, mixed>  $staticCache
     */
    private function lockdownPageHash(string $root, array $staticCache): ?string
    {
        $index = $root . DIRECTORY_SEPARATOR . 'index.html';

        return $this->stringValue($staticCache['page_hash'] ?? null)
            ?? ($this->files->exists($index) ? hash('sha256', $this->files->get($index)) : null);
    }

    /** Clearing the folder keeps its error and maintenance pages: where the page of the Lockdown stands in for one, it goes. */
    private function replaceLockdownPages(string $root, string $preservedRoot, ?string $lockdownPageHash): bool
    {
        foreach (self::STANDING_PAGE_DIRECTORIES as $directory) {
            foreach ($this->filesIn($root . DIRECTORY_SEPARATOR . $directory) as $path => $file) {
                if ($lockdownPageHash === null) {
                    continue;
                }

                if (hash('sha256', $this->files->get($file)) !== $lockdownPageHash) {
                    continue;
                }

                $preserved = $preservedRoot . DIRECTORY_SEPARATOR . $directory . DIRECTORY_SEPARATOR . $path;
                $isReplaced = $this->files->exists($preserved)
                    ? $this->files->put($file, $this->files->get($preserved)) !== false
                    : $this->files->delete($file);

                if (! $isReplaced) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Error and maintenance pages written during the Lockdown replace the ones set aside, and those removed
     * during it are removed there too. Where the page of the Lockdown still stands, nothing changed.
     */
    private function takeOverStandingPages(string $root, string $preservedRoot, ?string $lockdownPageHash): bool
    {
        if ($lockdownPageHash === null) {
            return false;
        }

        foreach (self::STANDING_PAGE_DIRECTORIES as $directory) {
            $current = $this->filesIn($root . DIRECTORY_SEPARATOR . $directory);
            $preserved = $this->filesIn($preservedRoot . DIRECTORY_SEPARATOR . $directory);

            foreach (array_diff_key($preserved, $current) as $path => $file) {
                // Only pages were given a stand-in, so nothing can be said about any other file.
                if (str_ends_with($path, '.html') && ! $this->files->delete($file)) {
                    return false;
                }
            }

            foreach ($current as $path => $file) {
                $contents = $this->files->get($file);

                if (hash('sha256', $contents) === $lockdownPageHash) {
                    continue;
                }

                $target = $preservedRoot . DIRECTORY_SEPARATOR . $directory . DIRECTORY_SEPARATOR . $path;
                $this->files->ensureDirectoryExists(dirname($target));

                if ($this->files->put($target, $contents) === false) {
                    return false;
                }
            }
        }

        return true;
    }

    private function removePageCopies(string $preservedRoot, bool $withStandingPages = false): bool
    {
        foreach ($this->filesIn($preservedRoot) as $path => $file) {
            if (! $withStandingPages && in_array(strtok($path, DIRECTORY_SEPARATOR), self::STANDING_PAGE_DIRECTORIES, true)) {
                continue;
            }

            if (! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::PAGE_COPY_EXTENSIONS, true)) {
                continue;
            }

            if (! $this->files->delete($file)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, string> Each file by its path below the directory. */
    private function filesIn(string $directory): array
    {
        if (! $this->files->isDirectory($directory)) {
            return [];
        }

        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[ltrim(substr($file->getPathname(), strlen($directory)), DIRECTORY_SEPARATOR)] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
     * A half-built lockdown cache is removed and the live cache put back, so a failed activation
     * leaves the public site serving what it served before.
     */
    private function restoreLiveCache(string $root, ?string $preservedRoot): void
    {
        $this->files->deleteDirectory($root);

        if ($preservedRoot !== null && $this->files->exists($preservedRoot)) {
            $this->files->move($preservedRoot, $root);
        }
    }

    private function writeFile(string $path, string $contents): void
    {
        throw_if($this->files->put($path, $contents) === false, RuntimeException::class, 'The lockdown page cache could not be written.');
    }

    private function pageCacheRoot(): string
    {
        $configured = config('filesystems.disks.page_cache.root');

        return is_string($configured) && $configured !== ''
            ? $configured
            : public_path('page-cache');
    }

    private function preservedRoot(string $root): string
    {
        return $root . '.capell-live-' . Date::now()->format('YmdHis') . '-' . bin2hex(random_bytes(4));
    }

    private function assertReleaseRootIsWritable(string $root): void
    {
        $releaseRoot = rtrim(base_path(), DIRECTORY_SEPARATOR);
        $normalizedRoot = rtrim($root, DIRECTORY_SEPARATOR);

        throw_if($normalizedRoot === $releaseRoot, RuntimeException::class, 'Switching the lockdown page cache is blocked because the page cache root resolves to the application release root.');

        if (! str_starts_with($normalizedRoot, $releaseRoot . DIRECTORY_SEPARATOR)) {
            return;
        }

        $relativePath = ltrim(substr($normalizedRoot, strlen($releaseRoot)), DIRECTORY_SEPARATOR);

        $this->releaseRootWriteGuard->assertWritable(
            operation: 'Switching the lockdown page cache',
            relativePaths: [$relativePath],
        );
    }

    private function markerPath(string $root): string
    {
        return $root . DIRECTORY_SEPARATOR . self::MARKER_FILE;
    }

    /**
     * @return array<string, mixed>
     */
    private function state(string $root, ?string $preservedRoot, bool $alreadyActive): array
    {
        return [
            'root' => $root,
            'preserved_root' => $preservedRoot,
            'already_active' => $alreadyActive,
            'marker' => $this->markerPath($root),
        ];
    }

    private function mirrorCachedHtmlPaths(string $sourceRoot, string $targetRoot, string $html): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceRoot, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        foreach ($iterator as $cachedFile) {
            if (! $cachedFile instanceof SplFileInfo) {
                continue;
            }

            if (! $cachedFile->isFile()) {
                continue;
            }

            if ($cachedFile->getExtension() !== 'html') {
                continue;
            }

            $relativePath = ltrim(str_replace($sourceRoot, '', $cachedFile->getPathname()), DIRECTORY_SEPARATOR);
            $targetPath = $targetRoot . DIRECTORY_SEPARATOR . $relativePath;

            $this->files->ensureDirectoryExists(dirname($targetPath));
            $this->writeFile($targetPath, $html);
        }
    }

    private function lockdownHtml(): string
    {
        $language = $this->visitorLanguage();
        $locale = $language instanceof Language ? ($language->locale ?: $language->code) : null;
        $title = e((string) __('capell-core::security.lockdown_page.title', [], $locale));
        $message = e((string) __('capell-core::security.lockdown_page.message', [], $locale));

        return '<!doctype html><html lang="' . e(HtmlLanguageAttribute::forLanguage($language))
            . '"><head><meta charset="utf-8"><title>' . $title . '</title></head>'
            . '<body><main><h1>' . $title . '</h1><p>' . $message . '</p></main></body></html>';
    }

    /** Visitors read this page, so it goes by the default site and not by whoever closes it. Closing never fails over it. */
    private function visitorLanguage(): ?Language
    {
        return rescue(static fn (): ?Language => Site::getDefault()?->loadMissing('language')->language, null, report: false);
    }

    private function stringValue(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
