<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Media\Pages;

use Capell\Admin\Actions\Media\ApplyMediaBatchMetadataAction;
use Capell\Admin\Actions\Media\CreateExternalVideoMediaAction;
use Capell\Admin\Actions\Media\UploadSiteMediaAction;
use Capell\Admin\Data\Media\MediaUploadBatchData;
use Capell\Admin\Data\Media\MediaUploadFileData;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\TableLayoutEnum;
use Capell\Admin\Filament\Components\Forms\FileUpload;
use Capell\Admin\Filament\Concerns\HasPrimaryHeaderAction;
use Capell\Admin\Filament\Concerns\RemembersTableLayout;
use Capell\Admin\Filament\Contracts\HasTableLayoutPreference;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Filament\RawState;
use Capell\Admin\Support\Media\LibraryUploadRule;
use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Core\Support\Media\VideoFileUrl;
use Capell\Core\Support\Permissions\SiteAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Override;
use Throwable;

class ListMedia extends ListRecords implements HasTableLayoutPreference
{
    use HasPrimaryHeaderAction;
    use RemembersTableLayout;

    #[Locked]
    public ?string $uploadBatchId = null;

    /** The site picked in the admin header when the page opened; null while viewing all sites. */
    #[Locked]
    public ?int $currentSiteId = null;

    /** @var array<int, TemporaryUploadedFile> Files dropped onto the page, uploaded to the current site at once. */
    public array $droppedFiles = [];

    private ?string $submissionBatchId = null;

    /** @return class-string<MediaResource> */
    #[Override]
    public static function getResource(): string
    {
        /** @var class-string<MediaResource> $resource */
        $resource = AdminSurfaceLookup::resource(ResourceEnum::Media);

        return $resource;
    }

    #[Override]
    public function mount(): void
    {
        parent::mount();

        $this->currentSiteId = $this->resolveCurrentSiteId();
    }

    public function canDropUpload(): bool
    {
        return $this->currentSiteId !== null && static::getResource()::canCreate();
    }

    public function currentSiteName(): ?string
    {
        return $this->currentSite()?->name;
    }

    /** Files dropped anywhere on the page go straight to the current site, without the upload window. */
    public function uploadDroppedFiles(): void
    {
        abort_unless(static::getResource()::canCreate(), 403);
        $site = $this->currentSite();
        abort_unless($site instanceof Site, 403);

        $this->validate([
            'droppedFiles' => ['required', 'array', 'max:50'],
            'droppedFiles.*' => ['file'],
        ]);

        $files = array_values(array_filter($this->droppedFiles, fn (mixed $file): bool => $file instanceof TemporaryUploadedFile));
        $this->droppedFiles = [];
        $uploader = UploadSiteMediaAction::make();

        try {
            $batch = $uploader->prepareFormSubmission($site, $files);
        } catch (ValidationException $validationException) {
            Notification::make()
                ->title(__('capell-admin::media.upload_drop_failed'))
                ->body(collect($validationException->errors())->flatten()->first())
                ->danger()
                ->send();

            return;
        }

        $this->uploadBatchId = $batch->id;

        foreach ($files as $file) {
            try {
                $uploader->storeTemporaryUpload($batch->id, $file);
            } catch (Throwable $throwable) {
                // The batch records the failed file; the retry below reports it with the rest.
                report($throwable);
            }
        }

        $this->retryUploadFiles();
    }

    /** The browser or the server stopped the files on their way here; nearly always one is too large. */
    public function reportFailedDrop(): void
    {
        abort_unless(static::getResource()::canCreate(), 403);

        Notification::make()
            ->title(__('capell-admin::media.upload_drop_failed'))
            ->body(__('capell-admin::media.upload_drop_failed_body', ['limit' => LibraryUploadRule::maximumSize()]))
            ->danger()
            ->send();
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        /** @var view-string $dropView */
        $dropView = 'capell-admin::filament.resources.media.drop-upload';

        return $schema
            ->components([
                View::make($dropView)->visible(fn (): bool => $this->canDropUpload()),
                $this->getTabsContentComponent(),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
                EmbeddedTable::make(),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
            ]);
    }

