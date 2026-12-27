<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Admin\Support\Enums\EnumPresentationRegistry;
use Capell\Admin\Support\Media\LibraryUploadRule;
use Capell\Core\Enums\ImageSourceType;
use Capell\Core\Settings\CoreSettings;
use Capell\Core\Support\Media\ImageSourcePolicyResolver;
use Capell\Core\Support\Media\ImageSourcePresets;
use Capell\Core\Support\Media\ImageUrlPolicy;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Image;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
use Override;
use Throwable;

class ImageSourcePicker extends Group
{
    /**
     * Change opens the file box of the picture it stands under, where there is one. It has to happen while the browser
     * still counts the click: it opens no file box for an answer from the server that comes later. A click that comes
     * before the upload box has loaded waits for it, as long as the browser counts it.
     */
    protected const string OPEN_FILE_BOX = <<<'JS'
        const picker = $el.closest('[data-image-source-picker]')
        const shown = (selector) => [...(picker?.querySelectorAll(selector) ?? [])].find((element) => element.offsetParent !== null)
        const open = () => {
            const box = shown('.filepond--root')
            if (box) box.querySelector('input[type=file]')?.click()
            else if (shown('[x-load] input[type=file]') && navigator.userActivation?.isActive) setTimeout(open, 50)
        }
        open()
        JS;

    protected string $mediaName = 'image';

    protected string $sourceStatePath = 'image_source';

    /** @var list<ImageSourceType> */
    protected array $allowedSources = [];

    protected string $defaultSource = 'auto';

    protected bool $isCompact = false;

    protected bool $mediaFieldOnlyUploads = false;

    #[Override]
    public static function make(array|Closure|string $schema = []): static
    {
        $component = resolve(static::class, ['schema' => []]);

        if (is_string($schema)) {
            $component->mediaName = $schema;
            $component->sourceStatePath = $schema . '_source';
        } else {
            $component->schema($schema);
        }

        $component->configure();
        $component->allowedSources(resolve(ImageSourcePolicyResolver::class)->allowedSources());
        $component->rebuildImageSourceSchema();

        return $component;
    }

    public function sourceStatePath(string $path): static
    {
        $this->sourceStatePath = $path;
        $this->rebuildImageSourceSchema();

        return $this;
    }

    /**
     * @param  list<ImageSourceType|string>|string|ImageSourceType|null  $sources
     */
    public function allowedSources(string|array|ImageSourceType|null $sources): static
    {
        $this->allowedSources = ImageSourcePresets::resolve($sources);
        $this->rebuildImageSourceSchema();

        return $this;
    }

    /**
     * @param  list<ImageSourceType|string>|string|ImageSourceType|null  $schemaSources
     * @param  list<ImageSourceType|string>|string|ImageSourceType|null  $blueprintSources
     */
    public function imageSourcePolicy(
        string|array|ImageSourceType|null $schemaSources = null,
        string|array|ImageSourceType|null $blueprintSources = null,
    ): static {
        $this->allowedSources = resolve(ImageSourcePolicyResolver::class)->allowedSources(
            schemaSources: $schemaSources,
            blueprintSources: $blueprintSources,
        );
        $this->rebuildImageSourceSchema();

        return $this;
    }

    public function defaultSource(string|ImageSourceType|null $source): static
    {
        $this->defaultSource = $source instanceof ImageSourceType ? $source->value : ($source ?? 'auto');
        $this->rebuildImageSourceSchema();

        return $this;
    }

    /**
     * A narrow sidebar version: Add image until there is one, the source choice
     * only after it is clicked, and once an image is set just its preview with
     * Change and Remove. Change opens the file box at once.
     */
    public function compact(bool $condition = true): static
    {
        $this->isCompact = $condition;
        $this->extraAttributes(['data-image-source-picker' => $condition], merge: true);
        $this->rebuildImageSourceSchema();

        return $this;
    }

    public function hiddenLabel(bool $condition = true): static
    {
        return $this;
    }

    protected static function selectedSourceStoresMedia(string $source): bool
    {
        return ImageSourceType::tryFrom($source)?->storesMediaRelation() ?? false;
    }

