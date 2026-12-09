<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Media\Pages;

use Capell\Admin\Actions\Media\UpdateMediaAction;
use Capell\Admin\Contracts\Extenders\MediaEditActionExtender;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Exceptions\MediaDerivativesFailedException;
use Capell\Admin\Filament\Concerns\HasConfigurableFormActionPosition;
use Capell\Admin\Filament\Concerns\HasPrimaryHeaderAction;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Filament\Resources\Media\Tables\MediaTable;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Media\MediaDisplay;
use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Enums\Media\ExternalVideoProvider;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Media\BackendResolver;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Core\Support\Media\MediaCropPresetRepository;
use Capell\Core\Support\Permissions\SiteAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Slider;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * @property Media $record
 */
class EditMedia extends EditRecord
{
    use HasConfigurableFormActionPosition;
    use HasPrimaryHeaderAction;

    /** Whether the tracked usage list shows every permitted reference instead of the first few. */
    public bool $showAllMediaUsage = false;

    /** @return class-string<MediaResource> */
    #[Override]
    public static function getResource(): string
    {
        /** @var class-string<MediaResource> $resource */
        $resource = AdminSurfaceLookup::resource(ResourceEnum::Media);

        return $resource;
    }

    #[Override]
    public function form(Schema $schema): Schema
    {
        $tabs = [];

        if (resolve(BackendResolver::class)->isSpatie()) {
            $tabs[] = Tab::make(__('capell-admin::media.tabs.crop'))
                ->icon('heroicon-o-arrows-pointing-out')
                ->schema($this->cropSchema());
        }

        $tabs[] = Tab::make(__('capell-admin::media.tabs.metadata'))
            ->icon('heroicon-o-language')
            ->schema($this->metadataSchema());

        return $schema
            ->columns(1)
            ->components([
                Tabs::make('media')
                    ->tabs($tabs)
                    ->columnSpanFull(),
            ]);
    }

    public function showAllUsage(): void
    {
        $this->showAllMediaUsage = true;
    }