    #[Override]
    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    /** @return array<int, mixed> */
    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            Action::make('upload-files')
                ->label(__('capell-admin::media.upload_files'))
                ->icon('heroicon-o-arrow-up-tray')
                ->modalHeading(__('capell-admin::media.upload_modal_heading'))
                ->modalDescription(__('capell-admin::media.upload_modal_description'))
                ->authorize(fn (): bool => static::getResource()::canCreate())
                ->beforeFormValidated(function (): void {
                    abort_unless(static::getResource()::canCreate(), 403);
                    $schemaName = $this->getMountedActionSchemaName();
                    $schema = $schemaName === null ? null : $this->getSchema($schemaName);
                    if (! $schema instanceof Schema) {
                        return;
                    }

                    try {
                        $data = RawState::array($schema->getRawState());
                        $site = $this->uploadSite($data);

                        if ($this->hasUploadedFiles($data)) {
                            $this->submissionBatchId = UploadSiteMediaAction::make()->prepareFormSubmission($site, $data['files'] ?? [])->id;
                        } elseif (blank($data['video_url'] ?? null)) {
                            throw ValidationException::withMessages(['files' => __('capell-admin::media.upload_files_or_video_required')]);
                        }
                    } catch (ValidationException $validationException) {
                        throw $this->actionValidationException($validationException->errors());
                    }
                })
                ->steps([
                    Step::make('source')
                        ->label(__('capell-admin::media.upload_step_source'))
                        ->schema([
                            FileUpload::make('files')
                                ->preventFilePathTampering()
                                ->label(__('capell-admin::media.upload_files_field'))
                                ->helperText(fn (FileUpload $component): string => implode(' ', array_filter([
                                    (string) __('capell-admin::media.upload_files_helper', ['limit' => LibraryUploadRule::maximumSize()]),
                                    LibraryUploadRule::settingsBelowFilms() === [] ? null : (string) __('capell-admin::media.upload_film_advice'),
                                    $this->hasFilm($component->getRawState()) ? (string) __('capell-admin::media.upload_video_address') : null,
                                ])))
                                // Tells the browser too, so it says so before it sends a file that is too large.
                                ->maxSize(LibraryUploadRule::maximumKilobytes())
                                ->rule(new LibraryUploadRule)
                                ->multiple()
                                ->panelLayout('grid')
                                ->maxParallelUploads(3)
                                ->storeFileNamesIn('original_file_names')
                                ->required(fn (Get $get): bool => blank($get('video_url')))
                                // A link alone is enough, so the field is not marked; sending neither says what is missing.
                                ->markAsRequired(false)
                                ->disk('local')
                                ->directory('media-uploads')
                                ->saveUploadedFileUsing(function (TemporaryUploadedFile $file): ?string {
                                    abort_if($this->submissionBatchId === null, 403);
                                    // Validation has passed; expose recovery before staging I/O
                                    // can consume the first temporary source.
                                    $this->uploadBatchId = $this->submissionBatchId;

                                    $uploader = UploadSiteMediaAction::make();
                                    try {
                                        return $uploader->storeTemporaryUpload($this->submissionBatchId, $file);
                                    } catch (Throwable $throwable) {
                                        $batch = $uploader->outcome($this->submissionBatchId);
                                        throw_if($batch === null, $throwable);

                                        report($throwable);
                                        $this->uploadBatchId = $batch->id;
                                        $this->notifyUploadBatch($batch);

                                        throw new Halt($throwable->getMessage(), $throwable->getCode(), $throwable);
                                    }
                                }),
                            TextInput::make('video_url')
                                ->label(__('capell-admin::media.external_video_url'))
                                ->helperText(__('capell-admin::media.external_video_url_helper'))
                                ->placeholder(__('capell-admin::media.external_video_url_placeholder'))
                                ->maxLength(2048)
                                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                    if (filled($value) && ! ExternalVideoUrl::parse((string) $value) instanceof ExternalVideoData) {
                                        $fail(__('capell-admin::media.external_video_invalid'));
                                    }
                                }),
                            // Uploads go to the site picked in the header; the field only appears while viewing all sites.
                            Select::make('site_id')
                                ->label(__('capell-admin::media.upload_site'))
                                ->helperText(__('capell-admin::media.upload_site_helper'))
                                ->options(fn (): array => $this->siteOptions())
                                ->hidden(fn (): bool => $this->currentSiteId !== null)
                                ->required(fn (): bool => $this->currentSiteId === null)
                                ->searchable()
                                ->preload(),
                        ]),
                    Step::make('details')
                        ->label(__('capell-admin::media.upload_step_details'))
                        ->description(__('capell-admin::media.upload_step_details_description'))
                        ->schema([
                            TextInput::make('title')
                                ->label(__('capell-admin::media.media_title'))
                                ->helperText(__('capell-admin::media.upload_title_helper'))
                                ->maxLength(255),
                            TextInput::make('alt')
                                ->label(__('capell-admin::media.alt_text'))
                                ->helperText(__('capell-admin::media.upload_alt_helper'))
                                ->maxLength(255),
                            TextInput::make('credit')
                                ->label(__('capell-admin::media.credit'))
                                ->helperText(__('capell-admin::media.upload_credit_helper'))
                                ->maxLength(255),
                        ]),
                ])
                ->action(function (array $data): null {
                    try {
                        return $this->uploadMedia($data);
                    } catch (ValidationException $validationException) {
                        throw $this->actionValidationException($validationException->errors());
                    }
                })
                ->visible(fn (): bool => SiteAccess::current()->query(Site::class)->exists()),
            Action::make('retry-upload-files')
                ->label(__('capell-admin::media.upload_retry'))
                ->icon('heroicon-o-arrow-path')
                ->requiresConfirmation()
                ->authorize(fn (): bool => static::getResource()::canCreate())
                ->visible(function (): bool {
                    $batch = $this->uploadBatchId === null ? null : UploadSiteMediaAction::make()->outcome($this->uploadBatchId);

                    return $batch !== null && $batch->hasRetryableFiles() && SiteAccess::current()->canSiteId($batch->siteId);
                })
                ->action(fn (): null => $this->retryUploadFiles()),
        ];
    }

    /** @return list<WidgetConfiguration> */
    #[Override]
    protected function getHeaderWidgets(): array
    {
        return ListKit::headerWidgets(static::getResource());
    }

    protected function tableLayoutPreferenceKey(): string
    {
        return 'media.table_layout';
    }

    protected function defaultTableLayout(): TableLayoutEnum
    {
        $configured = config('capell-admin.media_library.default_layout');

        return (is_string($configured) ? TableLayoutEnum::tryFrom($configured) : null) ?? TableLayoutEnum::Grid;
    }

    /** @param array<string, mixed> $data */
    private function hasUploadedFiles(array $data): bool
    {
        return collect(is_array($data['files'] ?? null) ? $data['files'] : [])
            ->flatten()
            ->contains(fn (mixed $file): bool => $file instanceof TemporaryUploadedFile || (is_string($file) && $file !== ''));
    }

    private function hasFilm(mixed $files): bool
    {
        return collect(Arr::wrap($files))
            ->flatten()
            ->contains(fn (mixed $file): bool => $file instanceof TemporaryUploadedFile && in_array(strtolower($file->getClientOriginalExtension()), VideoFileUrl::Extensions, true));
    }

    /**
     * Files and a video link may arrive together; each creates its own media
     * items, and the batch details are then applied to all of them.
     *
     * @param  array<string, mixed>  $data
     */
    private function uploadMedia(array $data): null
    {
        abort_unless(static::getResource()::canCreate(), 403);
        $mediaIds = [];

        // Files were submitted when a batch was prepared, even if storing them
        // left no paths; uploadFiles() then reports that instead of doing nothing.
        if ($this->submissionBatchId !== null || $this->hasUploadedFiles($data)) {
            $this->uploadFiles($data);
            $batch = $this->uploadBatchId === null ? null : UploadSiteMediaAction::make()->outcome($this->uploadBatchId);
            foreach ($batch->files ?? [] as $file) {
                if ($file->mediaId !== null) {
                    $mediaIds[] = $file->mediaId;
                }
            }
        }

        if (filled($data['video_url'] ?? null)) {
            $mediaIds[] = (int) $this->createVideoMedia($data)->getKey();
        }

        ApplyMediaBatchMetadataAction::run(
            $mediaIds,
            is_string($data['title'] ?? null) ? $data['title'] : null,
            is_string($data['alt'] ?? null) ? $data['alt'] : null,
            is_string($data['credit'] ?? null) ? $data['credit'] : null,
        );

        return null;
    }

    /**
     * @return array<int|string, string>
     */
    private function siteOptions(): array
    {
        return SiteAccess::current()->query(Site::class)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /** @param array<string, mixed> $data */
    private function createVideoMedia(array $data): Media
    {
        $video = ExternalVideoUrl::parse((string) ($data['video_url'] ?? ''));

        if (! $video instanceof ExternalVideoData) {
            throw ValidationException::withMessages([
                'video_url' => __('capell-admin::media.external_video_invalid'),
            ]);
        }

        $site = $this->uploadSite($data);
        $title = trim(is_string($data['title'] ?? null) ? $data['title'] : '');
        $media = CreateExternalVideoMediaAction::run($site, mb_substr($title, 0, 255), $video);

        Notification::make()
            ->title(__('capell-admin::media.external_video_created'))
            ->success()
            ->send();

        return $media;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function uploadFiles(array $data): null
    {
        abort_unless(static::getResource()::canCreate(), 403);
        $site = $this->uploadSite($data);
        $paths = collect(is_array($data['files'] ?? null) ? $data['files'] : [])
            ->flatten()
            ->filter(fn (mixed $path): bool => is_string($path) && $path !== '')
            ->unique()->sort()->values()->all();
        if ($paths === []) {
            throw ValidationException::withMessages(['files' => __('capell-admin::media.upload_files_required')]);
        }

        $uploader = UploadSiteMediaAction::make();
        $batch = $this->submissionBatchId === null ? null : $uploader->outcome($this->submissionBatchId);
        abort_unless($batch !== null && $batch->siteId === (int) $site->getKey(), 403);
        $reservedPaths = array_column($batch->files, 'path');
        sort($reservedPaths);
        abort_unless($paths === $reservedPaths, 403);
        $this->uploadBatchId = $batch->id;

        return $this->retryUploadFiles();
    }

    /** @param array<string, mixed> $data */
    private function uploadSite(array $data): Site
    {
        $siteId = (int) ($data['site_id'] ?? 0) ?: (int) $this->currentSiteId;

        /** @var Site|null $site */
        $site = SiteAccess::current()->query(Site::class)
            ->whereKey($siteId)
            ->first();

        if (! $site instanceof Site) {
            throw ValidationException::withMessages([
                'site_id' => __('validation.exists', ['attribute' => __('capell-admin::media.upload_site')]),
            ]);
        }

        return $site;
    }

    private function currentSite(): ?Site
    {
        if ($this->currentSiteId === null) {
            return null;
        }

        /** @var Site|null $site */
        $site = SiteAccess::current()->query(Site::class)->whereKey($this->currentSiteId)->first();

        return $site;
    }

    /** The header's site choice, or the only site the person can reach; null means all sites are in view. */
    private function resolveCurrentSiteId(): ?int
    {
        $sites = SiteAccess::current()->query(Site::class);
        $requested = request()->integer('site') ?: (int) session('capell.current_site_id', 0);

        if ($requested > 0 && (clone $sites)->whereKey($requested)->exists()) {
            return $requested;
        }

        $reachable = (clone $sites)->limit(2)->pluck('id');

        return $reachable->count() === 1 ? (int) $reachable->first() : null;
    }

    /** @param array<string, list<string>> $messages */
    private function actionValidationException(array $messages): ValidationException
    {
        $statePath = $this->getMountedActionSchema()?->getStatePath();
        $errors = [];
        foreach ($messages as $field => $fieldMessages) {
            $errors[filled($statePath) ? $statePath . '.' . $field : $field] = $fieldMessages;
        }

        return ValidationException::withMessages($errors);
    }

    private function retryUploadFiles(): null
    {
        abort_unless(static::getResource()::canCreate(), 403);
        abort_if($this->uploadBatchId === null, 403);
        $uploader = UploadSiteMediaAction::make();
        $batch = $uploader->outcome($this->uploadBatchId);
        abort_unless($batch !== null && SiteAccess::current()->canSiteId($batch->siteId), 403);

        try {
            $batch = $uploader->retry($batch->id);
        } catch (Throwable $throwable) {
            report($throwable);
            // Preserve the last per-file checkpoint even when a later storage,
            // authorisation or post-commit operation aborts this request.
            $batch = $uploader->outcome($batch->id) ?? $batch;
        }

        $this->notifyUploadBatch($batch);

        return null;
    }

    private function notifyUploadBatch(MediaUploadBatchData $batch): void
    {
        $notification = Notification::make()
            ->title(trans_choice('capell-admin::media.upload_files_success', $batch->successfulCount(), ['count' => $batch->successfulCount()]))
            ->body(implode(' ', array_map(fn (MediaUploadFileData $file): string => __('capell-admin::media.upload_file_outcome', [
                'name' => e($file->name),
                'reason' => $this->uploadFileReason($file),
            ]), $batch->files)));

        if ($batch->hasWarnings()) {
            $notification->warning()->persistent();
        } else {
            $notification->success();
        }

        $notification->send();
    }

    private function uploadFileReason(MediaUploadFileData $file): string
    {
        if ($file->reason === 'capell-admin::media.upload_file_successful') {
            return __('capell-admin::media.upload_file_successful');
        }

        if ($file->reason === 'capell-admin::media.upload_source_cleanup_failed') {
            return __('capell-admin::media.upload_source_cleanup_failed');
        }

        if ($file->reason === 'capell-admin::media.upload_file_failed') {
            return __('capell-admin::media.upload_file_failed');
        }

        if ($file->reason === 'capell-admin::media.upload_reconciliation_required') {
            return __('capell-admin::media.upload_reconciliation_required');
        }

        return __('capell-admin::media.upload_not_attempted');
    }
}
