<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Admin\Actions\Media\ResolveAdminUploadOriginalPathsAction;
use Capell\Admin\Filament\Components\Forms\Concerns\ShowsUploadsFromDrafts;
use Capell\Admin\Support\Media\LibraryUploadRule;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload as FilamentSpatieMediaLibraryFileUpload;
use Illuminate\Database\Eloquent\Model;
use Override;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class SpatieMediaLibraryFileUpload extends FilamentSpatieMediaLibraryFileUpload
{
    use ShowsUploadsFromDrafts;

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
}
