<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Page;

use Capell\Admin\Actions\Pages\BuildPageLayoutOptionsQueryAction;
use Capell\Admin\Data\RecordRelationshipCountData;
use Capell\Admin\Data\RecordStateData;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Components\Forms\CapellSelect;
use Capell\Admin\Filament\Concerns\HasCustomSelectOption;
use Capell\Admin\Filament\Resources\Layouts\LayoutResource;
use Capell\Admin\Filament\Resources\Layouts\Tables\LayoutsTable;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Models\Layout;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Closure;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;

class LayoutSelect extends CapellSelect
{
    use HasCustomSelectOption;

    protected ?Closure $modifyQueryUsing = null;

    /** @var array<int, Layout|null> */
    private array $layoutsLeftOutOfTheList = [];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::form.layout'))
            ->required()
            ->allowHtml()
            ->searchable()
            ->relationship(
                name: 'layout',
                titleAttribute: 'name',
                modifyQueryUsing: fn (Builder $query, ?string $search = null) => $this->applyAccessibleLayoutQuery($query)
                    ->select([
                        TableName::resolve('layouts') . '.*',
                        LayoutsTable::getUsesCountSelect($query, 'pages_count', withTrashed: false),
                    ])
                    ->when(
                        $search,
                        function (Builder $query, string $search): void {
                            $this->applySearchOrdering($query, $search);
                        },
                    )
                    ->when(
                        $this->modifyQueryUsing instanceof Closure,
                        fn (Builder $query): mixed => $this->evaluate($this->modifyQueryUsing, ['query' => $query]),
                    ),
            )
            ->rules([
                fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    if (blank($value)) {
                        return;
                    }

                    $layout = LayoutResource::getEloquentQuery()
                        ->whereKey($value)
                        ->first();

                    if (! $layout instanceof Layout) {
                        $fail(__('capell-admin::message.layout_not_accessible'));

                        return;
                    }

                    $siteId = $this->selectedSiteId();

                    if ($layout->site_id !== null && $layout->site_id !== (int) $siteId) {
                        $fail(__('capell-admin::message.layout_not_accessible'));
                    }
                },
            ])
            ->default(fn (): ?int => $this->selectableLayouts()->default()->value('id'))
            ->getOptionLabelFromRecordUsing(function (Layout $record): string {
                $pagesCountAttribute = $record->getAttributes()['pages_count'] ?? null;
                $hasPagesCount = is_numeric($pagesCountAttribute);
                $pagesCount = $hasPagesCount ? (int) $pagesCountAttribute : 0;
                $hasAuthoritativePagesCount = $hasPagesCount && $this->isUsageCountAuthoritative();

                $data = [
                    'label' => $record->name,
                    'states' => array_values(array_filter([
                        $record->status ? null : new RecordStateData(
                            key: 'disabled',
                            label: (string) __('capell-admin::form.disabled'),
                            description: (string) __('capell-admin::table.status'),
                            color: 'danger',
                            icon: Heroicon::OutlinedEyeSlash,
                            priority: 10,
                        ),
                        $hasAuthoritativePagesCount && $pagesCount === 0 ? new RecordStateData(
                            key: 'unused',
                            label: (string) __('capell-admin::table.layout_usage_unused'),
                            description: (string) __('capell-admin::table.layout_usage_unused_tooltip'),
                            color: 'warning',
                            icon: Heroicon::OutlinedExclamationTriangle,
                            priority: 20,
                        ) : null,
                    ])),
                    'relationships' => [
                        new RecordRelationshipCountData(
                            key: 'pages',
                            label: (string) __('capell-admin::table.total_pages'),
                            count: $pagesCount,
                            authoritative: $hasAuthoritativePagesCount,
                        ),
                    ],
                    // Once chosen, the field shows the layout's name alone; the helper text says who uses it.
                    'detailsInListOnly' => true,
                ];

                return static::getSelectOption($record, $data);
            })
            ->helperText(static fn (LayoutSelect $component): string => $component->usageText())
            ->hintAction($this->editLayoutAction());
    }

    /** The link is always there for people who may edit the layout; kept for forms that ask for it. */
    public function withEditLink(): static
    {
        return $this;
    }

    public function chosenLayout(): ?Layout
    {
        $selected = $this->getSelectedRecord();

        if ($selected instanceof Layout) {
            return $selected;
        }

        $layoutId = $this->getState();

        if (! is_numeric($layoutId)) {
            return null;
        }

        // A page can use a layout the list leaves out, such as one a package made for its own pages.
        return $this->layoutsLeftOutOfTheList[(int) $layoutId] ??= $this->layoutLeftOutOfTheList((int) $layoutId);
    }

    /** How many pages use the chosen layout, counting only sites this person works on. */
    public function usageText(): string
    {
        $layout = $this->chosenLayout();
        $pagesCount = $layout?->getAttributes()['pages_count'] ?? null;

        if (! is_numeric($pagesCount)) {
            return (string) __('capell-admin::generic.page_layout_select_info');
        }

        return $this->isUsageCountAuthoritative()
            ? trans_choice('capell-admin::generic.layout_used_by_pages', (int) $pagesCount)
            : trans_choice('capell-admin::generic.layout_used_by_pages_on_your_sites', (int) $pagesCount);
    }

    public function modifyQueryUsing(Closure $callback): static
    {
        $this->modifyQueryUsing = $callback;

        return $this;
    }

    public function getModifyQueryUsing(): ?Closure
    {
        return $this->modifyQueryUsing;
    }

    public function isOptionEligible(int $value): bool
    {
        return $this->selectableLayouts()->whereKey($value)->exists();
    }

    /** @return Builder<Layout> */
    private function selectableLayouts(): Builder
    {
        return BuildPageLayoutOptionsQueryAction::run($this->selectedSiteId())->when(
            $this->modifyQueryUsing instanceof Closure,
            fn (Builder $query): mixed => $this->evaluate($this->modifyQueryUsing, ['query' => $query]),
        );
    }

    /** Opens the chosen layout in a new tab, so words not yet saved in this form stay where they are. */
    private function editLayoutAction(): Action
    {
        return Action::make('editLayout')
            ->label(__('capell-admin::button.edit_layout'))
            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
            ->visible(static fn (LayoutSelect $component): bool => ($layout = $component->chosenLayout()) instanceof Layout
                && auth()->user()?->can('update', $layout) === true)
            ->url(
                static fn (LayoutSelect $component): ?string => ($layout = $component->chosenLayout()) instanceof Layout
                    ? AdminSurfaceLookup::resource(ResourceEnum::Layout)::getUrl('edit', ['record' => $layout])
                    : null,
                shouldOpenInNewTab: true,
            );
    }

    private function layoutLeftOutOfTheList(int $layoutId): ?Layout
    {
        /** @var Builder<Layout> $query */
        $query = LayoutResource::getEloquentQuery();
        $siteId = $this->selectedSiteId();

        return $query->withoutTrashed()
            ->select([
                TableName::resolve('layouts') . '.*',
                LayoutsTable::getUsesCountSelect($query, 'pages_count', withTrashed: false),
            ])
            ->where(static fn (Builder $query): Builder => $query->whereNull('site_id')
                ->when($siteId !== null, static fn (Builder $query): Builder => $query->orWhere('site_id', $siteId)))
            ->whereKey($layoutId)
            ->first();
    }

    private function selectedSiteId(): ?int
    {
        $siteId = $this->makeGetUtility()('site_id');
        $record = $this->getRecord();

        return filled($siteId) ? (int) $siteId : ($record instanceof Pageable
            ? $record->site_id
            : null);
    }

    private function isUsageCountAuthoritative(): bool
    {
        $actor = auth()->user();

        return $actor instanceof Authenticatable && SiteAccess::forActor($actor)->isGlobal();
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applySearchOrdering(Builder $query, string $search): void
    {
        $titleAttribute = $this->getRelationshipTitleAttribute();

        if ($titleAttribute === null) {
            return;
        }

        $column = $this->wrappedSearchColumn($query, $titleAttribute);
        $relevance = CapellDatabase::for($query->getModel())
            ->queryDialect()
            ->textRelevance(SqlFragment::raw($column), $search);

        $relevance->applyOrder($query->getQuery());

        $query->orderBy($titleAttribute);
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function wrappedSearchColumn(Builder $query, string $titleAttribute): string
    {
        if (! preg_match('/^[A-Za-z_]\w*(?:\.[A-Za-z_]\w*)?$/', $titleAttribute)) {
            return $query->getQuery()->getGrammar()->wrap($query->qualifyColumn('name'));
        }

        return $query->getQuery()->getGrammar()->wrap($query->qualifyColumn($titleAttribute));
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    private function applyAccessibleLayoutQuery(Builder $query): Builder
    {
        return $query->whereIn(
            $query->qualifyColumn($query->getModel()->getKeyName()),
            BuildPageLayoutOptionsQueryAction::run($this->selectedSiteId())->select('id'),
        );
    }
}