    protected function rebuildImageSourceSchema(): void
    {
        if ($this->allowedSources === []) {
            return;
        }

        $typePath = $this->sourceStatePath . '.type';
        $urlPath = $this->sourceStatePath . '.url';
        $uploadPath = $this->sourceStatePath . '.path';
        $allowedValues = array_map(static fn (ImageSourceType $source): string => $source->value, $this->allowedSources);
        $defaultSource = $this->resolveDefaultSource($allowedValues);

        $mediaField = MediaLibraryFileUpload::make($this->mediaName)
            ->visibleJs($this->sourceVisibilityJs($typePath, ImageSourceType::Media, $defaultSource))
            ->saved(static fn (Get $get): bool => self::selectedSourceStoresMedia((string) ($get($typePath) ?? $defaultSource)))
            ->columnSpanFull();

        // ID-based adapters persist a reference beside the source descriptor
        // (e.g. meta.image_id). Relationship-backed uploaders keep their state.
        if ($mediaField->getName() === $this->mediaName . '_id') {
            $prefix = str_contains($this->sourceStatePath, '.')
                ? Str::beforeLast($this->sourceStatePath, '.') . '.'
                : '';

            $mediaField->statePath($prefix . $mediaField->getName())
                // Without this the label is built from the field name and reads "Image id".
                ->label(Str::headline($this->mediaName));
        }

        // Core's own media field only uploads. A package can bind one that also lets people pick from Media.
        $this->mediaFieldOnlyUploads = $mediaField instanceof BaseFileUpload;

        $fields = [
            $this->sourceSelector($typePath, $defaultSource),
            TextInput::make($urlPath)
                ->label(__('capell-admin::form.image_source_url'))
                ->placeholder('https://images.unsplash.com/photo-1497366754035-f200968a6e72')
                ->visibleJs($this->sourceVisibilityJs($typePath, ImageSourceType::Url, $defaultSource))
                ->dehydrated(static fn (Get $get): bool => ($get($typePath) ?? $defaultSource) === ImageSourceType::Url->value)
                ->rules([
                    static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                        if (blank($value)) {
                            return;
                        }

                        if (! resolve(ImageUrlPolicy::class)->allows((string) $value)) {
                            $fail(__('capell-admin::form.image_source_url_invalid'));
                        }
                    },
                ])
                ->columnSpanFull(),
            FileUpload::make($uploadPath)
                ->label(__('capell-admin::form.image_source_upload'))
                ->acceptedFileTypes(LibraryUploadRule::PICTURE_TYPES)
                ->validationMessages(['mimetypes' => __('capell-admin::media.upload_picture_types')])
                // This file is served from the site origin, so an SVG must be a static drawing.
                ->rule(new LibraryUploadRule)
                ->maxSize(LibraryUploadRule::maximumKilobytes())
                ->helperText(__('capell-admin::media.upload_file_limit', ['limit' => LibraryUploadRule::maximumSize()]))
                ->disk('public')
                ->directory('capell/image-sources')
                ->visibility('public')
                ->visibleJs($this->sourceVisibilityJs($typePath, ImageSourceType::Upload, $defaultSource))
                ->dehydrated(static fn (Get $get): bool => ($get($typePath) ?? $defaultSource) === ImageSourceType::Upload->value)
                ->columnSpanFull(),
            $mediaField,
        ];

