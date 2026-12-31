<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Media\Tables;

use Capell\Admin\Actions\Blueprints\UpdateBlueprintAction;
use Capell\Admin\Actions\Media\BuildMediaHealthIndexAction;
use Capell\Admin\Actions\Media\BuildMediaHealthStateAction;
use Capell\Admin\Actions\Media\DescribeMediaReviewAction;
use Capell\Admin\Actions\Media\ResolvePublicMediaLinkAction;
use Capell\Admin\Actions\ReplaceMediaFileAction;
use Capell\Admin\Enums\MediaHealthIssueEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\TableLayoutEnum;
use Capell\Admin\Filament\Actions\EditAction;
use Capell\Admin\Filament\Actions\EditRelatedAction;
use Capell\Admin\Filament\Actions\ForceDeleteAction;
use Capell\Admin\Filament\Actions\RestoreRecordAction;
use Capell\Admin\Filament\Components\Forms\FileUpload;
use Capell\Admin\Filament\Components\Tables\Columns\DateColumn;
use Capell\Admin\Filament\Components\Tables\Columns\IdentifierColumn;
use Capell\Admin\Filament\Components\Tables\Columns\NameColumn;
use Capell\Admin\Filament\Contracts\HasTableLayoutPreference;
use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\Resources\Blueprints\BlueprintResource;
use Capell\Admin\Filament\Resources\Blueprints\Tables\BlueprintsTable;
use Capell\Admin\Filament\Resources\Languages\LanguageResource;
use Capell\Admin\Filament\Resources\Media\Actions\DeleteMediaTableAction;
use Capell\Admin\Filament\Resources\Media\Actions\RepairMediaHealthBulkAction;
use Capell\Admin\Filament\Resources\Media\Actions\SetMediaDetailsBulkAction;
use Capell\Admin\Filament\Resources\PageUrls\PageUrlResource;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Filament\Resources\Themes\Tables\ThemesTable;
use Capell\Admin\Filament\Resources\Themes\ThemeResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Blueprints\BlueprintFormHeading;
use Capell\Admin\Support\Media\LibraryUploadRule;
use Capell\Admin\Support\Media\MediaDisplay;
use Capell\Admin\Support\Media\MediaOwnerUsage;
use Capell\Admin\Support\Media\MediaUseFinder;
use Capell\Admin\Support\Media\RestoredPhotosMessage;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Admin\Support\Users\AccountQuestionMemo;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\TermPropertyValue;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Browser\ClipboardScript;
use Capell\Core\Support\Content\RecordTypeName;
use Capell\Core\Support\Database\TextKey;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Core\Support\Media\MediaUse;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Properties\PropertyMediaUsage;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\RestoreBulkAction;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Override;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Throwable;

