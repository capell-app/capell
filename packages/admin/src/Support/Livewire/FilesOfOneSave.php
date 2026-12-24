<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * The database undoes its own part of a stopped save, but no files. A form field stores an upload and deletes the
 * original at once, so without this an undone save would lose the upload and leave a stored copy that nothing uses.
 */
final class FilesOfOneSave
{
    private const string COPY = '.kept';

    private bool $isOpen = false;

    /** @var list<array{list<int|string>, TemporaryUploadedFile}> Each upload, and where it is in the form. */
    private array $uploads = [];

    /** @var list<Media> */
    private array $media = [];

    /** @var list<array{string, string}> The disk and the path of each stored file. */
    private array $files = [];

    public function begin(Component $form): void
    {
        $this->finish();
        $this->isOpen = true;
        $this->collect($form->all());

        foreach ($this->uploads as [, $upload]) {
            $path = $this->path($upload);
            // Beside the upload, so Livewire's own cleaning takes it if the server stops before finish().
            $isWhole = rescue(static function () use ($path): bool {
                $storage = FileUploadConfiguration::storage();

                return $storage->copy($path, $path . self::COPY) && $storage->size($path . self::COPY) === $storage->size($path);
            }, false);

            if (! $isWhole) {
                // The disk may be full: half a photo must never be taken for the photo.
                rescue(static fn (): bool => FileUploadConfiguration::storage()->delete($path . self::COPY));
            }
        }
    }

    public function storedMedia(Media $media): void
    {
        if ($this->isOpen) {
            $this->media[] = $media;
        }
    }

    public function storedFile(string $disk, string $path): void
    {
        if ($this->isOpen) {
            $this->files[] = [$disk, $path];
        }
    }

    /** After the rollback: the uploads are in the form again, and what was stored of them is gone. */
    public function undo(Component $form): void
    {
        foreach ($this->media as $media) {
            rescue(static fn () => resolve(Filesystem::class)->removeAllFiles($media));
        }

        foreach ($this->files as [$disk, $path]) {
            rescue(static fn (): bool => Storage::disk($disk)->delete($path));
        }

        foreach ($this->uploads as [$place, $upload]) {
            $path = $this->path($upload);
            $isBack = rescue(static function () use ($path): bool {
                $storage = FileUploadConfiguration::storage();

                // An empty file can stand in the upload's place by now, and a copy is whole or not there.
                if ($storage->exists($path . self::COPY)) {
                    return $storage->move($path . self::COPY, $path);
                }

                return $storage->exists($path);
            }, false);

            if ($isBack) {
                data_set($form, $place, $upload);
            }
        }

        $this->finish();
    }

    public function finish(): void
    {
        foreach ($this->uploads as [, $upload]) {
            $copy = $this->path($upload) . self::COPY;
            rescue(static fn (): bool => FileUploadConfiguration::storage()->delete($copy));
        }

        $this->isOpen = false;
        $this->uploads = [];
        $this->media = [];
        $this->files = [];
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @param  list<int|string>  $place
     */
    private function collect(array $values, array $place = []): void
    {
        foreach ($values as $key => $value) {
            if ($value instanceof TemporaryUploadedFile) {
                $this->uploads[] = [[...$place, $key], $value];
            } elseif (is_array($value)) {
                $this->collect($value, [...$place, $key]);
            }
        }
    }

    private function path(TemporaryUploadedFile $upload): string
    {
        return FileUploadConfiguration::path($upload->getFilename(), false);
    }
}
