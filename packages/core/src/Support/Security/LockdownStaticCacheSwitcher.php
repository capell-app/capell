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

            $state = $this->state($root, $preservedRoot, alreadyActive: false);
            $this->writeFile($this->markerPath($root), JsonCodec::encode($state, JSON_PRETTY_PRINT));
        } catch (Throwable $throwable) {
            $this->restoreLiveCache($root, $preservedRoot);

            throw $throwable;
        }

        return $state;
    }

    /**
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

        if ($this->files->exists($this->markerPath($root))) {
            $this->files->deleteDirectory($root);
        }

        if ($preservedRoot !== null && $this->files->exists($preservedRoot) && ! $this->files->exists($root)) {
            $this->files->move($preservedRoot, $root);
        }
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
