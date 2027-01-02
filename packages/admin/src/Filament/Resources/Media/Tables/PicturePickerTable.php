<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Media\Tables;

use Capell\Admin\Support\Media\MediaDisplay;
use Capell\Core\Enums\MediaConversionEnum;
use Capell\Core\Models\Media;
use Capell\Core\Support\Media\PictureInMedia;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * The pictures of one site in the window that chooses one. The list in Media counts the uses of every file it shows,
 * which reads all stored text, so this is a list of its own: a page of pictures and their names, and no count.
 */
final class PicturePickerTable
{
    private const int PICTURES_ON_A_PAGE = 24;

    public static function configure(Table $table): Table
    {
        return $table
            ->query(static fn (): Builder => self::pictures($table))
            ->columns([
                Stack::make([
                    ViewColumn::make('picture')
                        ->label(__('capell-admin::media.preview'))
                        ->state(static fn (Media $record): string => $record->getAvailableUrl([MediaConversionEnum::Small->value, MediaConversionEnum::Thumbnail->value]))
                        ->view('capell-admin::filament.resources.media.card-picture'),
                    TextColumn::make('name')
                        ->label(__('capell-admin::table.name'))
                        ->state(MediaDisplay::name(...))
                        ->weight(FontWeight::Medium)
                        ->extraAttributes(static fn (Media $record): array => [
                            'class' => 'capell-media-card-name',
                            // Filament names the box after the number of the record, which says nothing when it is read out.
                            'x-init' => "\$el.closest('.fi-ta-record')?.querySelector('.fi-ta-record-checkbox')?.setAttribute('aria-label', \$el.textContent.trim())",
                        ])
                        ->searchable(query: static fn (Builder $query, string $search): Builder => $query
                            ->whereLike($query->qualifyColumn('name'), '%' . addcslashes($search, '%_\\') . '%')),
                ])->space(2),
            ])
            ->searchPlaceholder(__('capell-admin::media_usage.picker_search'))
            ->defaultSort('id', 'desc')
            ->paginated([self::PICTURES_ON_A_PAGE])
            ->defaultPaginationPageOption(self::PICTURES_ON_A_PAGE)
            // Neither the pages nor the choice may count all pictures of a large site.
            ->paginationMode(PaginationMode::Simple)
            ->selectCurrentPageOnly()
            ->contentGrid(['default' => 1])
            ->extraAttributes(['class' => 'capell-media-cards capell-picture-picker'], merge: true)
            ->recordClasses('capell-media-card')
            ->emptyStateIcon(Heroicon::OutlinedPhoto)
            ->emptyStateHeading(static fn (): string => (string) match (true) {
                $table->hasSearch() => __('capell-admin::media_usage.picker_not_found'),
                Gate::allows('create', Media::class) => __('capell-admin::media_usage.picker_empty'),
                default => __('capell-admin::media_usage.picker_empty_no_upload'),
            });
    }

    /** @return Builder<Media> */
    private static function pictures(Table $table): Builder
    {
        $siteId = $table->getArguments()['siteId'] ?? null;
        $query = SiteAccess::current()->query(Media::class);

        return is_int($siteId) && Gate::allows('viewAny', Media::class)
            ? PictureInMedia::offeredTo($query, $siteId)
            : $query->whereKey([]);
    }
}
