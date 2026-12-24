<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Media\Pages;

use Capell\Admin\Actions\Media\DescribeMediaReviewAction;
use Capell\Admin\Actions\Media\UpdateMediaAction;
use Capell\Admin\Contracts\Extenders\MediaEditActionExtender;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Exceptions\MediaDerivativesFailedException;
use Capell\Admin\Filament\Concerns\HasConfigurableFormActionPosition;
use Capell\Admin\Filament\Concerns\HasPrimaryHeaderAction;
use Capell\Admin\Filament\Concerns\SavesAllOrNothing;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Filament\RawState;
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
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Slider;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Override;

/**
 * @property Media $record
 */
class EditMedia extends EditRecord
{
    use HasConfigurableFormActionPosition;
    use HasPrimaryHeaderAction;
    use SavesAllOrNothing;

    /** Whether the tracked usage list shows every permitted reference instead of the first few. */
    public bool $showAllMediaUsage = false;

    /** Asked for every field of the form, so it is worked out once for each request. */
    protected ?bool $opensForReading = null;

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
        /** @var view-string $summaryView */
        $summaryView = 'capell-admin::filament.resources.media.edit-summary';
        /** @var view-string $usageView */
        $usageView = 'capell-admin::filament.resources.media.usage';

        return $schema
            ->columns(1)
            ->disabled(fn (): bool => $this->opensForReading())
            ->components([
                Section::make()
                    ->schema([
                        Grid::make(['default' => 1, 'md' => 2])
                            ->schema([
                                View::make($summaryView),
                                Grid::make(1)
                                    ->schema([
                                        TextInput::make('name')
                                            ->label(__('capell-admin::form.name'))
                                            ->required()
                                            ->maxLength(255),
                                        TextInput::make('primary.meta.alt')
                                            ->label(__('capell-admin::media.alt_text'))
                                            ->helperText(__('capell-admin::media.alt_text_helper'))
                                            ->visible(fn (): bool => $this->record->isImage())
                                            ->required(fn (Get $get): bool => $this->record->isImage()
                                                && ! (bool) $get('primary.meta.decorative')
                                                && $this->shouldSaveLocalizedMetadata([...RawState::array($get('primary')), 'language_id' => $this->primaryLanguageId()]))
                                            ->maxLength(255),
                                        $this->externalVideoField(),
                                    ]),
                            ]),
                    ]),
                Section::make(__('capell-admin::media.usage_heading'))
                    ->schema([
                        View::make($usageView)
                            ->columnSpanFull(),
                    ]),
                Section::make(__('capell-admin::media.more'))
                    ->collapsible()
                    ->collapsed()
                    ->schema($this->moreSchema()),
            ]);
    }

    /** The notice above the form of somebody who can look at this file but not change it. */
    #[Override]
    public function content(Schema $schema): Schema
    {
        $schema = parent::content($schema);

        if (! $this->opensForReading()) {
            return $schema;
        }

        return $schema->components([
            Callout::make(__('capell-admin::media.review_title'))
                ->description($this->reviewNotice())
                ->icon(Heroicon::OutlinedEye)
                ->color('info')
                ->extraAttributes(['role' => 'status', 'data-capell-media-read-only' => true]),
            ...$schema->getComponents(withActions: false, withHidden: true),
        ]);
    }

    #[Override]
    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        if ($this->opensForReading()) {
            Notification::make('media-change-needs-review')
                ->warning()
                ->title(__('capell-admin::media.review_title'))
                ->body($this->reviewNotice())
                ->send();

            return;
        }

        parent::save($shouldRedirect, $shouldSendSavedNotification);
    }

    /**
     * Whether visitors see this file, or will, on something this person may not publish. The file then opens for
     * reading, so nobody types words that cannot be saved.
     */
    public function opensForReading(): bool
    {
        return $this->opensForReading ??= Gate::allows('awaitsPublisher', $this->record) && Gate::denies('update', $this->record);
    }

    public function showAllUsage(): void
    {
        $this->showAllMediaUsage = true;
    }

    /**
     * Everything other than the preview, name and alt text: the main-language title, caption and credit,
     * other languages, cropping and the impact list.
     *
     * @return array<int, mixed>
     */
    protected function moreSchema(): array
    {
        /** @var view-string $impactPreviewView */
        $impactPreviewView = 'capell-admin::filament.resources.media.impact-preview';

        return [
            Grid::make(2)
                ->schema([
                    TextInput::make('primary.title')
                        ->label(__('capell-admin::media.media_title'))
                        ->maxLength(255),
                    TextInput::make('primary.meta.credit')
                        ->label(__('capell-admin::media.credit'))
                        ->maxLength(255),
                    Textarea::make('primary.meta.caption')
                        ->label(__('capell-admin::media.caption'))
                        ->helperText(__('capell-admin::media.caption_helper'))
                        ->rows(2)
                        ->columnSpanFull(),
                    Toggle::make('primary.meta.decorative')
                        ->label(__('capell-admin::media.decorative'))
                        ->visible(fn (): bool => $this->record->isImage())
                        ->live()
                        ->helperText(__('capell-admin::media.decorative_helper'))
                        ->columnSpanFull(),
                ]),
            Section::make(__('capell-admin::media.localized_metadata_heading'))
                ->description(__('capell-admin::media.localized_metadata_description'))
                ->visible(fn (): bool => Language::query()->count() > 1)
                ->schema([$this->otherLanguagesRepeater()]),
            ...$this->cropSchema(),
            Section::make(__('capell-admin::media.impact_preview'))
                ->description(__('capell-admin::media.impact_preview_description'))
                ->schema([
                    View::make($impactPreviewView)
                        ->columnSpanFull(),
                ]),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    protected function cropSchema(): array
    {
        if (! resolve(BackendResolver::class)->isSpatie() || ! $this->record->isImage()) {
            return [];
        }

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
                                ->live(debounce: 150),
                            Slider::make('focal_point_y')
                                ->label(__('capell-admin::media.focal_point_y'))
                                ->range(0, 100)
                                ->step(1)
                                ->tooltips()
                                ->live(debounce: 150),
                        ]),
                    CheckboxList::make('crop_presets')
                        ->label(__('capell-admin::media.crop_presets'))
                        ->helperText(__('capell-admin::media.crop_presets_helper'))
                        ->options(fn (MediaCropPresetRepository $cropPresets): array => $cropPresets->options())
                        ->columns(['default' => 1, 'md' => 2])
                        ->bulkToggleable(),
                ]),
        ];
    }

    /** Uploaded files keep their file identity; only a linked video has a link to change. */
    protected function externalVideoField(): TextInput
    {
        return TextInput::make('external_video_url')
            ->label(__('capell-admin::media.external_video_url'))
            ->helperText(__('capell-admin::media.external_video_url_helper'))
            ->placeholder(__('capell-admin::media.external_video_url_placeholder'))
            ->visible(fn (): bool => ! $this->record->isFileBacked())
            ->required()
            ->maxLength(2048)
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                $this->externalVideoUrlRule($value, $fail);
            });
    }

    /** Details in languages other than the main one, which is edited at the top of the page. */
    protected function otherLanguagesRepeater(): Repeater
    {
        return Repeater::make('translations')
            ->hiddenLabel()
            ->schema([
                Select::make('language_id')
                    ->label(__('capell-admin::form.language'))
                    ->options(fn (): array => Language::query()
                        ->whereKeyNot($this->primaryLanguageId() ?? 0)
                        ->ordered()
                        ->pluck('name', 'id')
                        ->all())
                    ->required()
                    ->searchable()
                    ->preload()
                    ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                TextInput::make('title')
                    ->label(__('capell-admin::media.media_title'))
                    ->maxLength(255),
                TextInput::make('meta.alt')
                    ->label(__('capell-admin::media.alt_text'))
                    ->visible(fn (): bool => $this->record->isImage())
                    ->required(fn (Get $get): bool => $this->record->isImage()
                        && ! (bool) $get('meta.decorative')
                        && $this->shouldSaveLocalizedMetadata($get->array('')))
                    ->maxLength(255),
                Textarea::make('meta.caption')
                    ->label(__('capell-admin::media.caption'))
                    ->rows(2)
                    ->columnSpanFull(),
                TextInput::make('meta.credit')
                    ->label(__('capell-admin::media.credit'))
                    ->maxLength(255),
                Toggle::make('meta.decorative')
                    ->label(__('capell-admin::media.decorative'))
                    ->visible(fn (): bool => $this->record->isImage())
                    ->live(),
            ])
            ->columns(2)
            ->defaultItems(0)
            ->mutateDehydratedStateUsing(fn (Repeater $component, ?array $state): array => array_values(array_filter(
                $component->dehydrateItems($state),
                $this->shouldSaveLocalizedMetadata(...),
            )))
            ->addActionLabel(__('capell-admin::media.add_locale_metadata'))
            ->columnSpanFull();
    }

    /** A person who can only read the file is let in to read it; every change is still refused where it is made. */
    #[Override]
    protected function authorizeAccess(): void
    {
        if (! $this->opensForReading()) {
            parent::authorizeAccess();
        }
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
        $primaryLanguageId = $this->primaryLanguageId();
        $rows = $this->translationsQuery()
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
            ]);

        // The main language is edited at the top of the page; other languages sit under More.
        $data['primary'] = $rows->firstWhere('language_id', $primaryLanguageId) ?? [
            'language_id' => $primaryLanguageId,
            'title' => null,
            'meta' => ['alt' => null, 'caption' => null, 'credit' => null, 'decorative' => false],
        ];
        $data['translations'] = $rows
            ->reject(fn (array $row): bool => $row['language_id'] === $primaryLanguageId)
            ->values()
            ->all();

        $data['external_video_url'] = $this->record->externalVideo()?->url;

        return $data;
    }

    #[Override]
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $primary = RawState::array($data['primary'] ?? []);
        $primary['language_id'] = $this->primaryLanguageId();
        $others = is_array($data['translations'] ?? null) ? array_values($data['translations']) : [];

        // A main-language row nobody touched must not create a translation or block unrelated edits.
        $data['translations'] = $primary['language_id'] !== null && $this->shouldSaveLocalizedMetadata($primary)
            ? [$primary, ...$others]
            : $others;
        unset($data['primary']);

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
        if ($this->opensForReading()) {
            return [];
        }

        return [
            ...collect(app()->tagged(MediaEditActionExtender::TAG))
                ->flatMap(fn (MediaEditActionExtender $extender): array => $extender->getHeaderActions($this))
                ->all(),
        ];
    }

    protected function getPositionedFormActions(): array
    {
        return [
            ...($this->opensForReading() ? [] : [$this->getSaveFormAction()]),
            $this->getCancelFormAction(),
        ];
    }

    /** @return array<int, mixed> */
    protected function getPositionedHeaderFormActions(): array
    {
        return [
            ...($this->opensForReading() ? [] : [
                $this->getSaveFormAction()
                    ->submit(null)
                    ->action(function (): void {
                        $this->save();
                    }),
            ]),
            $this->getCancelFormAction(),
        ];
    }

    private function reviewNotice(): string
    {
        return DescribeMediaReviewAction::run($this->record, auth()->user()) ?? (string) __('capell-admin::media.review_body');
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

    private function primaryLanguageId(): ?int
    {
        $languageId = Language::query()->orderByDesc('default')->ordered()->value('id');

        return $languageId === null ? null : (int) $languageId;
    }
}
