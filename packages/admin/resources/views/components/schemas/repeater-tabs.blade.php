@php
    use Capell\Admin\Contracts\Support\FlagIconRenderer;
    use Filament\Support\Facades\FilamentAsset;

    $items = $getItems();

    $addAction = $getAction($getAddActionName());
    $addAllAction = $getAction('add-all');
    $isAllAction = $addAllAction && $addAllAction->isVisible();
    $isCollapsible = $isCollapsible();
    $isAddable = $isAddable() && $addAction->isVisible();
    $isCompact = $isCompact();
    $isContained = $isContained();
    $isDeletable = $isDeletable();
    $isVertical = $isVertical();
    $hasItemLabels = $hasItemLabels();
    $fieldWrapperView = $getFieldWrapperView();
    $key = $getKey();
    $statePath = $getStatePath();
    $livewireKey = $getLivewireKey();

    $createItems = $getCreateItems();
    $activeTab = $getActiveTab();
    $syncActiveTab = $isActiveTabSyncedWithServer()
        ? '$watch(\'tab\', value => $wire.set(' . \Illuminate\Support\Js::from($getActiveTabStatePath()) . ', value))'
        : '';
    $alpineData = 'capellRepeaterTabs({ activeTab: $wire.$entangle(' . \Illuminate\Support\Js::from($getActiveTabStatePath()) . ') })';
    $refreshTabs = '$event.detail.statePath === ' . \Illuminate\Support\Js::from($statePath) . ' ? refresh($event.detail.tabId) : null';
    $label = $getLabel();
    $flagIconRenderer = app(FlagIconRenderer::class);
@endphp

<x-dynamic-component
    :component="$fieldWrapperView"
    :field="$field"
    x-load
    x-load-src="{{ FilamentAsset::getAlpineComponentSrc('capell-repeater-tabs', 'capell-admin') }}"
    :x-data="$alpineData"
    :x-on:refresh-tabs.window="$refreshTabs"
    :x-init="$syncActiveTab"
    x-cloak
    wire:key="{{ $livewireKey }}.nav"
    :attributes="
        $attributes->merge($getExtraAttributes(), escape: false)
            ->class([
                'fi-fo-repeater flex min-w-0 max-w-full flex-col gap-y-0',
            ])
    "
