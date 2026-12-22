<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Assets;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

/**
 * Vite empties its build directory, but pages stored before the build, in this application, at a CDN
 * or in an open browser tab, still ask for the old file names. This keeps the files the current
 * manifest names and puts back those the next build removed. Only the last build is kept, so older
 * files do not pile up.
 */
final class PreviousViteBuild
{
    private function __construct(
        private readonly Filesystem $files,
        private readonly string $buildDirectory,
        private readonly string $copyDirectory,
    ) {}

    public static function keep(Filesystem $files): self
    {
        $build = new self($files, public_path('build'), storage_path('framework/capell-previous-build-' . Str::random(12)));

        foreach ($build->manifestFiles() as $file) {
            if (! $files->isFile($build->buildDirectory . '/' . $file)) {
                continue;
            }

            $files->ensureDirectoryExists(dirname($build->copyDirectory . '/' . $file));
            $files->copy($build->buildDirectory . '/' . $file, $build->copyDirectory . '/' . $file);
        }

        return $build;
    }

    public function restoreMissing(): void
    {
        if (! $this->files->isDirectory($this->copyDirectory)) {
            return;
        }

        foreach ($this->files->allFiles($this->copyDirectory, hidden: true) as $copy) {
            $target = $this->buildDirectory . '/' . $copy->getRelativePathname();

            if (! $this->files->exists($target)) {
                $this->files->ensureDirectoryExists(dirname($target));
                $this->files->move($copy->getPathname(), $target);
            }
        }

        $this->files->deleteDirectory($this->copyDirectory);
    }

    /** @return list<string> */
    private function manifestFiles(): array
    {
        $manifest = $this->buildDirectory . '/manifest.json';
        $chunks = $this->files->isFile($manifest) ? json_decode($this->files->get($manifest), true) : null;

        if (! is_array($chunks)) {
            return [];
        }

        $files = ['manifest.json'];

        foreach ($chunks as $chunk) {
            if (is_array($chunk)) {
                $files = [...$files, $chunk['file'] ?? null, ...(array) ($chunk['css'] ?? []), ...(array) ($chunk['assets'] ?? [])];
            }
        }

        return array_values(array_unique(array_filter(
            $files,
            static fn (mixed $file): bool => is_string($file) && $file !== '' && ! str_contains($file, '..'),
        )));
    }
}