        $this
            ->columns(1)
            ->columnSpanFull()
            ->schema($this->isCompact
                ? $this->compactSchema($fields, $typePath, $urlPath, $uploadPath, $this->mediaStatePath($mediaField), $defaultSource)
                : $fields);
    }

    /**
     * @param  array<int, Field>  $fields
     * @return array<int, mixed>
     */
    protected function compactSchema(array $fields, string $typePath, string $urlPath, string $uploadPath, string $mediaPath, string $defaultSource): array
    {
        $choosingPath = $this->sourceStatePath . '_choosing';
        $hasImage = (static fn (Get $get): bool => match ((string) ($get($typePath) ?? $defaultSource)) {
            ImageSourceType::Url->value => filled($get($urlPath)),
            ImageSourceType::Upload->value => filled($get($uploadPath)),
            default => filled($get($mediaPath)),
        });
        $isChoosing = static fn (Get $get): bool => (bool) $get($choosingPath);

        [$selector, $urlField, $uploadField, $mediaField] = $fields;

        // The source choice and an empty input show only while choosing. A set
        // upload or library image keeps its own preview, so it stays visible.
        $selector->visible($isChoosing);
        $urlField->visible($isChoosing);
        $uploadField->visible(static fn (Get $get): bool => $isChoosing($get) || $hasImage($get));
        $mediaField->visible(static fn (Get $get): bool => $isChoosing($get) || $hasImage($get));

        // Hidden while not choosing, but still saved, so Remove clears the image.
        $selector->dehydratedWhenHidden();
        $urlField->dehydratedWhenHidden();
        $uploadField->dehydratedWhenHidden();
        $mediaField->dehydratedWhenHidden()->saveRelationshipsWhenHidden();

        return [
            Hidden::make($choosingPath)
                ->default(false)
                ->dehydrated(false),
            Image::make(
                static fn (Get $get): string => (string) $get($urlPath),
                __('capell-admin::form.image'),
            )
                ->imageHeight('6rem')
                ->visible(static fn (Get $get): bool => ! $isChoosing($get) && $hasImage($get)
                    && ($get($typePath) ?? $defaultSource) === ImageSourceType::Url->value),
            $selector,
            $urlField,
            $uploadField,
            $mediaField,
            Actions::make([
                Action::make('addImage')
                    ->label(__('capell-admin::button.add_image'))
                    ->icon(Heroicon::OutlinedPhoto)
                    ->color('gray')
                    ->size('sm')
                    ->visible(static fn (Get $get): bool => ! $isChoosing($get) && ! $hasImage($get))
                    ->action(static fn (Set $set): mixed => $set($choosingPath, true)),
                Action::make('changeImage')
                    ->label(__('capell-admin::button.change'))
                    ->link()
                    ->size('sm')
                    ->visible(static fn (Get $get): bool => ! $isChoosing($get) && $hasImage($get))
                    // Filament keeps `x-on:click` for itself, and drops one that is given here.
                    ->extraAttributes(['x-on:click.capture' => self::OPEN_FILE_BOX])
                    ->action(static fn (Set $set): mixed => $set($choosingPath, true)),
                Action::make('cancelImage')
                    ->label(__('capell-admin::button.cancel'))
                    ->link()
                    ->color('gray')
                    ->size('sm')
                    ->visible($isChoosing)
                    ->action(static fn (Set $set): mixed => $set($choosingPath, false)),
                Action::make('removeImage')
                    ->label(__('capell-admin::button.remove'))
                    ->link()
                    ->color('danger')
                    ->size('sm')
                    ->visible($hasImage)
                    ->action(static function (Set $set) use ($urlPath, $uploadPath, $mediaPath, $choosingPath): void {
                        $set($urlPath, null);
                        $set($uploadPath, null);
                        $set($mediaPath, null);
                        $set($choosingPath, false);
                    }),
            ])->key($this->sourceStatePath . '-image-actions'),
        ];
    }

    /** The media field's state path, relative to this picker. */
    protected function mediaStatePath(Field $mediaField): string
    {
        if ($mediaField->getName() === $this->mediaName . '_id') {
            $prefix = str_contains($this->sourceStatePath, '.')
                ? Str::beforeLast($this->sourceStatePath, '.') . '.'
                : '';

            return $prefix . $mediaField->getName();
        }

        return $mediaField->getName();
    }

    protected function sourceSelector(string $typePath, string $defaultSource): Field
    {
        if (count($this->allowedSources) === 1) {
            return Hidden::make($typePath)
                ->default($defaultSource);
        }

        // A select stays on one line in a narrow sidebar, where grouped buttons wrap.
        return Select::make($typePath)
            ->label(__('capell-admin::form.image_source_type'))
            ->options($this->sourceOptions())
            ->default($defaultSource)
            ->formatStateUsing(static fn (?string $state): string => $state ?? $defaultSource)
            ->selectablePlaceholder(false)
            ->native()
            ->columnSpanFull();
    }

    /**
     * Records saved before a source was chosen have no type yet; treat them as
     * the default source so an input is always visible instead of a bare choice.
     */
    protected function sourceVisibilityJs(string $typePath, ImageSourceType $source, string $defaultSource): string
    {
        return sprintf("(\$get('%s') ?? '%s') === '%s'", $typePath, $defaultSource, $source->value);
    }

    /**
     * @return array<string, string>
     */
    protected function sourceOptions(): array
    {
        // Library first: it is the usual choice, and the others are fallbacks.
        $order = [ImageSourceType::Media, ImageSourceType::Upload, ImageSourceType::Url];

        return collect($this->allowedSources)
            ->sortBy(static fn (ImageSourceType $source): int => in_array($source, $order, true) ? (int) array_search($source, $order, true) : count($order))
            ->mapWithKeys(fn (ImageSourceType $source): array => [$source->value => match ($source) {
                ImageSourceType::Media => $this->mediaFieldOnlyUploads
                    ? (string) __('capell-admin::media_usage.upload_photo')
                    : (string) __('capell-admin::form.image_source_option_media'),
                ImageSourceType::Upload => $this->mediaFieldOnlyUploads && in_array(ImageSourceType::Media, $this->allowedSources, true)
                    ? (string) __('capell-admin::media_usage.upload_file_only')
                    : (string) __('capell-admin::form.image_source_option_upload'),
                ImageSourceType::Url => (string) __('capell-admin::form.image_source_option_url'),
                default => resolve(EnumPresentationRegistry::class)->label($source),
            }])
            ->all();
    }

    /**
     * @param  list<string>  $allowedValues
     */
    protected function resolveDefaultSource(array $allowedValues): string
    {
        if (count($allowedValues) === 1) {
            return $allowedValues[0];
        }

        $candidate = $this->defaultSource;

        if ($candidate === 'auto') {
            try {
                $candidate = resolve(CoreSettings::class)->default_image_source;
            } catch (Throwable) {
                $candidate = ImageSourceType::Media->value;
            }
        }

        return in_array($candidate, $allowedValues, true) ? $candidate : $allowedValues[0];
    }
}
