<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Concerns;

use Filament\Support\Components\Attributes\Exposed;
use Livewire\Attributes\Renderless;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Override;

/**
 * Shows a file that came back with a draft and is not stored yet. Filament lists only stored
 * files, because an upload is normally still on the screen it was added on.
 */
trait ShowsUploadsFromDrafts
{
    /**
     * @return array<array{name: string, size: int, type: string, url: string, openableUrl?: string, downloadableUrl?: string}|null>|null
     */
    #[Exposed]
    #[Override]
    #[Renderless]
    public function getUploadedFiles(): ?array
    {
        $files = parent::getUploadedFiles();

        foreach ($this->unstoredUploads() as $key => $upload) {
            $files[$key] = rescue(static function () use ($upload): ?array {
                if (! $upload->exists()) {
                    return null;
                }

                $url = $upload->isPreviewable() ? $upload->temporaryUrl() : null;

                return [
                    'name' => $upload->getClientOriginalName(),
                    'size' => $upload->getSize(),
                    'type' => $upload->getMimeType(),
                    // A file with no preview is listed by name, so its address only has to be its own.
                    'url' => is_string($url) ? $url : '#' . $upload->getFilename(),
                ];
            });
        }

        return $files;
    }

    /** Nothing is stored for it yet, so there is nothing for the field's own way of deleting to act on. */
    #[Exposed]
    #[Override]
    #[Renderless]
    public function deleteUploadedFile(string $fileKey): static
    {
        if (! isset($this->unstoredUploads()[$fileKey])) {
            return parent::deleteUploadedFile($fileKey);
        }

        $this->removeUploadedFile($fileKey);

        return $this;
    }

    /** @return array<array-key, TemporaryUploadedFile> */
    private function unstoredUploads(): array
    {
        $state = $this->getRawState();

        return array_filter(
            is_array($state) ? $state : [],
            static fn (mixed $file): bool => $file instanceof TemporaryUploadedFile,
        );
    }
}
