<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Editor;

use BackedEnum;
use Capell\Admin\Actions\Widgets\EnforceAdvancedContentWidgetSettingsAction;
use Capell\Admin\Actions\Widgets\MergeContentWidgetSettingsAction;
use Capell\Admin\Actions\Widgets\NormalizeContentWidgetStateAction;
use Capell\Admin\Actions\Widgets\PruneBlankWidgetSettingsAction;
use Capell\Admin\Actions\Widgets\RegenerateContentWidgetIdentitiesAction;
use Capell\Admin\Actions\Widgets\ResolveBlockPickerMetadataAction;
use Capell\Admin\Contracts\Widgets\BlockPickerMetadataProvider;
use Capell\Admin\Data\Widgets\BlockPickerItemViewData;
use Capell\Admin\Exceptions\ContentWidgetStateTraversalLimitExceeded;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Components\Forms\Interactions\InteractionSettingsSchema;
use Capell\Admin\Filament\Components\Forms\Presentation\PresentationSettingsSchema;
use Capell\Admin\Filament\Components\Forms\Presentation\ResourceSettingsSchema;
use Capell\Admin\Support\Widgets\BlockPickerItemPresenter;
use Capell\Admin\Support\Widgets\BoundedContentWidgetStateTraversal;
use Capell\Admin\Support\Widgets\UnavailableContentWidgetState;
use Capell\Admin\Support\Widgets\WidgetDiscovery;
use Capell\Core\Models\BlockTemplate;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Override;
use Throwable;

class ContentBuilder extends Builder
{
    /** @var list<string> Keys of the built-in templates, which a stored template must not take. */
    public const array DEFAULT_TEMPLATE_KEYS = ['content_section', 'content_stack'];