>
    <input
        x-model="tab"
        type="hidden"
    />
    @if ($items)
        <div
            @class([
                'fi-sc-tabs',
                'fi-contained' => $isContained,
                'flex max-w-full min-w-0 flex-col' => $isContained && ! $isVertical,
                'fi-vertical flex max-w-full min-w-0 flex-row items-stretch' => $isVertical,
            ])
            wire:key="{{ $livewireKey }}.container"
        >
            <x-filament::tabs
                :label="$label"
                :contained="$isContained"
                :vertical="$isVertical"
                role="tablist"
                aria-orientation="{{ $isVertical ? 'vertical' : 'horizontal' }}"
                x-ref="tablist"
                x-on:keydown="keydown($event)"
                x-on:focusin="tablistHasFocus = true"
                x-on:focusout="blur($event)"
                x-cloak
            >
                @foreach ($items as $itemKey => $item)
                    @php
                        $tab = $getTabPresentation($itemKey);
                    @endphp

                    <x-filament::tabs.item
                        :alpine-active="'tab === ' . $loop->iteration"
                        :icon="$tab['isFlagIcon'] ? null : $tab['icon']"
                        :badge="$tab['badge']"
                        :badge-color="$tab['badgeColor']"
                        :title="$tab['badgeTooltip']"
                        role="tab"
                        data-tab-index="{{ $loop->iteration }}"
                        aria-selected="{{ $activeTab === $loop->iteration ? 'true' : 'false' }}"
                        tabindex="{{ $activeTab === $loop->iteration ? '0' : '-1' }}"
                        id="{{ $item->getLivewireKey() }}.tab"
                        aria-controls="{{ $item->getLivewireKey() }}.panel"
                        wire:key="{{ $item->getLivewireKey() }}.nav"
                        x-bind:aria-selected="tab === {{ $loop->iteration }}"
                        x-on:click.stop="activate({{ $loop->iteration }})"
                        x-on:focus="focusedTab = {{ $loop->iteration }}"
                        x-bind:tabindex="(focusedTab ?? tab) === {{ $loop->iteration }} ? 0 : -1"
                    >
                        <span
                            class="inline-flex min-w-0 items-center gap-1.5 whitespace-nowrap"
                        >
                            @if ($tab['isFlagIcon'])
                                {!!
                                    $flagIconRenderer->render(
                                        $tab['icon'],
                                        $tab['label'],
                                        attributes: ['class' => 'text-sm'],
                                    )
                                !!}
                            @endif

                            <span class="truncate"> {{ $tab['label'] }} </span>
                        </span>
                    </x-filament::tabs.item>
                @endforeach

                @if ($isAddable || $isDeletable)
                    <div
                        @class(['flex items-center', 'ms-auto' => ! $isVertical, 'mt-auto pt-2' => $isVertical])
                    >
                        <x-filament::dropdown placement="bottom-end">
                            <x-slot name="trigger">
                                <x-filament::icon-button
                                    color="gray"
                                    icon="heroicon-m-ellipsis-vertical"
                                    size="sm"
                                    :label="__('capell-admin::generic.actions')"
                                />
                            </x-slot>
                            <x-filament::dropdown.list>
                                @if (count($items) > 1 && ($translateAction = $getAction('translate')) && $translateAction->isVisible())
                                    {{ $translateAction }}
                                @endif

                                @if ($isAddable && $createItems)
                                    <div
                                        class="relative"
                                        x-data="{
                                            isCollapsed: true,
                                        }"
                                    >
                                        <x-filament::dropdown.list.item
                                            x-on:click.stop="isCollapsed = ! isCollapsed"
                                            icon="heroicon-o-square-2-stack"
                                            icon-color="gray"
                                        >
                                            {{ __('filament-forms::components.repeater.actions.clone.label') }}
                                        </x-filament::dropdown.list.item>

                                        <div
                                            class="fi-dropdown-panel z-10 w-full rounded-lg bg-white ring-1 ring-gray-950/5 transition md:absolute md:top-0 md:right-full md:max-w-[14rem] md:shadow-lg dark:divide-white/5 dark:bg-gray-900 dark:ring-white/10"
                                            x-show="! isCollapsed"
                                        >
                                            <x-filament::dropdown.list>
                                                @foreach ($createItems as $item)
                                                    {{ $getAction('cloneItem')->arguments(['key' => $key, 'language_id' => $item['id']])->label($item['label'])->icon($getCreateItemIcon($item)) }}
                                                @endforeach
                                            </x-filament::dropdown.list>
                                        </div>
                                    </div>
                                @endif

                                @if ($isDeletable)
                                    {{ $getAction('deleteItem')->arguments(['key' => $key]) }}
                                @endif

                                @if ($isAddable && $createItems)
                                    <x-filament::dropdown placement="bottom">
                                        <x-slot name="trigger">
                                            <x-filament::dropdown.list.item
                                                :color="$addAction->getColor()"
                                                :icon="$addAction->getIcon()"
                                                size="sm"
                                                outlined
                                                wire:loading.attr="disabled"
                                            >
                                                {{ $getAddActionLabel() }}
                                            </x-filament::dropdown.list.item>
                                        </x-slot>
                                        <x-filament::dropdown.list>
                                            {{ $isAllAction ? $addAllAction : null }}

                                            @foreach ($createItems as $createItem)
                                                {{ $addAction(['language_id' => $createItem['id']])->grouped()->label($createItem['label'])->icon($getCreateItemIcon($createItem)) }}
                                            @endforeach
                                        </x-filament::dropdown.list>
                                    </x-filament::dropdown>
                                @endif
                            </x-filament::dropdown.list>
                        </x-filament::dropdown>
                    </div>
                @endif
            </x-filament::tabs>

            {{-- The status sentence is also a tooltip on the tab; touch and keyboard users need it as text. --}}
            @if (! $isVertical)
                <div
                    aria-live="polite"
                    @class([
                        'px-6' => $isContained && ! $isCompact,
                        'px-10' => $isContained && $isCompact,
                    ])
                >
                    @foreach ($items as $itemKey => $item)
                        @php
                            $status = $getTabPresentation($itemKey);
                        @endphp

                        @if (filled($status['badgeTooltip']))
                            <x-filament::callout
                                :color="$status['badgeColor'] ?? 'gray'"
                                class="mt-3"
                                x-show="tab === {{ $loop->iteration }}"
                                x-cloak
                            >
                                <x-slot name="footer">
                                    <ul class="list-disc ps-4 text-sm">
                                        <li>{{ $status['badgeTooltip'] }}</li>
                                        @foreach ($status['missing'] as $missingField)
                                            <li>{{ $missingField }}</li>
                                        @endforeach
                                    </ul>

                                    @if ($tabAction = $getTabAction($itemKey))
                                        <div class="mt-2">{{ $tabAction }}</div>
                                    @endif
                                </x-slot>
                            </x-filament::callout>
                        @endif
                    @endforeach
                </div>
            @endif

            <div @class(['min-w-0 flex-1' => $isVertical])>
                @if (($missingItems = $getMissingItems()) !== [])
                    <div
                        data-missing-languages
                        @class([
                            'mt-3 flex flex-wrap items-center gap-2',
                            'px-6' => $isContained && ! $isCompact,
                            'px-10' => $isContained && $isCompact,
                        ])
                    >
                        <span class="text-sm text-gray-600 dark:text-gray-400">
                            {{ __('capell-admin::translation_review.not_translated_yet') }}
                        </span>
                        @foreach ($missingItems as $missingItem)
                            {{ $addAction(['language_id' => $missingItem['id']])->button()->outlined()->label($missingItem['label'])->icon($getCreateItemIcon($missingItem)) }}
                        @endforeach
                    </div>
                @endif

                @foreach ($items as $itemKey => $item)
                    @php
                        $id = $item->getLivewireKey() . '.panel';
                    @endphp

                    {{-- Panels resolve their index from the DOM: Alpine's morph skips attribute patching on a shown element, so an index written into the markup goes stale when a translation is removed. --}}
                    <div
                        x-bind:class="{
                        'fi-active': isActive($el),
                    }"
                        x-on:expand="activate(panelIndex($el))"
                        x-show="isActive($el)"
                        x-bind:aria-hidden="! isActive($el)"
                        x-bind:hidden="! isActive($el)"
                        @if ($activeTab !== $loop->iteration) hidden @endif
                        aria-hidden="{{ $activeTab === $loop->iteration ? 'false' : 'true' }}"
                        @if (filled($itemDirection = $getItemDirection($itemKey))) dir="{{ $itemDirection }}" @endif
                        x-cloak
                        {{
                        $attributes
                            ->merge([
                                'aria-labelledby' => $item->getLivewireKey() . '.tab',
                                'id' => $id,
                                'role' => 'tabpanel',
                                'tabindex' => '0',
                                'wire:key' => $item->getLivewireKey() . '.item',
                            ], escape: false)
                            ->merge($getExtraAttributes(), escape: false)
                            ->class([
                                'fi-sc-tabs-tab max-w-full min-w-0',
                                'fi-active' => $activeTab === $loop->iteration,
                            ])
                    }}
                    >
                        <div
                            @class([
                        'max-w-full min-w-0' => $isContained,
                        'p-4' => $isContained && $isCompact,
                    ])
                        >
                            @if ($isVertical && ($tabAction = $getTabAction($itemKey)))
                                <div class="mb-4">{{ $tabAction }}</div>
                            @endif

                            {{ $item }}
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    @elseif ($isAddable && $createItems)
        <div
            x-ref="emptyState"
            @class([
            'flex max-w-full min-w-0 flex-col gap-y-4',
            'p-4' => $isCompact,
        ])
        >
            <div class="flex flex-col gap-y-1">
                <h3
                    class="text-base leading-6 font-semibold text-gray-950 dark:text-white"
                >
                    {{ $label ?? __('capell-admin::generic.content') }}
                </h3>

                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ __('capell-admin::generic.repeater_tabs_empty_description') }}
                </p>
            </div>

            <div class="flex justify-start">
                <x-filament::dropdown
                    width="xs"
                    teleport
                    placement="top"
                >
                    <x-slot name="trigger">
                        <x-filament::button
                            :color="$addAction->getColor()"
                            :icon="$addAction->getIcon()"
                            size="sm"
                            outlined
                            wire:loading.attr="disabled"
                        >
                            {{ $getAddActionLabel() }}
                        </x-filament::button>
                    </x-slot>
                    <x-filament::dropdown.list>
                        {{ $isAllAction ? $addAllAction : null }}

                        @foreach ($createItems as $createItem)
                            {{ $addAction(['language_id' => $createItem['id']])->grouped()->label($createItem['label'])->icon($getCreateItemIcon($createItem)) }}
                        @endforeach
                    </x-filament::dropdown.list>
                </x-filament::dropdown>
            </div>
        </div>
    @endif
</x-dynamic-component>