    /**
     * @return array<int, mixed>
     */
    protected function cropSchema(): array
    {
        /** @var view-string $cropPreviewView */
        $cropPreviewView = 'capell-admin::filament.resources.media.crop-preview';

        return [
            Section::make(__('capell-admin::media.crop_heading'))
                ->description(__('capell-admin::media.crop_description'))
                ->schema([
                    View::make($cropPreviewView)
                        ->columnSpanFull(),
                    Grid::make(2)
                        ->schema([
                            Slider::make('focal_point_x')
                                ->label(__('capell-admin::media.focal_point_x'))
                                ->range(0, 100)
                                ->step(1)
                                ->tooltips()
                                ->live(debounce: 150)
                                ->disabled(fn (Media $record): bool => ! $record->isImage()),
                            Slider::make('focal_point_y')
                                ->label(__('capell-admin::media.focal_point_y'))
                                ->range(0, 100)
                                ->step(1)
                                ->tooltips()
                                ->live(debounce: 150)
                                ->disabled(fn (Media $record): bool => ! $record->isImage()),
                        ]),
                    CheckboxList::make('crop_presets')
                        ->label(__('capell-admin::media.crop_presets'))
                        ->helperText(__('capell-admin::media.crop_presets_helper'))
                        ->options(fn (MediaCropPresetRepository $cropPresets): array => $cropPresets->options())
                        ->columns(['default' => 1, 'md' => 2])
                        ->bulkToggleable()
                        ->disabled(fn (Media $record): bool => ! $record->isImage()),
                ]),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    protected function metadataSchema(): array
    {
        /** @var view-string $usageView */
        $usageView = 'capell-admin::filament.resources.media.usage';
        /** @var view-string $impactPreviewView */
        $impactPreviewView = 'capell-admin::filament.resources.media.impact-preview';

        return [
            Section::make(__('capell-admin::media.file_heading'))
                ->description(__('capell-admin::media.file_description'))
                ->schema([
                    Grid::make(2)
                        ->schema([
                            TextInput::make('name')
                                ->label(__('capell-admin::form.name'))
                                ->helperText(__('capell-admin::media.name_helper'))
                                ->required()
                                ->maxLength(255),
                            TextInput::make('file_name')
                                ->label(__('capell-admin::table.name'))
                                ->disabled()
                                ->dehydrated(false),
                            TextInput::make('mime_type')
                                ->label(__('capell-admin::table.file_type'))
                                ->disabled()
                                ->dehydrated(false),
                            TextInput::make('size')
                                ->label(__('capell-admin::table.size'))
                                ->integer()
                                ->disabled()
                                ->dehydrated(false),
                        ]),
                ]),
            Section::make(__('capell-admin::media.external_video_heading'))
                ->description(__('capell-admin::media.external_video_description'))
                // Uploaded files keep their file identity; videos are created as videos.
                ->visible(fn (): bool => ! $this->record->isFileBacked())
                ->schema([
                    TextInput::make('external_video_url')
                        ->label(__('capell-admin::media.external_video_url'))
                        ->helperText(__('capell-admin::media.external_video_url_helper'))
                        ->placeholder(__('capell-admin::media.external_video_url_placeholder'))
                        ->required()
                        ->maxLength(2048)
                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            $this->externalVideoUrlRule($value, $fail);
                        }),
                ]),
            Section::make(__('capell-admin::media.localized_metadata_heading'))
                ->description(__('capell-admin::media.localized_metadata_description'))
                ->schema([
                    Repeater::make('translations')
                        ->hiddenLabel()
                        ->schema([
                            Select::make('language_id')
                                ->label(__('capell-admin::form.language'))
                                ->options(fn (): array => Language::query()->ordered()->pluck('name', 'id')->all())
                                ->required()
                                ->searchable()
                                ->preload()
                                ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                            TextInput::make('title')
                                ->label(__('capell-admin::media.media_title'))
                                ->maxLength(255),
                            TextInput::make('meta.alt')
                                ->label(__('capell-admin::media.alt_text'))
                                ->helperText(__('capell-admin::media.alt_text_helper'))
                                ->visible(fn (): bool => $this->record->isImage())
                                ->required(fn (Get $get): bool => $this->record->isImage()
                                    && ! (bool) $get('meta.decorative')
                                    && $this->shouldSaveLocalizedMetadata($get->array('')))
                                ->maxLength(255),
                            Textarea::make('meta.caption')
                                ->label(__('capell-admin::media.caption'))
                                ->helperText(__('capell-admin::media.caption_helper'))
                                ->rows(2)
                                ->columnSpanFull(),
                            TextInput::make('meta.credit')
                                ->label(__('capell-admin::media.credit'))
                                ->maxLength(255),
                            Toggle::make('meta.decorative')
                                ->label(__('capell-admin::media.decorative'))
                                ->visible(fn (): bool => $this->record->isImage())
                                ->live()
                                ->helperText(__('capell-admin::media.decorative_helper')),
                        ])
                        ->columns(2)
                        ->defaultItems(0)
                        ->mutateDehydratedStateUsing(fn (Repeater $component, ?array $state): array => array_values(array_filter(
                            $component->dehydrateItems($state),
                            $this->shouldSaveLocalizedMetadata(...),
                        )))
                        ->addActionLabel(__('capell-admin::media.add_locale_metadata'))
                        ->columnSpanFull(),
                ]),
            Section::make(__('capell-admin::media.impact_preview'))
                ->description(__('capell-admin::media.impact_preview_description'))
                ->schema([
                    View::make($impactPreviewView)
                        ->columnSpanFull(),
                ]),
            Section::make(__('capell-admin::media.usage_heading'))
                ->description(__('capell-admin::media.usage_description'))
                ->schema([
                    View::make($usageView)
                        ->columnSpanFull(),
                ]),
        ];
    }

    #[Override]
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $focalPoint = $this->record->getFocalPoint();
        $cropPresetNames = $this->record->getCropPresetNames();

        $data['focal_point_x'] = $focalPoint['x'];
        $data['focal_point_y'] = $focalPoint['y'];
        // Only unset media falls back to every preset; an explicitly empty selection stays empty.
        $data['crop_presets'] = $this->record->hasCropPresetSelection()
            ? $cropPresetNames
            : resolve(MediaCropPresetRepository::class)->names();
        $data['translations'] = $this->translationsQuery()
            ->orderBy('language_id')
            ->get()
            ->map(fn (Translation $translation): array => [
                'language_id' => $translation->language_id,
                'title' => $translation->title,
                'meta' => [
                    'alt' => $translation->meta['alt'] ?? null,
                    'caption' => $translation->meta['caption'] ?? null,
                    'credit' => $translation->meta['credit'] ?? null,
                    'decorative' => (bool) ($translation->meta['decorative'] ?? false),
                ],
            ])
            ->values()
            ->all();

