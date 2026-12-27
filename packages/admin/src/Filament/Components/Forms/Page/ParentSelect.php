<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Page;

use Capell\Admin\Actions\Pages\BuildParentLanguageEligibilityAction;
use Capell\Admin\Actions\Pages\ResolvePageAvailabilityStateAction;
use Capell\Admin\Contracts\Extenders\PageTableExtender;
use Capell\Admin\Data\Pages\ParentLanguageEligibilityData;
use Capell\Admin\Filament\Components\Forms\PageSelect;
use Capell\Admin\Filament\Support\HelperText;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Closure;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Override;

class ParentSelect extends PageSelect
{
    private ?Schema $relationshipSchema = null;

    /** @var array<string, true> The names that more than one page of a site has. */
    private array $sharedNames = [];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->hintIcon(fn (): ?string => HelperText::enabled() ? 'heroicon-m-question-mark-circle' : null, tooltip: __('capell-admin::generic.parent_page_info'))
            ->helperText(fn (Get $get): string|Htmlable|null => $this->languageHelp($get))
            ->modifySelectOptionsQueryUsing(fn (Builder $query): Builder => $this->modifyParentQuery($query))
            ->rules([
                fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                    if (blank($value)) {
                        return;
                    }

                    $parent = SiteAccess::current()->query(Page::class)
                        ->whereKey($value)
                        ->first();

                    if (! $parent instanceof Page) {
                        $fail(__('capell-admin::message.parent_page_not_accessible'));

                        return;
                    }

                    $siteId = $get('site_id');
                    if (blank($siteId)) {
                        $record = $this->getRecord();
                        $siteId = $record instanceof Pageable ? $record->site_id : null;
                    }

                    if ($siteId !== null && $parent->site_id !== (int) $siteId) {
                        $fail(__('capell-admin::message.parent_page_not_accessible'));

                        return;
                    }

                    $translations = TranslationsRepeater::withoutUnwritten($this->getRootContainer(), ['translations' => $get('translations')])['translations'];
                    $eligibility = BuildParentLanguageEligibilityAction::run((int) $value, is_numeric($siteId) ? (int) $siteId : null, is_array($translations) ? $translations : []);
                    if (! $eligibility->compatible) {
                        $fail($eligibility->missingLanguages === []
                            ? __('capell-admin::parent_languages.unsupported_language')
                            : __('capell-admin::parent_languages.missing', ['languages' => implode(', ', $eligibility->missingLanguages)]));
                    }
                },
            ])
            ->hidden(function (Get $get): bool {
                $typeId = $get('blueprint_id');
                if ($typeId === null || $typeId === 0) {
                    return false;
                }

                $type = Blueprint::query()->pageType()->find($typeId);

                if ($type === null) {
                    return true;
                }

                return ($type->admin['without_parent_page'] ?? false) === true;
            });
    }

    #[Override]
    public function pageGroup(string|Closure $pageGroup): static
    {
        // The generic Pages workspace permits hierarchy across content groups.
        $this->pageGroup = is_string($pageGroup) && in_array($pageGroup, ['page', 'default'], true)
            ? null
            : $pageGroup;

        return $this;
    }

    public function setupRelation(string $relation, Schema $schema): self
    {
        $this->relationshipSchema = $schema;

        return $this;
    }

    public function qualifiedForeignKeyName(string $key): self
    {
        return $this;
    }

    /** @param  Collection<int, Page>  $pages */
    #[Override]
    protected function preparePageOptionLabels(Collection $pages): void
    {
        if ($pages->isEmpty()) {
            return;
        }

        $this->sharedNames = SiteAccess::current()->query(Page::class)
            ->whereIn('site_id', $pages->pluck('site_id')->unique()->all())
            ->whereIn('name', $pages->pluck('name')->unique()->all())
            ->groupBy('site_id', 'name')
            ->havingRaw('count(*) > 1')
            ->get(['site_id', 'name'])
            ->mapWithKeys(fn (Page $page): array => [$this->nameKey($page) => true])
            ->all();
    }

    /** The page's name, and its path only when another page has the same name. */
    #[Override]
    protected function pageOptionLabel(Page $page, ?int $site_id = null): string
    {
        $site = ($site_id === null || $site_id === 0) && $page->relationLoaded('site') ? $page->site->name . ' » ' : '';

        return static::getSelectOption($page, [
            'label' => $site . Str::limit($page->name, 40),
            'note' => isset($this->sharedNames[$this->nameKey($page)]) ? $this->pathOf($page) : '',
            'states' => array_values(array_filter([ResolvePageAvailabilityStateAction::run($page)->state()])),
        ]);
    }

    private function nameKey(Page $page): string
    {
        return $page->site_id . '|' . Str::lower($page->name);
    }

    private function pathOf(Page $page): string
    {
        return (string) ($page->pageUrls->first()->url ?? $page->ancestors->pluck('name')->push($page->name)->implode(' » '));
    }

    private function languageEligibility(Get $get): ?ParentLanguageEligibilityData
    {
        $parentId = $get($this->getName());
        if (! is_numeric($parentId)) {
            return null;
        }

        $siteId = $get('site_id') ?? ($this->getRecord() instanceof Page ? $this->getRecord()->site_id : null);
        $translations = TranslationsRepeater::withoutUnwritten($this->getRootContainer(), ['translations' => $get('translations')])['translations'];

        return BuildParentLanguageEligibilityAction::run(
            (int) $parentId,
            is_numeric($siteId) ? (int) $siteId : null,
            is_array($translations) ? $translations : [],
        );
    }

    /** Nothing while all is well. The general explanation lives in the hint tooltip. */
    private function languageHelp(Get $get): string|Htmlable|null
    {
        $eligibility = $this->languageEligibility($get);

        if (! $eligibility instanceof ParentLanguageEligibilityData || $eligibility->compatible) {
            return null;
        }

        if (! $eligibility->accessible) {
            return (string) __('capell-admin::parent_languages.inaccessible');
        }

        if ($eligibility->missingLanguages === []) {
            return (string) __('capell-admin::parent_languages.unsupported_language');
        }

        /** @var view-string $view */
        $view = 'capell-admin::components.forms.parent-language-gap';

        return new HtmlString(view($view, [
            'message' => __('capell-admin::parent_languages.missing', ['languages' => implode(', ', $eligibility->missingLanguages)]),
            'parentUrl' => $eligibility->editUrl,
        ])->render());
    }

    /**
     * @param  Builder<Page>  $query
     * @return Builder<Page>
     */
    private function modifyParentQuery(Builder $query): Builder
    {
        $base = $query;

        foreach (app()->tagged(PageTableExtender::TAG) as $extender) {
            if ($extender instanceof PageTableExtender) {
                $base = $extender->modifyQuery($base);
            }
        }

        /** @var Builder<Page> $base */
        $record = $this->getRecord();

        if ($record instanceof Page) {
            $descendantIds = $record->descendants?->pluck('id')->toArray();
            $operation = $this->relationshipSchema?->getOperation();

            $base = $base->when(
                $operation !== 'replicate',
                fn (Builder $q): Builder => $q->where(TableName::resolve('pages') . '.id', '!=', $record->id),
            )
                ->when(
                    $descendantIds !== null && count($descendantIds) > 0,
                    fn (Builder $q): Builder => $q->whereNotIn(TableName::resolve('pages') . '.id', $descendantIds),
                );
        }

        return $base;
    }
}
