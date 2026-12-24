<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Editor\Concerns;

use Capell\Admin\Filament\Concerns\KeepsImagesInDrafts;
use Capell\Admin\Support\Editor\EditorImages;
use Capell\Core\Support\EditorScratchDrafts\EditorDraftImages;
use Closure;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Override;

/**
 * Turns the images a reopened draft kept into published ones when the form is
 * saved, exactly as a fresh upload would be, and refuses the save when an image
 * can no longer be found, so it is never dropped without a word.
 *
 * @see KeepsImagesInDrafts
 */
trait PublishesDraftImages
{
    /** @param  array<string, mixed>  $state */
    #[Override]
    public function callBeforeStateDehydrated(array &$state = []): static
    {
        if (! $this->isDisabled()) {
            $this->publishDraftImages();
        }

        return parent::callBeforeStateDehydrated($state);
    }

    protected function refuseLostImages(): static
    {
        return $this->rule(static fn (self $component): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($component): void {
            $lost = $component->lostImages($value);

            if ($lost !== []) {
                $fail(trans_choice('capell-admin::scratch_drafts.images_lost', count($lost), ['images' => implode(', ', $lost)]));
            }
        }, static fn (self $component): bool => ! $component->isDisabled());
    }

    private function publishDraftImages(): void
    {
        $published = [];

        $this->rawState(EditorImages::replace($this->getRawState(), function (string $id) use (&$published): ?array {
            if ($this->getUploadedFileAttachment($id) instanceof TemporaryUploadedFile) {
                return null;
            }

            $draftImage = $this->draftImagePath($id);

            if ($draftImage === null) {
                return null;
            }

            $published[$draftImage] ??= $this->saveUploadedFileAttachment($this->asUpload($draftImage));

            return is_string($published[$draftImage])
                ? ['id' => $published[$draftImage], 'src' => $this->getFileAttachmentUrl($published[$draftImage])]
                : null;
        }));
    }

    /** The draft's copy of an image, named either by its upload key or by the copy itself. */
    private function draftImagePath(string $id): ?string
    {
        $kept = data_get($this->getLivewire(), 'draftImages');
        $path = $kept[$id] ?? $id;
        $images = resolve(EditorDraftImages::class);

        // The browser cannot change that list, so a colleague's image in it is one this draft was opened with.
        return is_string($path) && ($images->has($path, auth()->user()) || (is_array($kept) && in_array($path, $kept, true) && $images->exists($path))) ? $path : null;
    }

    private function asUpload(string $draftImage): TemporaryUploadedFile
    {
        $name = Str::random(40) . '.' . Str::afterLast($draftImage, '.');
        FileUploadConfiguration::storage()->put(
            FileUploadConfiguration::path($name),
            resolve(EditorDraftImages::class)->readStream($draftImage),
        );

        return TemporaryUploadedFile::createFromLivewire($name);
    }

    /** @return list<string> What each image that cannot be saved is described as. */
    private function lostImages(mixed $content): array
    {
        $lost = [];

        EditorImages::replace($content, function (string $id, ?string $address, ?string $alt) use (&$lost): null {
            if ($this->imageIsLost($id, $address)) {
                $lost[] = $alt ?? (string) __('capell-admin::scratch_drafts.image_without_description');
            }

            return null;
        });

        return $lost;
    }

    private function imageIsLost(string $id, ?string $address): bool
    {
        $isDraftImage = resolve(EditorDraftImages::class)->isDraftImage($id);

        // Only an upload has a key for an id. A stored image is known by its file, and is left alone.
        if (! $isDraftImage && ! Str::isUuid($id)) {
            return false;
        }

        if ($this->getUploadedFileAttachment($id) instanceof TemporaryUploadedFile || $this->draftImagePath($id) !== null) {
            return false;
        }

        if ($isDraftImage) {
            return true;
        }

        return blank($this->getFileAttachmentUrl($id))
            && ($address === null || Str::contains($address, ['preview-file', 'livewire-tmp']));
    }
}
