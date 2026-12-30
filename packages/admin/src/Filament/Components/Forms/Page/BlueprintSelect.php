<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Page;

use Capell\Admin\Filament\Components\Forms\BlueprintSelect as BaseBlueprintSelect;
use Capell\Admin\Filament\Contracts\HasPageResource;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Actions\KeepPageBuiltFromBlocksAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\BlueprintGroupEnum;
use Capell\Core\Enums\BlueprintSubjectEnum;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Contracts\Blueprintable;
use Capell\Core\Models\Page;
use Capell\Core\Support\BlueprintSubjectRegistry;
use Closure;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Component as LivewireComponent;
use Override;

class BlueprintSelect extends BaseBlueprintSelect
{
    protected null|string|Closure $pageGroup = null;

    protected null|bool|Closure $withSystemTypes = null;

    #[Override]
    protected function setUp(?string $label = null): void
    {
        parent::setUp($label);

        $this->subject(BlueprintSubjectEnum::Page->getKey());

        $this->modifySelectOptionsQueryUsing(
            /**
             * @param  Builder<Blueprint>  $query
             */
            function (Builder $query, LivewireComponent $livewire, ?Model $record): Builder {
                $group = 'page';

                if ($this->pageGroup !== null) {
                    $group = $this->evaluate($this->pageGroup);
                } elseif (method_exists($livewire, 'getResource')) {
                    $resource = $livewire->getResource();

                    if (is_string($resource) && ($livewire instanceof HasPageResource || is_a($resource, PageResource::class, true)) && method_exists($resource, 'getResourceName')) {
                        $group = $resource::getResourceName();
                    }
                }

                // Match the generic Pages resource's legacy group alias.
                if ($group === 'page') {
                    $group = BlueprintGroupEnum::Default->value;
                }

                $groups = [];

                if ($group) {
                    $groups[] = $group;
                }

                if ($this->hasSystemPages() && $this->subjectAllowsSystemGroup()) {
                    $groups[] = BlueprintGroupEnum::System->value;
                }

                if ($groups === []) {
                    return $query;
                }

                // A package's own pages, such as a list of articles, have a type this list does not offer for a
                // new page. The page keeps it, so its name shows and the page can be saved.
                $current = $record instanceof Blueprintable ? $record->getAttribute('blueprint_id') : null;

                return $query->where(
                    fn (Builder $query): Builder => $query->whereIn('group', $groups)
                        ->orWhereNull('group')
                        ->when($current !== null, fn (Builder $query): Builder => $query->orWhere($query->qualifyColumn('id'), $current)),
                );
            },
        );

        $this->afterEditOptionActionUpdated(function (self $component, Action $action, Pageable $record): void {
            $actionData = $action->getData();
            $contentStructure = $actionData['meta']['content_structure']
                ?? $actionData['meta.content_structure']
                ?? null;

            if ($contentStructure !== null && $record->blueprint?->content_structure !== $contentStructure
                && ! ($record instanceof Page && $contentStructure !== ContentStructure::Blocks && KeepPageBuiltFromBlocksAction::holdsMoreThanText($record))) {
                $livewire = $component->getLivewire();
                if ($livewire instanceof EditPage) {
                    $livewire->pageTypeContentStructureUpdated($contentStructure);
                }
            }
        });
    }

    public function withSystemTypes(bool|callable $callback): self
    {
        $this->withSystemTypes = is_bool($callback)
            ? $callback
            : $callback(...);

        return $this;
    }

    public function pageGroup(string|Closure $pageGroup): self
    {
        $this->pageGroup = $pageGroup;

        return $this;
    }

    protected function hasSystemPages(): bool
    {
        if (is_callable($this->withSystemTypes)) {
            return $this->evaluate($this->withSystemTypes);
        }

        return $this->withSystemTypes ?? true;
    }

    /**
     * Whether the configured subject declares the system blueprint group.
     *
     * The descriptor decides: a subject that never has system blueprints must
     * not have the group widened into its option query. An unregistered subject
     * (uninstalled package) declares nothing, so the group is left out.
     */
    protected function subjectAllowsSystemGroup(): bool
    {
        $subjectKey = $this->getBlueprint();

        if ($subjectKey === null) {
            return false;
        }

        return resolve(BlueprintSubjectRegistry::class)
            ->descriptorOrNull($subjectKey)
            ?->allowsGroup(BlueprintGroupEnum::System) ?? false;
    }
}
