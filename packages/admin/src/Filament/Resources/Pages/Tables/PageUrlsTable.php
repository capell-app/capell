<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Pages\Tables;

use Capell\Admin\Filament\Components\Tables\Actions\CreateAction;
use Capell\Admin\Filament\Components\Tables\Actions\EditAction;
use Capell\Admin\Filament\Components\Tables\Columns\IdentifierColumn;
use Capell\Admin\Filament\Components\Tables\Columns\LanguageColumn;
use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\UrlsRelationManager;
use Capell\Admin\Support\Enums\EnumPresentationRegistry;
use Capell\Admin\Support\Pages\VisitorAccess;
use Capell\Admin\Support\PageUrlPresenter;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\TableName;
use Filament\Actions\DeleteBulkAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\HtmlString;
use Override;

class PageUrlsTable implements TableConfigurator
{
    #[Override]
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(
                fn (Builder $query): Builder => $query->select(TableName::resolve('page_urls') . '.*')
                    ->join(TableName::resolve('languages'), TableName::resolve('languages') . '.id', '=', TableName::resolve('page_urls') . '.language_id')
                    ->whereNull(TableName::resolve('languages') . '.deleted_at')
                    ->with([
                        'language',
                        'site.siteDomains',
                        'siteDomain',
                    ])
                    ->withoutGlobalScopes([SoftDeletingScope::class]),
            )
            ->description(__('capell-admin::generic.page_urls_description'))
            ->emptyStateHeading(__('capell-admin::generic.no_page_urls'))
            ->columns([
                IdentifierColumn::make('id'),
                TextColumn::make('url')
                    ->label(__('capell-admin::table.url'))
                    ->sortable()
                    ->size('sm')
                    ->color(fn (PageUrl $record, UrlsRelationManager $livewire): ?string => VisitorAccess::canOpen($livewire->ownerRecord, $record) ? 'primary' : null)
                    ->url(
                        fn (PageUrl $record, UrlsRelationManager $livewire): ?string => VisitorAccess::canOpen($livewire->ownerRecord, $record) ? PageUrlPresenter::fullUrl($record) : null,
                        shouldOpenInNewTab: true,
                    )
                    ->getStateUsing(fn (PageUrl $record): string => PageUrlPresenter::displayUrl($record)),
                LanguageColumn::make('language'),
                IconColumn::make('type')
                    ->label(__('capell-admin::table.type'))
                    // The cell is a button that opens the address, so an address without a type needs words too.
                    ->placeholder(new HtmlString('<span class="fi-sr-only">' . e(__('capell-admin::generic.default')) . '</span>'))
                    ->tooltip(fn (PageUrl $url): ?string => $url->type === null ? null : resolve(EnumPresentationRegistry::class)->label($url->type))
                    ->sortable(),
            ])
            ->defaultSort(function (Builder $query): void {
                $query->orderBy(TableName::resolve('languages') . '.default', 'desc')
                    ->orderBy(TableName::resolve('languages') . '.name');
            })
            ->headerActions([
                CreateAction::make()
                    ->mutateDataUsing(function (array $data, UrlsRelationManager $livewire): array {
                        $data['pageable_id'] = $livewire->ownerRecord->getKey();
                        $data['pageable_type'] = $livewire->ownerRecord->getMorphClass();
                        $data['site_id'] = $livewire->ownerRecord->site_id;

                        return $data;
                    })
                    ->after(static::afterAction(...)),
            ])
            ->filters([
                SelectFilter::make('language_id')
                    ->label(__('capell-admin::form.language'))
                    ->relationship(name: 'language', titleAttribute: 'name'),
                SelectFilter::make('type')
                    ->label(__('capell-admin::table.type'))
                    ->options(resolve(EnumPresentationRegistry::class)->options(UrlTypeEnum::class)),
            ])
            ->toolbarActions([
                DeleteBulkAction::make()
                    ->authorizeIndividualRecords('delete')
                    ->after(static::afterAction(...)),
            ])
            ->recordActions([
                EditAction::make()
                    ->mutateDataUsing(function (array $data, UrlsRelationManager $livewire): array {
                        $data['site_id'] = $livewire->ownerRecord->site_id;

                        return $data;
                    })
                    ->after(static::afterAction(...)),
            ]);
    }

    protected static function afterAction(UrlsRelationManager $livewire, ?PageUrl $record): void
    {
        $livewire->dispatch('refresh-alerts');
    }
}
