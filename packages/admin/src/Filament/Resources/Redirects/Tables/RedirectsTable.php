<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Redirects\Tables;

use Capell\Admin\Actions\Redirects\TestRedirectAction;
use Capell\Admin\Enums\RedirectHitCountBucketEnum;
use Capell\Admin\Filament\Actions\ForceDeleteBulkAction;
use Capell\Admin\Filament\Components\Tables\Actions\EditAction;
use Capell\Admin\Filament\Components\Tables\Columns\DateColumn;
use Capell\Admin\Filament\Components\Tables\Columns\IdentifierColumn;
use Capell\Admin\Filament\Components\Tables\Columns\LanguageColumn;
use Capell\Admin\Filament\Components\Tables\Columns\StatusIconColumn;
use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\Resources\Languages\LanguageResource;
use Capell\Admin\Filament\Resources\Redirects\Support\RedirectTestNotification;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Support\Enums\EnumPresentationRegistry;
use Capell\Admin\Support\Redirects\RedirectHealthRequestCache;
use Capell\Admin\Support\Redirects\RedirectSourceUrl;
use Capell\Core\Enums\RedirectStatusCodeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\RedirectHealthSnapshot;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class RedirectsTable implements TableConfigurator
{
    public static function configure(Table $table): Table
    {
        return ListKit::collapsibleFilters($table, 4)
            ->modifyQueryUsing(
                fn (Builder $query): Builder => $query->with(['language', 'site.defaultDomain', 'siteDomain', 'pageable', 'redirectHealthSnapshot']),
            )
            ->defaultSort('created_at', 'desc')
            ->columns(static::getTableColumns())
            ->filters(static::getTableFilters())
            ->recordActions([
                self::openAction(),
                self::testAction(),
                EditAction::make()
                    ->modalHeading(__('capell-admin::generic.edit_redirect'))
                    ->visible(fn (PageUrl $record): bool => $record->is_manual),
                ActionGroup::make([
                    Action::make('edit-site')
                        ->label(__('capell-admin::button.edit_site'))
                        ->icon('heroicon-o-building-storefront')
                        ->url(fn (PageUrl $record): ?string => self::siteEditUrl($record))
                        ->hidden(fn (PageUrl $record): bool => self::siteEditUrl($record) === null),
                    Action::make('edit-language')
                        ->label(__('capell-admin::button.edit'))
                        ->icon('heroicon-o-language')
                        ->authorize(fn (PageUrl $record): bool => self::canEditLanguage($record))
                        ->schema(fn (Schema $schema): Schema => LanguageResource::form($schema->model(Language::class)))
                        ->fillForm(fn (PageUrl $record): array => self::language($record)?->attributesToArray() ?? [])
                        ->action(fn (PageUrl $record, array $data): bool => self::language($record)?->update($data) ?? false)
                        ->slideOver()
                        ->hidden(fn (PageUrl $record): bool => ! self::canEditLanguage($record)),
                    DeleteAction::make(),
                ])
                    ->color('gray'),
            ])
            ->toolbarActions([
                self::testSelectedAction(),
                DeleteBulkAction::make()
                    ->authorizeIndividualRecords('delete'),
                RestoreBulkAction::make()
                    ->authorizeIndividualRecords('restore'),
                ForceDeleteBulkAction::make(),
            ])
            ->emptyStateHeading(__('capell-admin::generic.no_redirects'))
            ->emptyStateDescription(__('capell-admin::generic.no_redirects_description'))
            ->emptyStateIcon('heroicon-o-arrow-path');
    }

    /**
     * Narrows health snapshots to those that found a chain or a loop.
     *
     * @param  Builder<RedirectHealthSnapshot>  $snapshot
     */
    public static function healthProblems(Builder $snapshot): void
    {
        $snapshot->where(fn (Builder $problems): Builder => $problems->where('has_chain', true)->orWhere('has_loop', true));
    }

    /** @return array<int, mixed> */
    protected static function getTableFilters(): array
    {
        return [
            SelectFilter::make('status_code')
                ->label(__('capell-admin::table.status_code'))
                ->options(resolve(EnumPresentationRegistry::class)->options(RedirectStatusCodeEnum::class)),
            TernaryFilter::make('is_manual')
                ->label(__('capell-admin::table.is_manual'))
                ->trueLabel(__('capell-admin::generic.manual'))
                ->falseLabel(__('capell-admin::generic.auto'))
                ->queries(
                    true: fn (Builder $query): Builder => $query->where('is_manual', true),
                    false: fn (Builder $query): Builder => $query->where('is_manual', false),
                    blank: fn (Builder $query): Builder => $query,
                ),
            SelectFilter::make('site_id')
                ->label(__('capell-admin::form.site'))
                ->relationship(
                    name: 'site',
                    titleAttribute: 'name',
                    modifyQueryUsing: fn (Builder $query): Builder => SiteAccess::current()->scope($query, 'id'),
                ),
            SelectFilter::make('language_id')
                ->label(__('capell-admin::form.language'))
                ->relationship(name: 'language', titleAttribute: 'name'),
            TernaryFilter::make('status')
                ->label(__('capell-admin::table.status'))
                ->trueLabel(__('capell-admin::generic.active'))
                ->falseLabel(__('capell-admin::generic.disabled'))
                ->queries(
                    true: fn (Builder $query): Builder => $query->enabled(),
                    false: fn (Builder $query): Builder => $query->where('status', false),
                    blank: fn (Builder $query): Builder => $query,
                ),
            TrashedFilter::make(),
            SelectFilter::make('hit_count_bucket')
                ->label(__('capell-admin::table.hit_count_bucket'))
                ->options(RedirectHitCountBucketEnum::options())
                ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                    'none' => $query->where('hit_count', 0),
                    'any' => $query->where('hit_count', '>', 0),
                    'ten_plus' => $query->where('hit_count', '>=', 10),
                    default => $query,
                }),
            SelectFilter::make('health')
                ->label(__('capell-admin::redirects.health_filter'))
                ->options([
                    'needs_attention' => __('capell-admin::redirects.health_needs_attention'),
                    'no_problems' => __('capell-admin::redirects.health_no_problems'),
                ])
                ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                    'needs_attention' => $query->whereHas('redirectHealthSnapshot', self::healthProblems(...)),
                    'no_problems' => $query->whereHas('redirectHealthSnapshot', fn (Builder $snapshot): Builder => $snapshot->where('has_chain', false)->where('has_loop', false)),
                    default => $query,
                }),
        ];
    }

    /** @return array<int, mixed> */
    protected static function getTableColumns(): array
    {
        return [
            IdentifierColumn::make('id'),
            TextColumn::make('url')
                ->label(__('capell-admin::table.source_url'))
                ->sortable()
                ->searchable()
                ->size('sm')
                ->wrap(),
            TextColumn::make('target_url')
                ->label(__('capell-admin::table.target_url'))
                ->searchable()
                ->size('sm')
                ->wrap()
                ->description(fn (PageUrl $record): ?string => self::targetDescription($record))
                ->placeholder(__('capell-admin::generic.auto_resolved')),
            TextColumn::make('status_code')
                ->label(__('capell-admin::table.status_code'))
                ->badge()
                ->sortable(),
            TextColumn::make('is_manual')
                ->label(__('capell-admin::table.is_manual'))
                ->formatStateUsing(fn (bool $state): string => $state
                    ? __('capell-admin::generic.manual')
                    : __('capell-admin::generic.auto'))
                ->badge()
                ->color(fn (bool $state): string => $state ? 'primary' : 'gray')
                ->toggleable(),
            LanguageColumn::make('language')
                ->toggleable(),
            StatusIconColumn::make('status')
                ->toggleable(false),
            TextColumn::make('hit_count')
                ->label(__('capell-admin::table.hit_count'))
                ->sortable()
                ->numeric()
                ->toggleable(),
            DateColumn::make('last_hit_at')
                ->label(__('capell-admin::table.last_hit_at'))
                ->toggleable(),
            TextColumn::make('chain_warning')
                ->label(__('capell-admin::table.chain_warning'))
                ->state(fn (PageUrl $record): string => self::redirectHealthState($record))
                ->badge()
                ->color(fn (string $state): string => $state === __('capell-admin::table.chain_warning_detected') ? 'warning' : 'gray')
                ->toggleable(),
            TextColumn::make('creator.name')
                ->label(__('capell-admin::table.created_by'))
                ->toggleable(isToggledHiddenByDefault: true),
            DateColumn::make('created_at')
                ->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    private static function openAction(): Action
    {
        return Action::make('open-source')
            ->label(__('capell-admin::redirects.open'))
            ->tooltip(__('capell-admin::redirects.open_tooltip'))
            ->icon('heroicon-o-arrow-top-right-on-square')
            ->iconButton()
            ->color('gray')
            ->url(fn (PageUrl $record): ?string => RedirectSourceUrl::for($record), shouldOpenInNewTab: true)
            ->hidden(fn (PageUrl $record): bool => $record->trashed() || RedirectSourceUrl::for($record) === null);
    }

    private static function testAction(): Action
    {
        return Action::make('test-redirect')
            ->label(__('capell-admin::redirects.test'))
            ->tooltip(__('capell-admin::redirects.test_tooltip'))
            ->icon('heroicon-o-signal')
            ->iconButton()
            ->color('gray')
            ->authorize(fn (PageUrl $record): bool => Gate::allows('update', $record))
            ->hidden(fn (PageUrl $record): bool => $record->trashed())
            ->action(function (PageUrl $record): void {
                RedirectTestNotification::forResult(TestRedirectAction::run($record))->send();
            });
    }

    private static function testSelectedAction(): BulkAction
    {
        return BulkAction::make('test-redirects')
            ->label(__('capell-admin::redirects.test_selected'))
            ->icon('heroicon-o-signal')
            ->color('gray')
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-signal')
            ->modalDescription(__('capell-admin::redirects.test_selected_modal_description', [
                'hops' => TestRedirectAction::MAX_HOPS,
                'limit' => RedirectTestNotification::BULK_LIMIT,
            ]))
            ->authorizeIndividualRecords('update')
            ->action(function (Collection $records): void {
                $tested = $records->take(RedirectTestNotification::BULK_LIMIT);
                $results = array_values($tested
                    ->map(fn (PageUrl $record): array => ['url' => $record->url, 'result' => TestRedirectAction::run($record)])
                    ->all());

                RedirectTestNotification::forSummary($results, $records->count() - $tested->count())->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    private static function redirectHealthState(PageUrl $record): string
    {
        $redirectHealth = self::redirectHealthFor($record);

        if (! is_object($redirectHealth) || ! property_exists($redirectHealth, 'has_chain')) {
            return __('capell-admin::table.chain_warning_unknown');
        }

        return $redirectHealth->has_chain === true
            ? __('capell-admin::table.chain_warning_detected')
            : __('capell-admin::table.chain_warning_none');
    }

    private static function siteEditUrl(PageUrl $record): ?string
    {
        $site = $record->getRelationValue('site');

        return $site instanceof Site && SiteResource::canEdit($site)
            ? SiteResource::getUrl('edit', ['record' => $site])
            : null;
    }

    private static function language(PageUrl $record): ?Language
    {
        $language = $record->getRelationValue('language');

        return $language instanceof Language && ! $language->trashed() ? $language : null;
    }

    private static function canEditLanguage(PageUrl $record): bool
    {
        $language = self::language($record);

        return $language instanceof Language && LanguageResource::canEdit($language);
    }

    private static function targetDescription(PageUrl $record): ?string
    {
        $pageable = $record->getRelationValue('pageable');

        if (! is_object($pageable) || ! property_exists($pageable, 'name')) {
            return null;
        }

        return is_string($pageable->name) ? $pageable->name : null;
    }

    private static function redirectHealthFor(PageUrl $record): ?object
    {
        return resolve(RedirectHealthRequestCache::class)->for($record);
    }
}