class MediaTable implements TableConfigurator
{
    #[Override]
    public static function configure(Table $table): Table
    {
        $grid = self::layout($table) === TableLayoutEnum::Grid;

        $table = $table
            ->modifyQueryUsing(self::withTrackedUsageCount(...))
            ->columns($grid ? static::getGridColumns() : static::getTableColumns())
            ->filtersLayout(FiltersLayout::AboveContentCollapsible)
            ->filtersFormSchema(ListKit::fewFilters(...))
            ->filters([
                SelectFilter::make('collection_name')
                    ->label(__('capell-admin::table.collection'))
                    ->options(
                        fn (): array => SiteAccess::current()->query(Media::class)
                            ->select('collection_name')
                            ->distinct()
                            ->orderBy('collection_name')
                            ->pluck('collection_name', 'collection_name')
                            // The stored name is a key such as "default"; editors see it in words.
                            ->map(fn (string $name): string => Str::headline($name))
                            ->all(),
                    ),
                SelectFilter::make('mime_group')
                    ->label(__('capell-admin::table.file_type'))
                    ->options(self::mimeGroups())
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;

                        if ($value === null || $value === '') {
                            return $query;
                        }

                        if ($value === 'application/pdf') {
                            return $query->where('mime_type', $value);
                        }

                        return $query->where('mime_type', 'like', $value . '/%');
                    }),
                SelectFilter::make('size_band')
                    ->label(__('capell-admin::media.size_filter'))
                    ->options([
                        'small' => __('capell-admin::media.size_filter_small'),
                        'medium' => __('capell-admin::media.size_filter_medium'),
                        'large' => __('capell-admin::media.size_filter_large'),
                    ])
                    ->query(self::applySizeFilterQuery(...)),
                SelectFilter::make('model_type')
                    ->label(__('capell-admin::table.record_type'))
                    ->options(fn (): array => collect(Relation::morphMap())
                        ->filter(fn (string $class, string $alias): bool => class_exists($class))
                        ->unique()
                        ->mapWithKeys(fn (string $class, string $alias): array => [$alias => RecordTypeName::one($class)])
                        ->sort()
                        ->all())
                    ->searchable(),
                SelectFilter::make('tracked_use')
                    ->label(__('capell-admin::table.tracked_use'))
                    ->native(false)
                    ->options([
                        'used' => __('capell-admin::table.tracked_use_used'),
                        'unused' => self::noTrackedUsageLabel(),
                    ])
                    ->query(self::applyTrackedUseFilterQuery(...))
                    ->indicateUsing(self::indicateTrackedUseFilter(...)),
                SelectFilter::make('health')
                    ->label(__('capell-admin::table.health_state'))
                    ->options(MediaHealthIssueEnum::options())
                    ->query(self::applyHealthFilterQuery(...))
                    ->indicateUsing(self::indicateHealthFilter(...)),
                TrashedFilter::make()
                    ->native(false),
            ])
            ->recordUrl(fn (Media $record): ?string => $record->trashed() ? null : AdminSurfaceLookup::resource(ResourceEnum::Media)::getUrl('edit', ['record' => $record]))
            ->emptyStateHeading(__('capell-admin::media.empty_heading'))
            ->recordActions([
                RestoreRecordAction::make(),
                self::previewAction(),
                EditAction::make()
                    ->label(__('capell-admin::media.edit'))
                    ->hidden(fn (Media $record): bool => $record->trashed()),
                ActionGroup::make([
                    Action::make('open-owner')
                        ->label(__('capell-admin::media.open_owner'))
                        ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                        ->color('gray')
                        ->url(fn (Media $record): ?string => self::getOwnerUrl($record))
                        ->visible(fn (Media $record): bool => self::getOwnerUrl($record) !== null),
                    self::editThemeOwnerAction(),
                    self::editBlueprintOwnerAction(),
                    self::editLanguageOwnerAction(),
                    self::editPageUrlOwnerAction(),
                    self::editRedirectOwnerAction(),
                    Action::make('open-file')
                        ->label(__('capell-admin::media_links.open_file'))
                        ->icon(Heroicon::OutlinedEye)
                        ->color('gray')
                        ->url(fn (Media $record): ?string => ResolvePublicMediaLinkAction::run($record))
                        ->openUrlInNewTab()
                        ->visible(fn (Media $record): bool => ResolvePublicMediaLinkAction::run($record) !== null),
                    // One entry for the public link: it copies when a link exists and
                    // otherwise says why there is none.
                    Action::make('copy-public-link')
                        ->label(__('capell-admin::media_links.copy_public_link'))
                        ->icon(Heroicon::OutlinedLink)
                        ->color('gray')
                        ->alpineClickHandler(fn (Media $record): ?string => ResolvePublicMediaLinkAction::run($record) === null
                            ? null
                            : ClipboardScript::copy((string) Js::from(ResolvePublicMediaLinkAction::run($record))))
                        ->disabled(fn (Media $record): bool => ResolvePublicMediaLinkAction::run($record) === null)
                        ->tooltip(fn (Media $record): ?string => ResolvePublicMediaLinkAction::run($record) === null
                            ? (string) __('capell-admin::media_links.private_help')
                            : null),
                    self::replaceFileAction(),
                    DeleteMediaTableAction::make(),
                    // The file is gone from the disk with the record, so a transaction could only bring back a record without its file.
                    ForceDeleteAction::make()
                        ->databaseTransaction(false)
                        ->disabled(fn (Media $record): bool => self::neededInTrash($record))
                        ->tooltip(fn (Media $record): ?string => self::neededInTrash($record) ? resolve(MediaUseFinder::class)->for($record)->reason(false) : null)
                        ->before(function (Media $record, ForceDeleteAction $action): void {
                            // Asked again at the moment of deleting, when the file is gone for good.
                            resolve(MediaUseFinder::class)->fresh($record);

                            if (self::neededInTrash($record)) {
                                $action->halt();
                            }
                        }),
                ])
                    ->label(__('capell-admin::media.more_actions'))
                    ->iconButton()
                    ->color('gray'),
            ])
            ->toolbarActions([
                Action::make('switch-layout')
                    ->label(fn (): string => self::layout($table)->switchLabel())
                    ->icon(fn (): string => self::layout($table)->switchIcon())
                    ->iconButton()
                    ->color('gray')
                    ->visible(fn (): bool => $table->getLivewire() instanceof HasTableLayoutPreference)
                    ->action(function () use ($table): void {
                        $livewire = $table->getLivewire();

                        if ($livewire instanceof HasTableLayoutPreference) {
                            $livewire->switchTableLayout();
                        }
                    }),
                SetMediaDetailsBulkAction::make(),
                RepairMediaHealthBulkAction::markDecorative(),
                RepairMediaHealthBulkAction::deleteUnused(),
                RestoreBulkAction::make()
                    ->successNotification(RestoredPhotosMessage::addTo(...))
                    ->failureNotification(RestoredPhotosMessage::addTo(...))
                    ->authorizeIndividualRecords('restore'),
            ])
            ->defaultSort('id', 'desc');

        // capell-admin.css puts as many cards in a row as the list has room for.
        return $grid
            ? $table
                ->contentGrid(['default' => 1])
                ->extraAttributes(['class' => 'capell-media-cards'], merge: true)
                ->recordClasses('capell-media-card')
                // The name is the link, and covers the picture: a card that is a link itself cannot hold others.
                ->recordUrl(null)
            : $table;
    }

    /** Pages that do not remember a layout keep the full list of columns. */
    public static function layout(Table $table): TableLayoutEnum
    {
        $livewire = $table->getLivewire();

        return $livewire instanceof HasTableLayoutPreference ? $livewire->tableLayout() : TableLayoutEnum::List;
    }

    public static function getOwnerUrl(Media $media): ?string
    {
        if (! is_string($media->model_type) || $media->model_type === '') {
            return null;
        }

        $modelClass = Relation::getMorphedModel($media->model_type) ?? $media->model_type;

        if (! class_exists($modelClass)) {
            return null;
        }

        $model = $media->model;

        if ($model === null) {
            return null;
        }

        $modelType = class_basename($model);

        // Try to get resource by model type first
        $resource = AdminSurfaceLookup::resourceIfRegistered($modelType);

        // If model is a page variation, try Page resource with lowercase model name
        if ($resource === null && $model instanceof Pageable) {
            $resource = AdminSurfaceLookup::resourceIfRegistered('Page', Str::lower($modelType));
        }

        if ($resource === null) {
            return null;
        }

        if (! self::canEditResourceRecord($resource, $model)) {
            return null;
        }

        try {
            return $resource::getUrl('edit', ['record' => $model->getKey()]);
        } catch (RouteNotFoundException) {
            return null;
        }
    }

    /** @param Builder<Model> $query
     * @param  array<string, mixed>  $data
     * @return Builder<Model>
     */
    public static function applySizeFilterQuery(Builder $query, array $data): Builder
    {
        $megabyte = 1024 * 1024;

        return match ($data['value'] ?? null) {
            'small' => $query->where('size', '>', 0)->where('size', '<', $megabyte),
            'medium' => $query->whereBetween('size', [$megabyte, 10 * $megabyte]),
            'large' => $query->where('size', '>', 10 * $megabyte),
            default => $query,
        };
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<string, mixed>  $data
     * @return Builder<Model>
     */
    public static function applyTrackedUseFilterQuery(Builder $query, array $data): Builder
    {
        $value = is_string($data['value'] ?? null) ? $data['value'] : null;

        // The list kit passes a model-agnostic builder; it is always the media query.
        return match ($value) { // @phpstan-ignore return.type (the list kit builder is always the media query)
            'used' => $query->where(function (Builder $used): void {
                MediaUse::whereUsed($used); // @phpstan-ignore argument.type (the list kit builder is always the media query)
                $used->orWhereKey(resolve(MediaUseFinder::class)->linkedKeys());
            }),
            'unused' => MediaUse::whereUnused($query)->whereKeyNot(resolve(MediaUseFinder::class)->linkedKeys()), // @phpstan-ignore argument.type (the list kit builder is always the media query)
            default => $query,
        };
    }

    /**
     * Files with no rights credit in any language, found in SQL so the No credit added tile and filter never
     * load the whole library. The health badge on a card judges the default language only, so a file credited
     * in a non-default language only is not counted here.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function whereMissingCredit(Builder $query): Builder
    {
        return $query->whereDoesntHave('translations', fn (Builder $translations): Builder => $translations
            ->whereNotNull('meta->credit')
            ->where('meta->credit', '!=', ''));
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<string, mixed>  $data
     * @return Builder<Model>
     */
    public static function applyHealthFilterQuery(Builder $query, array $data): Builder
    {
        $value = is_string($data['value'] ?? null) ? $data['value'] : null;

        if ($value === null || $value === '') {
            return $query;
        }

        if ($value === MediaHealthIssueEnum::MissingRights->value) {
            return self::whereMissingCredit($query);
        }

        /** @var array<int, string> $healthIndex */
        $healthIndex = BuildMediaHealthIndexAction::run($value);

        $matchingIds = array_keys($healthIndex);

        return $query->whereKey($matchingIds === [] ? [0] : $matchingIds);
    }

    public static function replaceFileAction(): Action
    {
        return Action::make('replace-file')
            ->label(__('capell-admin::media.replace_file'))
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->color('gray')
            // Shown but switched off when only the review stands in the way, so it can say whom to ask.
            ->authorize(fn (Media $record): bool => Gate::allows('update', $record) || self::reviewNotice($record) !== null)
            ->disabled(fn (Media $record): bool => self::reviewNotice($record) !== null)
            ->tooltip(fn (Media $record): ?string => self::reviewNotice($record))
            // A linked video has no stored file to replace.
            ->visible(fn (Media $record): bool => $record->isFileBacked())
            ->schema([
                Text::make(__('capell-admin::media.replacement_metadata_notice')),
                Text::make(__('capell-admin::media_usage.replace_everywhere'))
                    ->visible(fn (Media $record): bool => resolve(MediaUseFinder::class)->for($record)->preventsDeletion()),
                FileUpload::make('replacement')
                    // This upload-only field has no existing paths on the Media record.
                    ->model([])
                    ->disk('local')
                    ->directory('media-replacements')
                    ->preventFilePathTampering()
                    ->rule(new LibraryUploadRule)
                    ->maxSize(LibraryUploadRule::maximumKilobytes())
                    ->label(__('capell-admin::media.replacement_file'))
                    ->helperText(__('capell-admin::media.upload_file_limit', ['limit' => LibraryUploadRule::maximumSize()]))
                    ->required(),
            ])
            ->action(function (Media $record, array $data): void {
                // Filament FileUpload stores the file to the local disk and
                // returns a disk-relative path. Convert it to an absolute path.
                $diskRelativePath = is_array($data['replacement'] ?? null)
                    ? (string) array_values($data['replacement'])[0]
                    : (string) ($data['replacement'] ?? '');

                if ($diskRelativePath === '') {
                    return;
                }

                $absolutePath = Storage::disk('local')->path($diskRelativePath);

                try {
                    $result = ReplaceMediaFileAction::run($record, $absolutePath);
                } catch (Throwable $throwable) {
                    Notification::make()
                        ->title(__('capell-admin::media.replace_file_failed'))
                        ->body(FailureReason::of($throwable)->toHtml())
                        ->danger()
                        ->send();

                    return;
                }

                $notification = Notification::make()->title(__('capell-admin::media.replace_file_success'));

                if ($result->cleanupWarning !== null) {
                    $notification->body(__('capell-admin::media.replace_file_cleanup_warning'))->warning();
                } else {
                    $notification->success();
                }

                $reviewUrl = $record->isImage() && $result->cleanupWarning === null ? self::getUsageUrl($record) : null;

                if ($reviewUrl !== null) {
                    $notification->body(__('capell-admin::media.replace_file_review_prompt'));
                    $notification->actions([
                        Action::make('review-descriptions')
                            ->label(__('capell-admin::media.review_descriptions'))
                            ->url($reviewUrl),
                    ]);
                }

                $notification->send();
            });
    }

    /**
     * Cards use Filament's own table layout: a Stack per record in a content grid.
     * Each card reads the file's health once, which is the one extra query per card.
     *
     * @return array<int, mixed>
     */
    protected static function getGridColumns(): array
    {
        return [
            Stack::make([
                ViewColumn::make('preview')
                    ->label(__('capell-admin::media.preview'))
                    ->state(fn (Media $record): ?string => self::isVideo($record) || $record->isImage() ? self::previewUrl($record) : null)
                    ->view('capell-admin::filament.resources.media.card-picture'),
                TextColumn::make('name')
                    ->label(__('capell-admin::table.name'))
                    ->state(MediaDisplay::name(...))
                    ->extraAttributes(['class' => 'capell-media-card-name'])
                    ->weight(FontWeight::Medium)
                    ->searchable(['name', 'file_name'])
                    ->sortable()
                    ->url(fn (Media $record): ?string => $record->trashed() ? null : AdminSurfaceLookup::resource(ResourceEnum::Media)::getUrl('edit', ['record' => $record])),
                TextColumn::make('card_type')
                    ->label(__('capell-admin::table.type'))
                    ->state(fn (Media $record): string => MediaDisplay::typeLabel($record))
                    ->badge()
                    ->color('gray'),
                // Usage is plain text: the health badge is the one badge, shown only when there is something to fix.
                TextColumn::make('card_usage')
                    ->label(__('capell-admin::table.usage'))
                    ->state(fn (Media $record): string => self::usageLabel($record))
                    ->description(self::keptReason(...))
                    ->color('gray')
                    ->tooltip(fn (Media $record): string => (int) $record->getAttribute('tracked_usage_count') === 0
                        ? self::noTrackedUsageTooltip()
                        : trans_choice('capell-admin::table.asset_usage_count_tooltip', (int) $record->getAttribute('tracked_usage_count'), ['count' => (int) $record->getAttribute('tracked_usage_count')])),
                TextColumn::make('card_health')
                    ->label(__('capell-admin::table.health_state'))
                    ->state(fn (Media $record): ?string => self::healthIssue($record)?->label())
                    ->badge()
                    ->color(fn (Media $record): string => self::healthColor($record, 'danger'))
                    ->tooltip(fn (Media $record): string => self::healthTooltip($record)),
                TextColumn::make('card_owner')
                    ->label(__('capell-admin::media.attached_to'))
                    ->state(fn (Media $record): string => self::getOwnerLabel($record) ?? (string) __('capell-admin::media.not_attached'))
                    ->url(fn (Media $record): ?string => self::getOwnerUrl($record))
                    ->color('gray'),
                TextColumn::make('card_size')
                    ->label(__('capell-admin::table.size'))
                    ->state(fn (Media $record): ?string => ($size = self::knownSize($record)) === null ? null : Number::fileSize($size))
                    ->color('gray'),
            ])->space(2),
        ];
    }

    /** @return array<int, mixed> */
    protected static function getTableColumns(): array
    {
        return [
            IdentifierColumn::make('id'),
            ImageColumn::make('original_url')
                ->label(__('capell-admin::table.image'))
                ->getStateUsing(static fn (Media $record): ?string => self::previewUrl($record))
                ->circular()
                ->extraImgAttributes(['loading' => 'lazy'])
                ->imageSize(36)
                ->toggleable(),
            NameColumn::make('name')
                ->label(__('capell-admin::table.name'))
                ->searchable(['name', 'file_name'])
                ->copyable()
                ->copyableState(fn (Media $record): string => $record->file_name)
                ->copyMessage(__('capell-admin::media.file_name_copied')),
            TextColumn::make('collection_name')
                ->label(__('capell-admin::table.collection'))
                ->sortable()
                ->searchable()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('disk')
                ->label(__('capell-admin::table.storage_disk'))
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('mime_type')
                ->label(__('capell-admin::table.file_type'))
                ->formatStateUsing(fn (Media $record): string => MediaDisplay::typeLabel($record))
                ->sortable()
                ->searchable()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('size')
                ->label(__('capell-admin::table.size'))
                ->alignRight()
                ->numeric()
                ->sortable()
                ->getStateUsing(fn (Media $record): ?int => self::knownSize($record))
                ->formatStateUsing(fn (?int $state): ?string => $state === null ? null : Number::fileSize($state))
                ->toggleable(),
            TextColumn::make('model_type')
                ->label(__('capell-admin::table.type'))
                ->formatStateUsing(fn (?string $state): ?string => $state !== null ? RecordTypeName::one($state) : null)
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('model_id')
                ->label(__('capell-admin::table.record'))
                ->toggleable(isToggledHiddenByDefault: true)
                ->alignCenter(),
            TextColumn::make('owner_label')
                ->label(__('capell-admin::media.attached_to'))
                ->getStateUsing(fn (Media $record): string => self::getOwnerLabel($record) ?? (string) __('capell-admin::media.not_attached'))
                ->color(fn (Media $record): ?string => self::getOwnerLabel($record) === null ? 'gray' : null)
                ->url(fn (Media $record): ?string => self::getOwnerUrl($record))
                ->toggleable(),
            // Usage is plain text: the health badge is the one badge, shown only when there is something to fix.
            TextColumn::make('usage_count')
                ->label(__('capell-admin::table.usage'))
                ->color(fn (int $state): ?string => $state === 0 ? 'gray' : null)
                ->getStateUsing(fn (Media $record): int => (int) $record->getAttribute('tracked_usage_count'))
                ->formatStateUsing(fn (Media $record, int $state): string => $state === 0
                    ? self::zeroUsageLabel($record)
                    : self::usageLabel($record))
                ->tooltip(fn (int $state): string => $state === 0
                    ? self::noTrackedUsageTooltip()
                    : trans_choice('capell-admin::table.asset_usage_count_tooltip', $state, ['count' => $state]))
                ->description(self::keptReason(...))
                ->wrap()
                ->url(fn (Media $record, int $state): ?string => $state > 0 || resolve(MediaUseFinder::class)->for($record)->places !== [] ? self::getUsageUrl($record) : null)
                ->toggleable(),
            // A badge only when there is something to fix, as on the cards: a healthy file shows none,
            // and Unused is already said by the usage column.
            TextColumn::make('health_state')
                ->label(__('capell-admin::table.health_state'))
                ->badge()
                ->getStateUsing(fn (Media $record): ?string => self::healthIssue($record)?->value)
                ->formatStateUsing(fn (string $state): string => MediaHealthIssueEnum::tryFrom($state)?->label() ?? $state)
                ->color(fn (Media $record): string => self::healthColor($record, 'warning'))
                ->tooltip(fn (Media $record): ?string => self::healthIssue($record) instanceof MediaHealthIssueEnum ? self::healthTooltip($record) : null)
                ->toggleable(),
            DateColumn::make('created_at'),
        ];
    }

    protected static function getOwnerLabel(Media $media): ?string
    {
        $model = $media->model;

        if ($model === null) {
            return null;
        }

        $type = RecordTypeName::one($model);

        // An address has neither a name nor a title.
        $named = array_find(
            ['name', 'title'],
            static fn (string $attribute): bool => $model->hasAttribute($attribute) && filled($model->getAttribute($attribute)),
        );
        $name = $named === null ? '#' . $model->getKey() : (string) $model->getAttribute($named);

        return (string) __('capell-admin::media.used_in_label', ['type' => $type, 'name' => $name]);
    }

    /** @param array<string, mixed> $data */
    protected static function indicateTrackedUseFilter(array $data): ?string
    {
        return match ($data['value'] ?? null) {
            'used' => (string) __('capell-admin::table.tracked_use_used'),
            'unused' => self::noTrackedUsageLabel(),
            default => null,
        };
    }

    /** @param array<string, mixed> $data */
    protected static function indicateHealthFilter(array $data): ?string
    {
        $value = is_string($data['value'] ?? null) ? $data['value'] : null;

        return $value === null || $value === ''
            ? null
            : MediaHealthIssueEnum::tryFrom($value)?->label();
    }

    protected static function healthTooltip(Media $media): string
    {
        /** @var list<string> $issues */
        $issues = BuildMediaHealthStateAction::run($media)->issues();

        $labels = collect($issues)
            ->map(fn (string $issue): string => MediaHealthIssueEnum::tryFrom($issue)?->label() ?? $issue)
            ->implode(', ');

        $tooltip = (string) __('capell-admin::media.health_tooltip', ['issues' => $labels]);

        return in_array(MediaHealthIssueEnum::MissingRights->value, $issues, true)
            ? $tooltip . ' ' . __('capell-admin::media.health_missing_rights_help')
            : $tooltip;
    }

    /**
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    protected static function withTrackedUsageCount(Builder $query): Builder
    {
        $media = $query->getModel();

        $counts = [self::trackedUsageCountSubquery($query), MediaOwnerUsage::subquery($query)->selectRaw('COUNT(*)'), ...PropertyMediaUsage::correlatedCounts(
            $query,
            SiteAccess::current()->query(PagePropertyValue::class),
            SiteAccess::current()->query(TermPropertyValue::class),
        )];

        $expression = implode(' + ', array_map(
            static fn (QueryBuilder $count): string => 'COALESCE((' . $count->toSql() . '), 0)',
            $counts,
        ));

        $query->select($media->qualifyColumn('*'));

        new SqlFragment(
            '(' . $expression . ') as ' . $query->getQuery()->getGrammar()->wrap('tracked_usage_count'),
            array_values(array_merge(...array_map(static fn (QueryBuilder $count): array => $count->getBindings(), $counts))),
        )->applySelect($query->getQuery());

        $ownerUsage = MediaOwnerUsage::subquery($query)->selectRaw('COUNT(*)');

        new SqlFragment(
            '(' . $ownerUsage->toSql() . ') as ' . $query->getQuery()->getGrammar()->wrap('owner_usage_count'),
            array_values($ownerUsage->getBindings()),
        )->applySelect($query->getQuery());

        return MediaUse::selectIsUsed($query);
    }

    /** @param Builder<Media> $query */
    protected static function trackedUsageCountSubquery(Builder $query): QueryBuilder
    {
        $attachments = new AssetAttachment;

        return SiteAccess::current()->scopeAssetAttachments(
            TextKey::whereMatches(
                SiteAccess::current()->query(AssetAttachment::class)
                    ->selectRaw('COUNT(*)')
                    ->where($attachments->qualifyColumn('asset_type'), $query->getModel()->getMorphClass()),
                $attachments->qualifyColumn('asset_id'),
                $query->getModel()->getQualifiedKeyName(),
            ),
        )->toBase();
    }

    protected static function noTrackedUsageLabel(): string
    {
        return SiteAccess::current()->isGlobal()
            ? (string) __('capell-admin::media.not_used')
            : (string) __('capell-admin::media.not_used_accessible');
    }

    /** An item attached to a record is in use there, so say only that it is not used anywhere else. */
    protected static function zeroUsageLabel(Media $media): string
    {
        $use = resolve(MediaUseFinder::class)->for($media);

        if ($use->places !== []) {
            return $use->summary();
        }

        if ((bool) $media->getAttribute('is_used') || $use->total() > 0) {
            return (string) __('capell-admin::media_usage.used_out_of_sight');
        }

        if (self::getOwnerLabel($media) === null) {
            return self::noTrackedUsageLabel();
        }

        return SiteAccess::current()->isGlobal()
            ? (string) __('capell-admin::media.not_used_elsewhere')
            : (string) __('capell-admin::media.not_used_elsewhere_accessible');
    }

    protected static function noTrackedUsageTooltip(): string
    {
        return (string) __(SiteAccess::current()->isGlobal()
            ? 'capell-admin::table.asset_usage_no_tracked_uses_tooltip'
            : 'capell-admin::table.asset_usage_no_accessible_tracked_uses_tooltip');
    }

    protected static function getUsageUrl(Media $media): ?string
    {
        if (! Gate::allows('update', $media)) {
            return null;
        }

        return AdminSurfaceLookup::resource(ResourceEnum::Media)::getUrl('edit', ['record' => $media]);
    }

    /** Under the usage of a file that is in use, in words: a switched-off button says nothing on a phone. */
    private static function keptReason(Media $media): ?string
    {
        if ($media->trashed()) {
            return null;
        }

        return resolve(MediaUseFinder::class)->for($media)->reason($media->isFileBacked());
    }

    /** A side panel with the large preview and the details people check before they use a file. */
    private static function previewAction(): Action
    {
        return Action::make('preview')
            ->label(__('capell-admin::media.preview'))
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            ->slideOver()
            ->modalHeading(fn (Media $record): string => (string) $record->name)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('capell-admin::media.close'))
            ->modalContent(fn (Media $record): View => view('capell-admin::filament.resources.media.preview', [
                'previewUrl' => $record->isImage() ? self::previewUrl($record) : null,
                'name' => (string) $record->name,
                'notice' => self::reviewNotice($record),
                'details' => [
                    (string) __('capell-admin::table.file_type') => (string) $record->mime_type,
                    (string) __('capell-admin::media.size_filter') => Number::fileSize((int) $record->size),
                    (string) __('capell-admin::table.usage') => self::usageLabel($record),
                    (string) __('capell-admin::media.attached_to') => self::getOwnerLabel($record) ?? (string) __('capell-admin::media.not_attached'),
                    (string) __('capell-admin::table.health_state') => self::healthIssue($record)?->label() ?? (string) __('capell-admin::media.health_ok'),
                ],
            ]));
    }

    private static function usageLabel(Media $media): string
    {
        $usage = (int) $media->getAttribute('tracked_usage_count');

        return match (true) {
            $usage === 0 => self::zeroUsageLabel($media),
            $usage === 1 && $media->model instanceof Pageable && (int) $media->getAttribute('owner_usage_count') === 1 => (string) __('capell-admin::media_usage.used_on_one_page'),
            default => trans_choice('capell-admin::media.usage_count', $usage, ['count' => $usage]),
        };
    }

    /** Unused is already said by the usage badge, so it is not a health issue on a card. */
    private static function healthIssue(Media $media): ?MediaHealthIssueEnum
    {
        $health = BuildMediaHealthStateAction::run($media)->primaryIssue();

        return in_array($health, [MediaHealthIssueEnum::Healthy->value, MediaHealthIssueEnum::Unused->value], true)
            ? null
            : MediaHealthIssueEnum::tryFrom($health);
    }

    /** Every new file starts without a credit, and somebody's own file needs none, so that is a quiet note. */
    private static function healthColor(Media $media, string $colour): string
    {
        return self::healthIssue($media) === MediaHealthIssueEnum::MissingRights ? 'gray' : $colour;
    }

    /** Who can change a file visitors see, for somebody who may look at it but not publish there. */
    private static function reviewNotice(Media $media): ?string
    {
        $user = auth()->user();

        if (! $user instanceof User || ! Gate::allows('awaitsPublisher', $media)) {
            return null;
        }

        // Asked for the button, whether it is switched off, and its tooltip.
        ['notice' => $notice] = AccountQuestionMemo::remember('media review notice', [$user], [(int) $media->getKey(), app()->getLocale()], static fn (): array => [
            'notice' => Gate::denies('update', $media) ? DescribeMediaReviewAction::run($media, $user) : null,
        ]);

        return $notice;
    }

    /** A file in the trash that something still points at, so it may not be removed for good. */
    private static function neededInTrash(Media $media): bool
    {
        return $media->trashed() && (MediaUse::isNeededInTrash($media)
            || in_array((int) $media->getKey(), resolve(MediaUseFinder::class)->linkedKeys(), true));
    }

    private static function isVideo(Media $media): bool
    {
        if ($media->isExternalVideo()) {
            return true;
        }

        return is_string($media->mime_type) && str_starts_with($media->mime_type, 'video/');
    }

    private static function previewUrl(Media $media): ?string
    {
        $video = $media->externalVideo();

        if ($video instanceof ExternalVideoData) {
            // Our own copy of the picture, else only a provider thumbnail rebuilt from the canonical link;
            // a file link has none, so it never manufactures a storage URL.
            $thumbnail = $media->videoPoster()?->url() ?? ExternalVideoUrl::canonical($video)?->thumbnailUrl;

            return $thumbnail === null || $thumbnail === '' ? null : $thumbnail;
        }

        // The file of a film is no picture, so a film without one shows none.
        return self::isVideo($media) ? $media->videoPoster()?->url() : $media->original_url;
    }

    /** Linked videos record no size of their own unless a file link's size was resolved. */
    private static function knownSize(Media $media): ?int
    {
        $size = (int) $media->size;

        if ($media->isExternalVideo() || ! $media->isFileBacked()) {
            return $size > 0 ? $size : null;
        }

        return $size;
    }

    private static function editThemeOwnerAction(): Action
    {
        return EditRelatedAction::make('edit-owner-theme')
            ->related(static fn (Media $record): mixed => $record->getRelationValue('model'))
            ->label(__('capell-admin::button.edit_theme'))
            ->authorize(fn (): bool => CapellAbility::allows(ResourceEnum::Theme->permission('update')))
            ->schema(fn (Schema $schema, Media $record): Schema => ThemeResource::form($schema->record($record->model)))
            ->fillForm(fn (Media $record): array => $record->model instanceof Theme
                ? ThemesTable::editorRecordData($record->model, $record->model->attributesToArray())
                : [])
            ->modalHeading(fn (Media $record): string => $record->model instanceof Theme ? $record->model->name : '')
            ->slideOver()
            ->modalWidth(Width::ScreenLarge)
            ->action(fn (Media $record, array $data): mixed => $record->model instanceof Theme ? $record->model->update($data) : null)
            ->hidden(fn (Media $record): bool => ! $record->model instanceof Theme || $record->model->trashed());
    }

    private static function editBlueprintOwnerAction(): Action
    {
        return EditRelatedAction::make('edit-owner-blueprint')
            ->related(static fn (Media $record): mixed => $record->getRelationValue('model'))
            ->label(__('capell-admin::button.edit_blueprint'))
            ->authorize(fn (): bool => CapellAbility::allows(ResourceEnum::Blueprint->permission('update')))
            ->schema(fn (Schema $schema, Media $record): Schema => BlueprintResource::form($schema->record($record->model)))
            ->fillForm(fn (Media $record): array => $record->model instanceof Blueprint
                ? [...$record->model->attributesToArray(), 'type' => BlueprintsTable::recordTypeName($record->model)]
                : [])
            ->modalHeading(fn (Media $record): string => BlueprintFormHeading::edit($record->model instanceof Blueprint ? $record->model : null))
            ->slideOver()
            ->modalWidth(Width::ScreenLarge)
            ->hidden(fn (Media $record): bool => ! $record->model instanceof Blueprint || $record->model->trashed())
            ->action(function (Media $media, array $data): void {
                if (! $media->model instanceof Blueprint) {
                    return;
                }

                UpdateBlueprintAction::run($media->model, $data);
            });
    }

    private static function editLanguageOwnerAction(): Action
    {
        return EditRelatedAction::make('edit-owner-language')
            ->related(static fn (Media $record): mixed => $record->getRelationValue('model'))
            ->label(__('filament-actions::edit.single.label'))
            ->authorize(fn (): bool => CapellAbility::allows(ResourceEnum::Language->permission('update')))
            ->schema(fn (Schema $schema, Media $record): Schema => LanguageResource::form($schema->record($record->model)))
            ->fillForm(fn (Media $record): array => $record->model instanceof Language ? $record->model->attributesToArray() : [])
            ->modalHeading(fn (Media $record): string => $record->model instanceof Language ? $record->model->name : '')
            ->action(fn (Media $record, array $data): mixed => $record->model instanceof Language ? $record->model->update($data) : null)
            ->hidden(fn (Media $record): bool => ! $record->model instanceof Language || $record->model->trashed());
    }

    private static function editPageUrlOwnerAction(): Action
    {
        return EditRelatedAction::make('edit-owner-page-url')
            ->related(static fn (Media $record): mixed => $record->getRelationValue('model'))
            ->label(__('capell-admin::generic.edit_page_url'))
            ->authorize(fn (): bool => CapellAbility::allows(ResourceEnum::PageUrl->permission('update')))
            ->schema(fn (Schema $schema, Media $record): Schema => PageUrlResource::form($schema->record($record->model)))
            ->fillForm(fn (Media $record): array => $record->model instanceof PageUrl ? $record->model->attributesToArray() : [])
            ->modalHeading(fn (Media $record): string => $record->model instanceof PageUrl ? $record->model->url : '')
            ->action(fn (Media $record, array $data): mixed => $record->model instanceof PageUrl ? $record->model->update($data) : null)
            ->hidden(fn (Media $record): bool => ! $record->model instanceof PageUrl || $record->model->trashed() || $record->model->type === UrlTypeEnum::Redirect);
    }

    private static function editRedirectOwnerAction(): Action
    {
        return EditRelatedAction::make('edit-owner-redirect')
            ->related(static fn (Media $record): mixed => $record->getRelationValue('model'))
            ->label(__('capell-admin::generic.edit_redirect'))
            ->authorize(fn (Media $record): bool => $record->model instanceof PageUrl && Gate::allows('update', $record->model))
            ->schema(fn (Schema $schema, Media $record): Schema => RedirectResource::form($schema->record($record->model)))
            ->fillForm(fn (Media $record): array => $record->model instanceof PageUrl ? $record->model->attributesToArray() : [])
            ->modalHeading(fn (Media $record): string => $record->model instanceof PageUrl ? $record->model->url : '')
            ->action(fn (Media $record, array $data): mixed => $record->model instanceof PageUrl ? $record->model->update($data) : null)
            ->hidden(fn (Media $record): bool => ! $record->model instanceof PageUrl || $record->model->trashed() || $record->model->type !== UrlTypeEnum::Redirect || ! $record->model->is_manual);
    }

    /**
     * @param  class-string<resource>  $resource
     */
    private static function canEditResourceRecord(string $resource, Model $model): bool
    {
        try {
            return $resource::hasPage('edit') && $resource::canEdit($model);
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<string, string> */
    private static function mimeGroups(): array
    {
        return [
            'image' => __('capell-admin::media.mime_groups.image'),
            'video' => __('capell-admin::media.mime_groups.video'),
            'audio' => __('capell-admin::media.mime_groups.audio'),
            'application/pdf' => __('capell-admin::media.mime_groups.pdf'),
            'application' => __('capell-admin::media.mime_groups.document'),
            'text' => __('capell-admin::media.mime_groups.text'),
        ];
    }
}
