<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Redirects;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Concerns\HasConfiguredForm;
use Capell\Admin\Filament\Concerns\HasConfiguredTable;
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKitChart;
use Capell\Admin\Filament\ListKit\ListKitTile;
use Capell\Admin\Filament\Resources\Redirects\Pages\ManageRedirects;
use Capell\Admin\Filament\Resources\Redirects\Schemas\RedirectForm;
use Capell\Admin\Filament\Resources\Redirects\Tables\RedirectsTable;
use Capell\Admin\Filament\Resources\SiteScopedResource;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\RedirectHitDay;
use Carbon\CarbonImmutable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Gate;
use Override;
use UnitEnum;

class RedirectResource extends SiteScopedResource implements DeclaresListKit
{
    use HasConfiguredForm;
    use HasConfiguredTable;

    /** Days the hits chart covers. */
    public const int HIT_CHART_DAYS = 30;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnRight;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ArrowUturnRight;

    protected static string $formConfigurator = RedirectForm::class;

    protected static string $tableConfigurator = RedirectsTable::class;

    protected static ?int $navigationSort = 9;

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return static::getFormConfigurator()::configure($schema);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return static::getTableConfigurator()::configure($table);
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('type', UrlTypeEnum::Redirect)
            ->with([
                'language',
                'site',
            ])
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    /**
     * @return class-string<PageUrl>
     */
    #[Override]
    public static function getModel(): string
    {
        return PageUrl::class;
    }

    /**
     * A page's own URLs are edited from the page, so an editor holds PageUrl permissions
     * without ever managing redirects. The sidebar entry is for people who may delete
     * them, which an editor cannot; an owner can switch it back on for a role.
     */
    #[Override]
    public static function shouldRegisterNavigation(): bool
    {
        $access = resolve(UserAccess::class);
        $user = auth()->user();

        return parent::shouldRegisterNavigation()
            && ($access->isGlobalAdministrator($user) || $access->hasPermission($user, ResourceEnum::PageUrl->permission('delete')));
    }

    /** The model is shared with page addresses, which people who write pages may add. */
    #[Override]
    public static function getCreateAuthorizationResponse(): Response
    {
        return Gate::inspect('createRedirect', static::getModel());
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroupEnum::Website;
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('capell-admin::navigation.redirects');
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return __('capell-admin::model_labels.redirects');
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return __('capell-admin::model_labels.redirect');
    }

    /**
     * The redirects the list shows the actor, without deleted ones (the list hides them
     * until the deleted filter is used).
     *
     * @return Builder<PageUrl>
     */
    #[Override]
    public static function listKitQuery(): Builder
    {
        /** @var Builder<PageUrl> $query */
        $query = static::getEloquentQuery()->setEagerLoads([]);

        return $query->whereNull($query->getModel()->qualifyColumn('deleted_at'));
    }

    /** @return list<ListKitTile> */
    #[Override]
    public static function listKitTiles(): array
    {
        return [
            ListKitTile::make('total')
                ->label(__('capell-admin::redirects.stats_total'))
                ->icon('heroicon-o-arrow-uturn-right'),
            ListKitTile::make('active')
                ->label(__('capell-admin::redirects.stats_active'))
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->query(fn (Builder $query): Builder => $query->where($query->qualifyColumn('status'), true))
                ->filters(['status' => ['value' => '1']]),
            ListKitTile::make('inactive')
                ->label(__('capell-admin::redirects.stats_inactive'))
                ->icon('heroicon-o-pause-circle')
                ->color('gray')
                ->query(fn (Builder $query): Builder => $query->where($query->qualifyColumn('status'), false))
                ->filters(['status' => ['value' => '0']]),
            ListKitTile::make('unused')
                ->label(__('capell-admin::redirects.stats_unused'))
                ->icon('heroicon-o-eye-slash')
                ->color('warning')
                ->query(fn (Builder $query): Builder => $query->where($query->qualifyColumn('hit_count'), 0))
                ->filters(['hit_count_bucket' => ['value' => 'none']]),
        ];
    }

    /** Hits per UTC day over the last 30 days, from the daily counts the redirect recorder keeps. */
    #[Override]
    public static function listKitChart(): ?ListKitChart
    {
        $hitDays = new RedirectHitDay;

        if (! $hitDays->getConnection()->getSchemaBuilder()->hasTable($hitDays->getTable())) {
            return null;
        }

        $today = CarbonImmutable::now('UTC')->startOfDay();

        return ListKitChart::make()
            ->heading(__('capell-admin::redirects.hits_chart_heading'))
            ->data(fn (Builder $query): array => self::hitsPerDay($query, $today));
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ManageRedirects::route('/'),
        ];
    }

    /**
     * @param  Builder<Model>  $redirects
     * @return array{labels: list<string>, series: list<array{label: string, data: list<int>}>}
     */
    private static function hitsPerDay(Builder $redirects, CarbonImmutable $today): array
    {
        $start = $today->subDays(self::HIT_CHART_DAYS - 1);

        /** @var array<string, int> $byDay */
        $byDay = RedirectHitDay::query()
            ->whereIn('page_url_id', $redirects->select($redirects->qualifyColumn('id')))
            ->where('day', '>=', $start->toDateString())
            ->groupBy('day')
            ->selectRaw('day, sum(hits) as total')
            ->toBase()
            ->get()
            ->mapWithKeys(static fn (object $row): array => [
                mb_substr(is_string($row->day ?? null) ? $row->day : '', 0, 10) => is_numeric($row->total ?? null) ? (int) $row->total : 0,
            ])
            ->all();

        $labels = [];
        $hits = [];

        for ($day = $start; $day->lessThanOrEqualTo($today); $day = $day->addDay()) {
            $labels[] = $day->translatedFormat('j M');
            $hits[] = $byDay[$day->toDateString()] ?? 0;
        }

        return ['labels' => $labels, 'series' => [['label' => (string) __('capell-admin::redirects.hits_chart_dataset'), 'data' => $hits]]];
    }
}
