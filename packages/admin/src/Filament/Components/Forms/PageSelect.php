<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Aimeos\Nestedset\NestedSet;
use Capell\Admin\Actions\Pages\BuildPageRelationshipCountsAction;
use Capell\Admin\Actions\Pages\ResolvePageAvailabilityStateAction;
use Capell\Admin\Contracts\Extenders\PageTableExtender;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Actions\HintEditAction;
use Capell\Admin\Filament\Concerns\HasCustomSelectOption;
use Capell\Admin\Filament\Resources\Pages\Schemas\PageForm;
use Capell\Admin\Support\Pages\PageAddressReasons;
use Capell\Admin\Support\Search\AppliesNameSearchRelevance;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\AssetEnum;
use Capell\Core\Enums\BlueprintGroupEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Override;

class PageSelect extends CapellSelect
{
    use AppliesNameSearchRelevance;
    use HasCustomSelectOption;

    protected null|string|Closure $pageGroup = null;

    protected null|string|Closure $pageType = null;

    protected ?string $parentPageType = null;

    private ?Closure $modifySelectOptionsQueryUsing = null;

    private ?int $eligibilityOptionId = null;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::form.page'))
            ->searchable()
            ->allowHtml()
            ->getSearchResultsUsing(function (self $component, ?Model $record, Get $get, string $search): array {
                $site_id = $get('site_id') ?? ($record instanceof Site ? $record->id : null);

                return $component->getPageOptions(
                    site_id: $site_id,
                    search: $search,
                );
            })
            ->getOptionLabelUsing(function (?int $value): ?string {
                if ($value === null) {
                    return null;
                }

                $page = SiteAccess::current()->query(Page::class)
                    ->with(['pageUrls', 'ancestors'])
                    ->withCount(['children' => fn (Builder $query): Builder => SiteAccess::current()->scope($query), 'pageUrls'])
                    ->whereKey($value)
                    ->first();

                if (! $page instanceof Page) {
                    return null;
                }

                $this->preparePageOptionLabels(new Collection([$page]));

                return $this->pageOptionLabel($page);
            })
            ->options(function (self $component, ?Model $record, Get $get): array {
                $site_id = $get('site_id') ?? ($record instanceof Site ? $record->id : null);

                return $component->getPageOptions(
                    site_id: $site_id,
                );
            });
    }

    public function getPageType(): ?string
    {
        return $this->evaluate($this->pageType);
    }

    public function isOptionEligible(int $value): bool
    {
        $siteId = $this->makeGetUtility()('site_id');
        $record = $this->getRecord();
        $previousId = $this->eligibilityOptionId;
        $this->eligibilityOptionId = $value;

        try {
            return array_key_exists($value, $this->getPageOptions(
                site_id: filled($siteId) ? (int) $siteId : ($record instanceof Site ? $record->id : null),
            ));
        } finally {
            $this->eligibilityOptionId = $previousId;
        }
    }

    public function modifySelectOptionsQueryUsing(?Closure $callback): static
    {
        $this->modifySelectOptionsQueryUsing = $callback;

        return $this;
    }

    public function pageType(string|Closure $pageType): static
    {
        $this->pageType = $pageType;

        return $this;
    }

    public function pageGroup(string|Closure $pageGroup): static
    {
        $this->pageGroup = $pageGroup;

        return $this;
    }

    public function parentPageType(string $pageType): static
    {
        $this->parentPageType = $pageType;

        return $this;
    }

    public function withCreateForm(): Select
    {
        $asset = CapellCore::getAsset(AssetEnum::Page);

        $adminAsset = CapellAdmin::getAsset(AssetEnum::Page);

        $createOptionUsing = $this->getCreateOptionUsing();

        return $this->createOptionAction(
            fn (Action $action): Action => $this->modifyCreateAction($action)
                ->fillForm(fn (): array => in_array($adminAsset->defaultDataAction, [null, '', '0'], true) ? [] : $adminAsset->defaultDataAction::run()),
        )
            ->createOptionForm(
                fn (Schema $schema): Schema => $adminAsset->formClass::configure(
                    $schema->operation('createOption')->model($this->assetModelClass($asset->model)),
                ),
            )
            ->createOptionUsing(function (Select $component, array $data) use ($asset, $adminAsset, $createOptionUsing): int|string {
                $page = in_array($adminAsset->createAction, [null, '', '0'], true)
                    ? $component->evaluate($createOptionUsing)
                    : $adminAsset->createAction::run($data);

                Notification::make()
                    ->title(__('capell-admin::message.asset_created_successfully', ['name' => $asset->name]))
                    ->body(e($page->name))
                    ->send();

                return $page->getKey();
            })
            ->getOptionLabelFromRecordUsing(fn (Model $record): string => $record instanceof Pageable ? static::getSelectOption($record) : '');
    }

    public function withEditForm(): self
    {
        return $this->editOptionForm(function (?int $state, Schema $schema): ?Schema {
            if ($state === null || $state === 0) {
                return null;
            }

            return PageForm::configure($schema->operation('editOption'));
        })
            ->editOptionAction(
                // The oldest Filament 5 that Capell allows does not tie this action to its field by itself.
                fn (Action $action, self $component): Action => $action
                    ->schemaComponent($component)
                    ->modalHeading(function (self $component, ?int $state): ?HtmlString {
                        if ($state === null || $state === 0) {
                            return null;
                        }

                        $selectedRecord = $component->getSelectedRecord();

                        if (! $selectedRecord instanceof Pageable) {
                            return null;
                        }

                        $blueprint = $selectedRecord->blueprint;
                        if ($blueprint === null) {
                            return null;
                        }

                        $title = Str::title($blueprint->name);

                        return new HtmlString(__('capell-admin::heading.edit_page_record', ['name' => e($title)]));
                    })
                    ->modalWidth(Width::ScreenLarge)
                    ->visible(fn (?int $state): bool => (bool) $state)
                    ->successNotificationTitle(
                        fn (Action $action): string => __(
                            'capell-admin::notification.updated_successfully',
                            ['name' => $this->modalHeadingText($action)],
                        ),
                    )
                    ->after(function (Action $action): void {
                        $action->success();
                    }),
            )
            ->fillEditOptionActionFormUsing(static function (self $component): array {
                $record = $component->getSelectedRecord();

                return $record?->attributesToArray() ?? [];
            })
            ->getSelectedRecordUsing(
                static fn (Select $component, ?int $state): ?Model => SiteAccess::current()->query(Page::class)->find($state),
            );
    }

    public function withHintEditAction(): static
    {
        return $this->hintAction(
            HintEditAction::make('edit-page')
                ->visible(fn (null|string|int $state, string $operation): bool => $operation !== 'create' && filled($state))
                ->url(function (null|string|int $state): ?string {
                    if ($state === 0 || ($state === '' || $state === '0') || $state === null) {
                        return null;
                    }

                    /** @var class-string<Page> $model */
                    $model = Page::class;

                    /** @var ?Page $page */
                    $page = SiteAccess::current()->query($model)->withWhereHas('blueprint:id,admin')->find($state);

                    if ($page === null) {
                        return null;
                    }

                    return GetEditPageResourceUrlAction::run($page);
                }),
        );
    }

    /**
     * @return array<int|string, string>
     */
    protected function getPageOptions(?int $site_id = null, ?string $search = null): array
    {
        $relations = [
            'pageUrls',
            'site.siteDomains',
            'ancestors' => fn (BuilderContract $query): BuilderContract => $query instanceof Builder
            ? $this->applyPageTableExtenders($query)
            : $query,
        ];

        $pageType = $this->getPageType();

        $pageGroup = $this->pageGroup;

        $parentPageType = $this->parentPageType;

        /** @var class-string<Page> $model */
        $model = Page::class;

        $query = SiteAccess::current()->query($model)->select([
            TableName::resolve('pages') . '.id',
            TableName::resolve('pages') . '.name',
            TableName::resolve('pages') . '.site_id',
            TableName::resolve('pages') . '.parent_id',
            TableName::resolve('pages') . '._lft',
            TableName::resolve('pages') . '._rgt',
        ])
            ->when($this->eligibilityOptionId !== null, fn (Builder $query): Builder => $query->whereKey($this->eligibilityOptionId))
            ->when(
                $this->modifySelectOptionsQueryUsing,
                fn (Builder $query): mixed => $this->evaluate($this->modifySelectOptionsQueryUsing, ['query' => $query]),
            )
            ->whereHas(
                'blueprint',
                function (BuilderContract $query) use ($pageGroup, $pageType): BuilderContract {
                    $query->where(
                        fn (BuilderContract $query): BuilderContract => $query->whereNot('group', BlueprintGroupEnum::System->value)
                            ->orWhereNull('group'),
                    );

                    if ($pageGroup !== null) {
                        $this->applyPageGroupConstraint($query, $pageGroup);
                    }

                    if ($pageType !== null) {
                        $query->where('key', $pageType);
                    }

                    return $query;
                },
            )
            ->when(
                $site_id,
                fn (Builder $query): Builder => $query->where('site_id', $site_id),
            )
            ->when(
                $parentPageType,
                fn (Builder $query): Builder => $query->whereHas(
                    'parent.blueprint',
                    fn (BuilderContract $query): BuilderContract => $query->where('key', $parentPageType),
                ),
            )
            ->when(
                $search,
                fn (Builder $query, string $search): Builder => self::applyNameSearchRelevance(
                    $query->whereLike(TableName::resolve('pages') . '.name', sprintf('%%%s%%', $search)),
                    $search,
                ),
                fn (Builder $query): Builder => $query->limit(10),
            );

        /** @var Builder<Model> $query */
        $query = $this->applyPageTableExtenders($query);

        $pages = $query
            ->with($relations)
            ->withCount(['children' => fn (Builder $query): Builder => SiteAccess::current()->scope($query), 'pageUrls'])
            ->orderBy('site_id')
            ->orderBy(NestedSet::LFT, 'asc')
            ->get();

        $limit = $this->getOptionsLimit();

        $total = $query->count();

        if ($total > $limit) {
            $pages->pop();
            $this->disableOptionWhen(fn (string $value): bool => $value === '' || $value === '0');
        }

        $options = [];

        resolve(PageAddressReasons::class)->prepare($pages);
        /** @var Collection<int, Page> $pages */
        $this->preparePageOptionLabels($pages);
        $pages->each(function (Page $page) use (&$options, $site_id): void {
            $options[$page->getKey()] = $this->pageOptionLabel($page, $site_id);
        });

        if ($total > $limit) {
            $options[''] = __('capell-admin::form.more_results', ['count' => $total - $limit]);
        }

        return $options;
    }

    /**
     * Reads, for all of these pages at once, what their labels need.
     *
     * @param  Collection<int, Page>  $pages
     */
    protected function preparePageOptionLabels(Collection $pages): void {}

    protected function pageOptionLabel(Page $page, ?int $site_id = null): string
    {
        $label = '';

        if (($site_id === null || $site_id === 0) && $page->relationLoaded('site')) {
            $label .= $page->site->name . ' » ';
        }

        if ($page->ancestors->isNotEmpty()) {
            $label .= $page->ancestors->pluck('name')
                ->map(fn (string $item): string => Str::limit($item, 30))
                ->implode(' » ')
                . ' » ';
        }

        $label .= Str::limit($page->name, 40);

        return static::getSelectOption($page, [
            'label' => $label,
            'states' => array_values(array_filter([
                ResolvePageAvailabilityStateAction::run($page)->state(),
            ])),
            'relationships' => BuildPageRelationshipCountsAction::run($page)->counts(),
        ]);
    }

    private function modalHeadingText(Action $action): string
    {
        $heading = $action->getModalHeading();

        return $heading instanceof Htmlable ? $heading->toHtml() : $heading;
    }

    private function applyPageGroupConstraint(BuilderContract $query, string|Closure $pageGroup): BuilderContract
    {
        if (is_string($pageGroup)) {
            return $query->adminResource($pageGroup);
        }

        $this->evaluate($pageGroup, ['query' => $query]);

        return $query;
    }

    private function modifyCreateAction(Action $action): Action
    {
        return $action->slideOver()
            ->modalWidth(Width::ScreenLarge)
            ->closeModalByClickingAway(false)
            ->successNotificationTitle(
                fn (Action $action): string => __(
                    'capell-admin::notification.created_successfully',
                    ['name' => $this->modalHeadingText($action)],
                ),
            )
            ->after(function (Action $action): void {
                $action->success();
            });
    }

    /**
     * @return class-string<Model>|null
     */
    private function assetModelClass(mixed $model): ?string
    {
        return is_string($model) && is_subclass_of($model, Model::class) ? $model : null;
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    private function applyPageTableExtenders(Builder $query): Builder
    {
        foreach (app()->tagged(PageTableExtender::TAG) as $extender) {
            if ($extender instanceof PageTableExtender) {
                $query = $extender->modifyQuery($query);
            }
        }

        return $query;
    }
}
