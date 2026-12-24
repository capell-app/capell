<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Capell\Admin\Filament\Components\Forms\Editor\Concerns\PublishesDraftImages;
use Capell\Admin\Filament\Components\Forms\Editor\RichEditor;
use Capell\Admin\Filament\Components\Forms\Editor\TinyEditor;
use Capell\Admin\Support\Editor\EditorImages;
use Capell\Core\Support\EditorScratchDrafts\EditorDraftImages;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Arr;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Keeps a copy of each image added to the form's text with the draft, so the
 * draft shows it when it is reopened. The form itself keeps the upload: changing
 * its text while someone types would move their cursor.
 *
 * @see PublishesDraftImages
 */
trait KeepsImagesInDrafts
{
    /** @var array<string, string> The draft's copy of each image, by the key its upload has in the text. */
    #[Locked]
    public array $draftImages = [];

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function withKeptImages(array $data): array
    {
        $used = [];
        EditorImages::replace($data, function (string $id) use (&$used): null {
            $used[$id] = true;

            return null;
        });

        $this->keepUploads(array_diff_key($used, $this->draftImages));

        if (array_intersect_key($this->draftImages, $used) === []) {
            return $data;
        }

        $images = resolve(EditorDraftImages::class);

        /** @var array<string, mixed> $kept */
        $kept = EditorImages::replace($data, fn (string $id): ?array => isset($this->draftImages[$id])
            ? ['id' => $this->draftImages[$id], 'src' => $images->url($this->draftImages[$id])]
            : null);

        return $kept;
    }

    /**
     * Takes over the copies a restored draft came with, leaving out any this person did not add.
     *
     * @param  bool  $isShared  the list comes from the page's draft in the database, so a colleague may have added them
     */
    protected function useDraftImages(mixed $draftImages, bool $isShared = false): void
    {
        $images = resolve(EditorDraftImages::class);
        $user = auth()->user();

        foreach (is_array($draftImages) ? $draftImages : [] as $key => $path) {
            if (is_string($key) && is_string($path) && ($isShared ? $images->exists($path) : $images->has($path, $user))) {
                $this->draftImages[$key] = $path;
            }
        }
    }

    /** @param  array<string, true>  $keys */
    private function keepUploads(array $keys): void
    {
        $user = auth()->user();

        if ($keys === [] || ! $user instanceof Authenticatable) {
            return;
        }

        foreach (array_keys(Arr::dot($this->componentFileAttachments)) as $path) {
            [$statePath, $key] = [str($path)->beforeLast('.')->toString(), str($path)->afterLast('.')->toString()];

            if (! isset($keys[$key])) {
                continue;
            }

            $upload = $this->checkedUpload($statePath, $key);
            $kept = $upload instanceof TemporaryUploadedFile
                // The words still have to be saved when the image cannot be.
                ? rescue(static fn (): ?string => resolve(EditorDraftImages::class)->store($upload, $user))
                : null;

            if (is_string($kept)) {
                $this->draftImages[$key] = $kept;
            }
        }
    }

    /**
     * An upload is only kept if the editor it was added to accepts its type and size, and
     * can publish the copy. Another editor would leave the copy's own address in the text.
     */
    private function checkedUpload(string $statePath, string $key): ?TemporaryUploadedFile
    {
        $editor = $this->getSchema('form')?->getComponentByStatePath($statePath, withHidden: true, withAbsoluteStatePath: true);

        return $editor instanceof RichEditor || $editor instanceof TinyEditor
            ? $editor->getUploadedFileAttachment($key)
            : null;
    }
}