    /**
     * @var array<string, array{label: string, blocks: list<array{type: string, data?: array<string, mixed>}|array<string, mixed>>}>|Closure|null
     */
    private array|Closure|null $blockTemplates = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::form.content'))
            ->collapsible()
            ->cloneable()
            ->cloneAction(fn (Action $action): Action => $action->action($this->cloneItem(...)))
            ->columnSpanFull()
            ->reorderableWithButtons()
            ->blockPickerColumns(['md' => 2])
            ->blockPickerWidth('2xl')
            ->addAction(fn (Action $action): Action => $action->outlined()->size('sm'))
            ->addActionLabel(__('capell-admin::button.add_content_block'))
            ->hintAction($this->insertBlockTemplateAction())
            ->default([['type' => 'content', 'data' => ['content' => '']]])
            ->afterStateHydrated(function (ContentBuilder $component): void {
                $component->hydrateItems();

                $state = $component->getRawState();
                $component->rawState($this->prepareStateForAuthoring(is_array($state) ? $state : []));
            })
            ->mutateDehydratedStateUsing(function (?array $state): array {
                $restoredState = UnavailableContentWidgetState::restore(
                    $state ?? [],
                    $this->registeredWidgetKeys(),
                );
                // Every form save passes through here, however the state was written.
                $enforcedState = EnforceAdvancedContentWidgetSettingsAction::run(
                    $this->storedContent(),
                    NormalizeContentWidgetStateAction::run($restoredState),
                );

                return $this->stripEmptyPresentationState($enforcedState);
            })
            ->extraItemActions([
                $this->settingsItemAction(),
            ])
            ->blocks($this->filamentWidgetsWithPresentationSettings());
    }

    public function withDefault(): static
    {
        $this->default([['type' => 'content', 'data' => ['content' => '']]]);

        return $this;
    }

    /**
     * @param  array<string, array{label: string, blocks: list<array{type: string, data?: array<string, mixed>}|array<string, mixed>>}>|Closure|null  $templates
     */
    public function blockTemplates(array|Closure|null $templates): static
    {
        $this->blockTemplates = $templates;

        return $this;
    }

    /**
     * @return array<string, array{label: string, blocks: list<array{type: string, data: array<string, mixed>}>}>
     */
    public function getBlockTemplates(?Builder $component = null): array
    {
        $configuredTemplates = $this->evaluate($this->blockTemplates) ?? $this->defaultBlockTemplates();

        if (! is_array($configuredTemplates)) {
            return [];
        }

        $templates = array_merge($configuredTemplates, $this->persistedBlockTemplates());

        // A block that may not appear at all is left out of the list of blocks to add, so no template brings it in either.
        $availableBlocks = collect(($component ?? $this)->getBlocks())
            ->reject(fn (Block $block): bool => $block->getMaxItems() === 0)
            ->map(fn (Block $block): string => $block->getName())
            ->mapWithKeys(fn (string $blockName): array => [$blockName => true])
            ->all();

        $resolved = [];

        foreach ($templates as $key => $template) {
            if (! is_string($key)) {
                continue;
            }

            $resolvedTemplate = $this->resolveBlockTemplate($template, $availableBlocks);

            if ($resolvedTemplate === null) {
                continue;
            }

            $resolved[$key] = $resolvedTemplate;
        }

        return $resolved;
    }

    /**
     * The blocks that may still be added. Filament counts what is there in a way that fails on empty or damaged content,
     * and the whole editor with it.
     *
     * @return array<Block>
     */
    #[Override]
    public function getBlockPickerBlocks(): array
    {
        $content = $this->getRawState();
        $types = array_filter(array_map(
            static fn (mixed $item): mixed => is_array($item) ? ($item['type'] ?? null) : null,
            is_array($content) ? $content : [],
        ), is_string(...));
        $used = array_count_values($types);

        return array_filter($this->getBlocks(), static function (Block $block) use ($used): bool {
            $maxItems = $block->getMaxItems();

            return $maxItems === null || ($used[$block->getName()] ?? 0) < $maxItems;
        });
    }

    /**
     * Renders the block picker with search, categories, icons, and concise
     * descriptions sourced from any contributed {@see BlockPickerMetadataProvider}
     * metadata. Every block keeps its exact `wire:click` add-block action,
     * key, and state; this only changes how the picker is presented.
     *
     * A block without contributed metadata still renders using its Filament
     * label and icon (or a generic fallback icon) under a shared "other
     * blocks" category, so packages that have not opted in never lose their
     * place in the picker.
     *
     * @param  array<int, Block>  $blocks
     * @param  array<string, ?int> | int | null  $columns
     */
    #[Override]
    protected function generateBlockPickerHtml(
        Action $action,
        array $blocks,
        string $key,
        string $triggerHtml,
        Alignment|string|null $actionAlignment = null,
        ?string $afterItem = null,
        array|int|null $columns = null,
        Width|string|null $width = null,
    ): string {
        $items = $this->blockPickerItems($action, $blocks, $key, $afterItem);

        $presenter = new BlockPickerItemPresenter;
        $fallbackCategory = __('capell-admin::form.block_picker_uncategorized');

        return view('capell-admin::filament.forms.editor.block-picker', [
            'trigger' => new HtmlString($triggerHtml),
            'actionAlignment' => $actionAlignment,
            'width' => $width,
            'categories' => $presenter->group($items, $fallbackCategory),
            'allHaystacks' => array_map(
                static fn (BlockPickerItemViewData $item): string => $item->searchHaystack,
                $items,
            ),
        ])->render();
    }

    /**
     * @return array<array-key, mixed>
     */
    private function storedContent(): array
    {
        // A builder that is not attached to a schema has no record to read.
        if (! isset($this->container)) {
            return [];
        }

        $record = $this->getRecord();
        $attribute = Str::afterLast($this->getName(), '.');

        // A new translation resolves to its owner's record, which holds no content of its own.
        if (! $record instanceof Model || ! array_key_exists($attribute, $record->getAttributes())) {
            return [];
        }

        $content = $record->getAttribute($attribute);

        if (is_string($content)) {
            $content = json_decode($content, true);
        }

        return is_array($content) ? $content : [];
    }

    /**
     * @param  array<int, Block>  $blocks
     * @return list<BlockPickerItemViewData>
     */
    private function blockPickerItems(Action $action, array $blocks, string $key, ?string $afterItem): array
    {
        $metadata = ResolveBlockPickerMetadataAction::run();
        $presenter = new BlockPickerItemPresenter;
        $fallbackCategory = __('capell-admin::form.block_picker_uncategorized');

        $items = [];

        foreach ($blocks as $block) {
            if (! $block instanceof Block) {
                continue;
            }

            $blockName = $block->getName();

            $items[] = $presenter->present(
                blockName: $blockName,
                filamentLabel: $this->blockLabelValue($block),
                filamentIcon: $this->blockIconValue($block),
                metadata: $metadata[$blockName] ?? null,
                wireClickAction: $this->blockPickerWireClickAction($action, $blockName, $key, $afterItem),
                fallbackCategory: $fallbackCategory,
                fallbackIcon: 'heroicon-o-squares-2x2',
            );
        }

        return $items;
    }

    private function blockPickerWireClickAction(Action $action, string $blockName, string $key, ?string $afterItem): string
    {
        $arguments = ['block' => $blockName];

        if (filled($afterItem)) {
            $arguments['afterItem'] = $afterItem;
        }

        return sprintf(
            "mountAction('%s', %s, { schemaComponent: '%s' })",
            $action->getName(),
            Js::from($arguments),
            $key,
        );
    }

    private function blockLabelValue(Block $block): string
    {
        $label = $block->getLabel();

        return is_string($label) ? $label : strip_tags($label->toHtml());
    }

    private function blockIconValue(Block $block): ?string
    {
        $icon = $block->getIcon();

        return match (true) {
            is_string($icon) => $icon,
            $icon instanceof BackedEnum => (string) $icon->value,
            default => null,
        };
    }

    /**
     * @param  array<string, bool>  $availableBlocks
     * @return array{label: string, blocks: list<array{type: string, data: array<string, mixed>}>}|null
     */
    private function resolveBlockTemplate(mixed $template, array $availableBlocks): ?array
    {
        if (! is_array($template)
            || ! is_string($template['label'] ?? null)
            || ! is_array($template['blocks'] ?? null)) {
            return null;
        }

        $resolvedBlocks = [];

        foreach ($template['blocks'] as $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            $data = is_array($block) ? ($block['data'] ?? []) : null;

            if (! is_string($type) || ! isset($availableBlocks[$type]) || ! is_array($data)) {
                return null;
            }

            $resolvedBlocks[] = [
                'type' => $type,
                'data' => $data,
            ];
        }

        if ($resolvedBlocks === []) {
            return null;
        }

        return [
            'label' => $template['label'],
            'blocks' => $resolvedBlocks,
        ];
    }

    /**
     * @return array<int, Block>
     */
    private function filamentWidgetsWithPresentationSettings(): array
    {
        $blocks = collect(CapellAdmin::getFilamentWidgets())
            ->map(function (Block $block): Block {
                $childComponents = $this->rawDefaultChildComponents($block);

                if ($block->getName() === 'content') {
                    return $block->schema(fn (): array => $this->resolveChildComponents($block, $childComponents));
                }

                return $block->schema(
                    fn (): array => [
                        ...$this->resolveChildComponents($block, $childComponents),
                    ],
                );
            })
            ->values()
            ->all();

        $blocks[] = Block::make(UnavailableContentWidgetState::PLACEHOLDER_TYPE)
            ->label(__('capell-admin::widget.unavailable'))
            ->icon('heroicon-o-exclamation-triangle')
            // It stands in for a block that is no longer installed. There is nothing to add.
            ->maxItems(0)
            ->schema([
                Text::make(__('capell-admin::widget.unavailable_help')),
            ]);

        return $blocks;
    }

    private function insertBlockTemplateAction(): Action
    {
        return Action::make('insertBlockTemplate')
            ->label(__('capell-admin::button.insert_block_template'))
            ->icon('heroicon-o-sparkles')
            ->link()
            ->modalHeading(__('capell-admin::heading.insert_block_template'))
            ->modalSubmitActionLabel(__('capell-admin::button.insert_template'))
            ->visible(fn (Builder $component): bool => $this->getBlockTemplateOptions($component) !== [])
            ->schema([
                Select::make('template')
                    ->label(__('capell-admin::form.block_template'))
                    ->options(fn (): array => $this->getBlockTemplateOptions($this))
                    ->required()
                    ->native(false),
            ])
            ->action(function (array $data, Builder $component): void {
                $templateKey = $data['template'] ?? null;

                if (! is_string($templateKey)) {
                    return;
                }

                $template = $this->getBlockTemplates($component)[$templateKey] ?? null;

                if (! is_array($template)) {
                    return;
                }

                $state = $component->getState();

                if (! is_array($state)) {
                    $state = [];
                }

                foreach ($template['blocks'] as $block) {
                    $state[(string) Str::uuid()] = $block;
                }

                $component->state($this->prepareStateForAuthoring($state));
            });
    }

    private function settingsItemAction(): Action
    {
        return Action::make('settings')
            ->label(__('capell-admin::form.settings'))
            ->icon('heroicon-o-cog-6-tooth')
            ->modalHeading(__('capell-admin::heading.container_widget_settings'))
            ->modalSubmitActionLabel(__('capell-admin::button.done'))
            ->visible(fn (array $arguments, Builder $component): bool => $this->hasSettingsForItem($arguments, $component))
            ->schema([
                ...InteractionSettingsSchema::make('interactions'),
                ...PresentationSettingsSchema::make('presentation'),
                ...ResourceSettingsSchema::make('resources'),
            ])
            ->fillForm(fn (array $arguments, Builder $component): array => $this->settingsFormState($arguments, $component))
            ->action(function (array $arguments, array $data, Builder $component): void {
                $state = $component->getState();
                $itemKey = $arguments['item'] ?? null;

                if (! is_string($itemKey) || ! isset($state[$itemKey]) || ! is_array($state[$itemKey])) {
                    return;
                }

                $widgetData = is_array($state[$itemKey]['data'] ?? null)
                    ? $state[$itemKey]['data']
                    : [];
                $state[$itemKey]['data'] = MergeContentWidgetSettingsAction::run($widgetData, $data);

                $component->state($state);
            });
    }

    /** @param array<string, mixed> $arguments */
    private function cloneItem(array $arguments, Builder $component): void
    {
        $itemKey = $arguments['item'] ?? null;
        $items = $component->getRawState();

        if ((! is_string($itemKey) && ! is_int($itemKey))
            || ! is_array($items)
            || ! is_array($items[$itemKey] ?? null)) {
            return;
        }

        $clonedItem = RegenerateContentWidgetIdentitiesAction::run($items[$itemKey]);
        $newItemKey = $component->generateUuid();

        if ($newItemKey) {
            $items[$newItemKey] = $clonedItem;
        } else {
            $items[] = $clonedItem;
        }

        $component->rawState($items);
        $component->collapsed(false, shouldMakeComponentCollapsible: false);
        $component->callAfterStateUpdated();
        if ($component->shouldPartiallyRenderAfterActionsCalled()) {
            $component->partiallyRender();
        }
    }

    /**
     * @return array<string, string>
     */
    private function getBlockTemplateOptions(Builder $component): array
    {
        return collect($this->getBlockTemplates($component))
            ->mapWithKeys(fn (array $template, string $key): array => [$key => $template['label']])
            ->all();
    }

    /**
     * @return array<string, array{label: string, blocks: list<array{type: string, data: array<string, mixed>}>}>
     */
    private function defaultBlockTemplates(): array
    {
        return [
            'content_section' => [
                'label' => __('capell-admin::form.block_template_content_section'),
                'blocks' => [
                    ['type' => 'content', 'data' => ['content' => '']],
                ],
            ],
            'content_stack' => [
                'label' => __('capell-admin::form.block_template_content_stack'),
                'blocks' => [
                    ['type' => 'content', 'data' => ['content' => '']],
                    ['type' => 'content', 'data' => ['content' => '']],
                ],
            ],
        ];
    }

    /**
     * @return array<string, array{label: string, blocks: list<array{type: string, data: array<string, mixed>}>}>
     */
    private function persistedBlockTemplates(): array
    {
        try {
            if (! resolve(RuntimeSchemaState::class)->hasTable((new BlockTemplate)->getTable())) {
                return [];
            }

            return BlockTemplate::query()
                ->enabled()
                ->orderBy('name')
                ->get()
                ->mapWithKeys(function (BlockTemplate $template): array {
                    $rawBlocks = is_array($template->blocks) ? $template->blocks : [];

                    $blocks = [];

                    foreach ($rawBlocks as $rawBlock) {
                        if (! is_array($rawBlock)) {
                            continue;
                        }

                        $blocks[] = [
                            'type' => is_string($rawBlock['type'] ?? null) ? $rawBlock['type'] : '',
                            'data' => is_array($rawBlock['data'] ?? null) ? $rawBlock['data'] : [],
                        ];
                    }

                    return [
                        $template->key => [
                            'label' => $template->name,
                            'blocks' => $blocks,
                        ],
                    ];
                })
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function hasSettingsForItem(array $arguments, Builder $component): bool
    {
        $itemKey = $arguments['item'] ?? null;

        if (! is_string($itemKey)) {
            return false;
        }

        $item = $component->getRawItemState($itemKey);

        return ! in_array(
            $item['type'] ?? null,
            ['content', UnavailableContentWidgetState::PLACEHOLDER_TYPE],
            true,
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function settingsFormState(array $arguments, Builder $component): array
    {
        $itemKey = $arguments['item'] ?? null;

        if (! is_string($itemKey)) {
            return [];
        }

        $item = $component->getRawItemState($itemKey);
        $state = $item['data']['__capell'] ?? null;

        return is_array($state) ? $state : [];
    }

    private function rawDefaultChildComponents(Block $block): mixed
    {
        return Closure::bind(
            fn (): mixed => $this->childComponents['default'] ?? [],
            $block,
            $block,
        )();
    }

    /**
     * @return array<int, mixed>
     */
    private function resolveChildComponents(Block $block, mixed $childComponents): array
    {
        $components = $childComponents instanceof Closure
            ? $block->evaluate($childComponents)
            : $childComponents;

        if ($components instanceof Schema) {
            return $components->getComponents();
        }

        return is_array($components) ? $components : [];
    }

    /**
     * @param  array<int|string, mixed>  $state
     * @return array<int|string, mixed>
     */
    private function stripEmptyPresentationState(array $state): array
    {
        $registeredWidgetKeys = array_fill_keys($this->registeredWidgetKeys(), true);

        try {
            $state = BoundedContentWidgetStateTraversal::transform(
                $state,
                fn (array $node): array => $this->stripWidgetPresentationNode(
                    $node,
                    $registeredWidgetKeys,
                ),
                static fn (array $node): bool => ! is_string($node['type'] ?? null)
                    || isset($registeredWidgetKeys[$node['type']]),
            );
        } catch (ContentWidgetStateTraversalLimitExceeded) {
            return array_values($state);
        }

        return array_values($state);
    }

    /**
     * @param  array<int|string, mixed>  $state
     * @param  array<string, true>  $registeredWidgetKeys
     * @return array<int|string, mixed>
     */
    private function stripWidgetPresentationNode(array $state, array $registeredWidgetKeys): array
    {
        $widgetKey = $state['type'] ?? null;

        if (is_string($widgetKey) && isset($registeredWidgetKeys[$widgetKey])) {
            $capellState = $state['data']['__capell'] ?? null;

            if (is_array($capellState)) {
                $capellState = $this->stripEmptyOptionalSettings($capellState);

                if ($capellState === []) {
                    unset($state['data']['__capell']);
                } else {
                    $state['data']['__capell'] = $capellState;
                }
            }
        }

        return $state;
    }

    /**
     * @param  array<int|string, mixed>  $state
     * @return array<int|string, mixed>
     */
    private function prepareStateForAuthoring(array $state): array
    {
        $normalizedState = NormalizeContentWidgetStateAction::run($state);

        return UnavailableContentWidgetState::prepare($normalizedState, $this->registeredWidgetKeys());
    }

    /** @return list<string> */
    private function registeredWidgetKeys(): array
    {
        return array_keys(resolve(WidgetDiscovery::class)->registeredWidgets());
    }

    /**
     * @param  array<int|string, mixed>  $capellState
     * @return array<int|string, mixed>
     */
    private function stripEmptyOptionalSettings(array $capellState): array
    {
        foreach (['presentation', 'interactions', 'resources'] as $optionalSettingsKey) {
            $value = $capellState[$optionalSettingsKey] ?? null;

            if (! is_array($value)) {
                continue;
            }

            $value = PruneBlankWidgetSettingsAction::run($value);

            if ($value === []) {
                unset($capellState[$optionalSettingsKey]);

                continue;
            }

            $capellState[$optionalSettingsKey] = $value;
        }

        return $capellState;
    }
}
