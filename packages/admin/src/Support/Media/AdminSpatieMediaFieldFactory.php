<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Media;

use Capell\Admin\Contracts\Media\AdminMediaFieldFactory;
use Capell\Admin\Filament\Components\Forms\SpatieMediaLibraryFileUpload;
use Capell\Core\Contracts\Media\MediaUploadConfigurationFactory;
use Capell\Core\Contracts\Media\MediaUploadMetadataResolver;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

/**
 * Admin-owned Filament adapter for Core's neutral media configuration.
 *
 * Adds admin-side concerns that core must not know about: the translated
 * label (capell-admin translation namespace) and the runtime max upload size.
 */
final class AdminSpatieMediaFieldFactory implements AdminMediaFieldFactory
{
    public function __construct(
        private readonly MediaUploadConfigurationFactory $configurations,
        private readonly MediaUploadMetadataResolver $metadata,
    ) {}

    public function make(string $name): SpatieMediaLibraryFileUpload
    {
        $configuration = $this->configurations->make($name);

        return SpatieMediaLibraryFileUpload::make($configuration->name)
            ->collection($configuration->collection)
            ->responsiveImages()
            ->conversion($configuration->conversion)
            // The grid draws each picture a third as wide as its box. Beside a page that is too narrow for the buttons
            // on it, and the pencil lies over the cross. One picture takes the whole width.
            ->panelLayout(static fn (SpatieMediaLibraryFileUpload $component): string => $component->isMultiple() ? $configuration->panelLayout : 'compact')
            ->imageEditor()
            ->imageEditorMode($configuration->imageEditorMode)
            ->imageEditorAspectRatioOptions($configuration->aspectRatioOptions)
            ->disk($configuration->disk)
            ->image()
            ->rule(new LibraryUploadRule)
            ->customProperties($this->size(...))
            ->label(__('capell-admin::form.image'))
            ->maxSize(LibraryUploadRule::maximumKilobytes())
            ->helperText(__('capell-admin::media.upload_file_limit', ['limit' => LibraryUploadRule::maximumSize()]));
    }

    /** @return array<string, int> Empty for a drawing or a video: PHP cannot open those, and they save without a size. */
    private function size(TemporaryUploadedFile $file): array
    {
        try {
            return $this->metadata->resolve($file->getRealPath());
        } catch (Throwable) {
            return [];
        }
    }
}