        // Uploaded media has no translations yet; expose the fields without requiring an add action first.
        if ($data['translations'] === []) {
            $languageId = Language::query()->orderByDesc('default')->ordered()->value('id');

            if ($languageId !== null) {
                $data['translations'] = [[
                    'language_id' => $languageId,
                    'title' => null,
                    'meta' => ['alt' => null, 'caption' => null, 'credit' => null, 'decorative' => false],
                ]];
            }
        }

        $data['external_video_url'] = $this->record->externalVideo()?->url;
        $data['mime_type'] = MediaDisplay::typeLabel($this->record);
        $data['file_name'] = MediaDisplay::fileName($this->record);

        return $data;
    }

    #[Override]
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Media $record */
        try {
            return UpdateMediaAction::run($record, $data);
        } catch (MediaDerivativesFailedException $mediaDerivativesFailedException) {
            Notification::make()
                ->title(__('capell-admin::media.save_failed'))
                ->body($mediaDerivativesFailedException->getMessage())
                ->danger()
                ->persistent()
                ->send();

            throw (new Halt)->rollBackDatabaseTransaction();
        }
    }

    #[Override]
    protected function getActions(): array
    {
        return $this->getBaseHeaderActions();
    }

    /** @return array<int, mixed> */
    protected function getBaseHeaderActions(): array
    {
        return [
            Action::make('open-owner')
                ->label(__('capell-admin::media.open_owner'))
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->url(fn (): ?string => $this->ownerUrl())
                ->visible(fn (): bool => $this->ownerUrl() !== null),
            ...collect(app()->tagged(MediaEditActionExtender::TAG))
                ->flatMap(fn (MediaEditActionExtender $extender): array => $extender->getHeaderActions($this))
                ->all(),
        ];
    }

    protected function getPositionedFormActions(): array
    {
        return [
            $this->getSaveFormAction(),
            $this->getCancelFormAction(),
        ];
    }

    /** @return array<int, mixed> */
    protected function getPositionedHeaderFormActions(): array
    {
        return [
            $this->getSaveFormAction()
                ->submit(null)
                ->action(function (): void {
                    $this->save();
                }),
            $this->getCancelFormAction(),
        ];
    }

    /** @param array<array-key, mixed> $data */
    private function shouldSaveLocalizedMetadata(array $data): bool
    {
        // An untouched initial row must not create a translation or block unrelated file edits.
        if ($this->translationsQuery()->where('language_id', (int) ($data['language_id'] ?? 0))->exists()) {
            return true;
        }

        if (filled($data['title'] ?? null)) {
            return true;
        }

        if (filled(data_get($data, 'meta.alt'))) {
            return true;
        }

        if (filled(data_get($data, 'meta.caption'))) {
            return true;
        }

        if (filled(data_get($data, 'meta.credit'))) {
            return true;
        }

        return (bool) data_get($data, 'meta.decorative', false);
    }

    /** @return Builder<Translation> */
    private function translationsQuery(): Builder
    {
        return SiteAccess::current()->scope($this->record->translations()->getQuery());
    }

    /** The pasted link must be a video link of the provider this item already uses. */
    private function externalVideoUrlRule(mixed $value, Closure $fail): void
    {
        $value = trim(is_string($value) ? $value : '');

        if ($value === '' || $value === $this->record->externalVideo()?->url) {
            return;
        }

        $video = ExternalVideoUrl::parse($value);

        if (! $video instanceof ExternalVideoData) {
            $fail(__('capell-admin::media.external_video_invalid'));

            return;
        }

        $current = $this->record->externalVideoProvider();

        if ($current instanceof ExternalVideoProvider && ExternalVideoProvider::fromStored($video->provider) !== $current) {
            $fail(MediaDisplay::providerMismatchMessage($current));
        }
    }

    private function ownerUrl(): ?string
    {
        return MediaTable::getOwnerUrl($this->record);
    }
}
