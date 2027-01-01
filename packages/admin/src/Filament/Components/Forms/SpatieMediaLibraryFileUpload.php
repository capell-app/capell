<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Admin\Actions\Media\ResolveAdminUploadOriginalPathsAction;
use Capell\Admin\Filament\Components\Forms\Concerns\ShowsUploadsFromDrafts;
use Capell\Admin\Support\Media\LibraryUploadRule;
use Closure;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload as FilamentSpatieMediaLibraryFileUpload;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Override;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class SpatieMediaLibraryFileUpload extends FilamentSpatieMediaLibraryFileUpload
{
    use ShowsUploadsFromDrafts;

    /** The record's media property naming the blocks that show a picture. */
    private const string BLOCKS_PROPERTY = 'blocks';

    private ?Closure $blockIdentity = null;

    /**
     * For a box inside a repeated block, where every block keeps its files on the same record.
     * A block shows the files that name it. A file stored before blocks were named shows in every
     * block that has none of its own, and is named for the blocks that keep it at the next save.
     *
     * @param  Closure  $identity  gives the block's stable identity
     */
    public function keptPerBlock(Closure $identity): static
    {
        $this->blockIdentity = $identity;

        // Every block gets its own copy of this box, so the filter has to ask the copy it is run for.
        return $this->filterMediaUsing(static fn (self $component, Collection $media): Collection => $component->blockMedia($media));
    }

    #[Override]
    public function deleteAbandonedFiles(): void
    {
        $block = $this->blockIdentity();

        if ($block === null) {
            parent::deleteAbandonedFiles();

            return;
        }

        if (! $this->isDeletable()) {
            return;
        }

        $kept = $this->heldFiles($this->getRawState());
        // What other blocks still hold must not go with this one.
        $heldElsewhere = $this->heldFiles($this->getRootContainer()->getRawState());

        foreach ($this->getScopedMedia() as $file) {
            if (in_array($file->uuid, $kept, true)) {
                continue;
            }

            $others = array_values(array_diff($this->blocksShowing($file), [$block]));

            if ($others === [] && ! in_array($file->uuid, $heldElsewhere, true)) {
                $file->delete();
            } else {
                $file->setCustomProperty(self::BLOCKS_PROPERTY, $others)->save();
            }
        }
    }

    #[Override]
    public function saveUploadedFiles(): void
    {
        parent::saveUploadedFiles();

        $block = $this->blockIdentity();
        $record = $this->getRecord();

        if ($block === null || ! $record instanceof HasMedia) {
            return;
        }

        // New uploads are now stored files, so one pass names the block on everything it holds.
        $record->unsetRelation('media');
        $held = $this->heldFiles($this->getRawState());

        foreach ($record->getMedia($this->getCollection() ?? 'default') as $file) {
            $blocks = $this->blocksShowing($file);

            if (in_array($file->uuid, $held, true) && ! in_array($block, $blocks, true)) {
                $file->setCustomProperty(self::BLOCKS_PROPERTY, [...$blocks, $block])->save();
            }
        }
    }

    /** "Any image" would let a phone photo in HEIC finish its upload, and fail when the form is saved. */
    #[Override]
    public function image(): static
    {
        return $this->acceptedFileTypes(LibraryUploadRule::PICTURE_TYPES)
            ->validationMessages([
                // A form can still ask for a video or fewer kinds of picture, and then this advice is wrong.
                'mimetypes' => static fn (self $component): ?string => $component->getAcceptedFileTypes() === LibraryUploadRule::PICTURE_TYPES
                    ? (string) __('capell-admin::media.upload_picture_types')
                    : null,
            ]);
    }

    /** @return list<string> */
    #[Override]
    public function getOriginalFilePaths(): array
    {
        $paths = ResolveAdminUploadOriginalPathsAction::run($this);
        $state = $this->getRawState();
        $named = array_filter(is_array($state) ? $state : [], is_string(...));
        $record = $this->getRecord();

        if (! $record instanceof Model || array_diff($named, $paths) === []) {
            return $paths;
        }

        // A block in a translation is checked again once its new photo is stored, against files read before that.
        $record->unsetRelation('media');

        return ResolveAdminUploadOriginalPathsAction::run($this);
    }

    /** @return list<string> the files the record has for this box now */
    public function storedFiles(): array
    {
        return array_keys($this->storedFileNames());
    }

    /** @return array<string, string> the names of those files, by the key each has in the box */
    public function storedFileNames(): array
    {
        return $this->getScopedMedia()->mapWithKeys(static fn (Media $media): array => [strtolower((string) $media->uuid) => $media->name])->all();
    }

    /**
     * @param  Collection<int, Media>  $media
     * @return Collection<int, Media>
     */
    private function blockMedia(Collection $media): Collection
    {
        $block = $this->blockIdentity();

        if ($block === null) {
            return $media;
        }

        $own = $media->filter(fn (Media $file): bool => in_array($block, $this->blocksShowing($file), true));
        $shown = $own->isEmpty() ? $media->filter(fn (Media $file): bool => $this->blocksShowing($file) === []) : $own;
        // A duplicated block holds the files of the block it was copied from.
        $held = $this->heldFiles($this->getRawState());

        // A media record can be called like a function, so it is looked up by its number.
        return $media->filter(fn (Media $file): bool => $shown->contains('uuid', $file->uuid) || in_array($file->uuid, $held, true));
    }

    private function blockIdentity(): ?string
    {
        $block = $this->blockIdentity instanceof Closure ? $this->evaluate($this->blockIdentity) : null;

        return is_string($block) && $block !== '' ? $block : null;
    }

    /** @return list<string> */
    private function blocksShowing(Media $file): array
    {
        return array_values(array_filter(Arr::wrap($file->getCustomProperty(self::BLOCKS_PROPERTY)), is_string(...)));
    }

    /** @return list<string> the stored files named anywhere in a piece of form state */
    private function heldFiles(mixed $state): array
    {
        return array_values(array_filter(Arr::flatten(Arr::wrap($state)), is_string(...)));
    }
}
