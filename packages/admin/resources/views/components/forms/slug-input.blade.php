@php
    $statePath = $getStatePath();
    $relativeStatePath = $getStatePath(false);
    $wireModelAttribute = $applyStateBindingModifiers('wire:model');
    $recordUrl = $getRecordUrl();
    $otherAddresses = $getOtherAddresses();
@endphp

@once
    {{--
        The page title/slug FusedGroup renders a hidden `slug_auto_update_disabled`
        field as its real last child, so Filament's "divider on every row except
        the last" rule still paints a bottom border on the visible slug row. That
        square 1px line clashes with the group's rounded bottom corners. Drop it
        from the last visible row (the one immediately followed by the hidden field).
    --}}
    <style>
        .page-title-with-slug-input .fi-sc.fi-grid > .fi-grid-col:has(+ .fi-grid-col.fi-hidden) {
            border-bottom-width: 0;
        }
    </style>
@endonce

<div
    id="{{ $getId() }}-permalink"
    class="filament-seo-slug-input-wrapper px-2 py-1.5"
>
    <div
        x-data="{
            context: @js($getContext()),
            initialState: @js($getState()),
            fullBaseUrl: @js($getFullBaseUrl()),
            rootBaseUrl: @js($getDisplayBaseUrl('/')),
            basePath: @js($getBasePath()),
            autoUpdateDisabledStatePath: @js($getAutoUpdateDisabledStatePath()),
            editing: false,
            openingState: '',
            openingManualState: false,
            modified: false,
            init() {
                this.$wire.watch('{{ $statePath }}', (value) => {
                    this.modified = value !== this.initialState
                })

                $wire.$hook('commit', ({ commit, succeed }) => {
                    succeed(() => {
                        if (commit.calls[0]?.method !== 'save') {
                            return
                        }
                        this.initialState = this.$get('{{ $relativeStatePath }}')
                        this.modified = false
                    })
                })
            },
            initModification() {
                this.openingState = this.currentSlug()
                this.openingManualState = this.autoUpdateDisabledStatePath !== null
                    && Boolean(this.$get(this.autoUpdateDisabledStatePath))
                this.editing = true
                this.$nextTick(() => this.$refs.slugInput?.focus())
            },
            submitModification() {
                let state = this.currentSlug().trim()
                let slug = state === '/' ? '/' : state
                    .normalize('NFD')
                    .replace(/[\u0300-\u036f]/g, '')
                    .toLowerCase()
                    .trim()
                    .replace(/[^a-z0-9_]+/g, '-')
                    .replace(/^-+|-+$/g, '')
                this.updateAutoUpdateDisabled(slug)
                this.$set('{{ $relativeStatePath }}', slug)
                this.modified = slug !== this.initialState
                this.editing = false
                this.returnFocusToEditButton()
            },
            cancelModification() {
                this.$set('{{ $relativeStatePath }}', this.openingState)
                if (this.autoUpdateDisabledStatePath !== null) {
                    this.$set(this.autoUpdateDisabledStatePath, this.openingManualState)
                }
                this.modified = this.openingState !== this.initialState
                this.editing = false
                this.returnFocusToEditButton()
            },
            returnFocusToEditButton() {
                // Hiding the input drops focus to the page body; return it to the control that opened the editor.
                this.$nextTick(() => this.$refs.editButton?.focus())
            },
            resetModification() {
                this.$set('{{ $relativeStatePath }}', this.initialState ?? '')
                this.updateAutoUpdateDisabled(this.initialState)
                this.modified = false
            },
            updateAutoUpdateDisabled(state) {
                if (this.autoUpdateDisabledStatePath !== null) {
                    // Deferred title hooks must see the manual choice before the slug hook runs.
                    this.$set(this.autoUpdateDisabledStatePath, typeof state === 'string' && state.trim() !== '')
                }
            },
            currentSlug() {
                return $get('{{ $relativeStatePath }}') ?? ''
            },
            displayBaseUrl() {
                return this.currentSlug() === '/' ? this.rootBaseUrl : this.fullBaseUrl
            },
        }"
    >
        <div
            {{ $attributes->merge($getExtraAttributes())->class(['filament-forms-text-input-component group flex min-w-0 items-center text-sm']) }}
        >
            @if ($getReadOnly())
                <span class="flex min-w-0 items-center">
                    <span
                        class="mr-1.5 inline-flex shrink-0 items-center text-gray-400 dark:text-gray-500"
                        title="{{ $getLabelPrefix() }}"
                    >
                        @svg('heroicon-o-globe-alt', 'h-4 w-4', ['aria-hidden' => 'true'])
                        <span class="sr-only">{{ $getLabelPrefix() }}</span>
                    </span>
                    <span class="text-gray-400">
                        {{ $getDisplayBaseUrl($getState()) }}
                    </span>
                    <span class="font-semibold text-gray-400">
                        {{ $getState() }}
                    </span>
                </span>
            @else
                <span
                    class="flex min-w-0 items-center"
                    x-show="! editing"
                    x-cloak
                >
                    <span
                        class="mr-1.5 inline-flex shrink-0 items-center text-gray-400 dark:text-gray-500"
                        title="{{ $getLabelPrefix() }}"
                    >
                        @svg('heroicon-o-globe-alt', 'h-4 w-4', ['aria-hidden' => 'true'])
                        <span class="sr-only">{{ $getLabelPrefix() }}</span>
                    </span>

                    @if ($recordUrl)
                        <a
                            href="{{ $recordUrl }}"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="page-title-with-slug-link hover:text-primary-600 hover:decoration-primary-500 focus-visible:ring-primary-500 dark:hover:text-primary-400 ml-1 inline-flex min-w-0 items-baseline text-gray-400 no-underline transition focus-visible:ring-2 focus-visible:outline-none"
                        >
                            <span
                                class="truncate font-semibold text-gray-600 underline decoration-gray-300 underline-offset-2 dark:text-gray-300"
                                >{{ $recordUrl }}</span
                            >
                            <span class="sr-only">
                                {{ $getVisitLinkLabel() }}
                            </span>
                        </a>
                        <span
                            class="ml-2 truncate font-semibold text-gray-600 dark:text-gray-300"
                            x-show="modified"
                            x-cloak
                            x-text="displayBaseUrl() + (currentSlug() === '/' ? '' : currentSlug())"
                        ></span>
                    @else
                        <span
                            class="ml-1 inline-flex min-w-0 items-baseline text-gray-400"
                        >
                            <span
                                class="shrink-0"
                                x-text="displayBaseUrl()"
                            ></span>
                            <span
                                class="truncate font-semibold text-gray-600 dark:text-gray-300"
                                x-text="currentSlug()"
                            ></span>
                        </span>
                    @endif

                    @if (! $isDisabled())
                        <button
                            type="button"
                            x-ref="editButton"
                            aria-label="{{ __('capell-admin::generic.permalink_action_edit_label') }}"
                            x-on:click.prevent="initModification()"
                            class="page-title-with-slug-edit-slug hover:border-primary-300 hover:text-primary-600 focus-visible:ring-primary-500 dark:hover:border-primary-600 dark:hover:text-primary-400 ml-2 inline-flex shrink-0 cursor-pointer items-center rounded-sm border border-gray-300 bg-white px-1.5 py-0.5 text-xs leading-none font-medium text-gray-600 transition focus-visible:ring-2 focus-visible:outline-none dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300"
                        >
                            <span>
                                {{ __('capell-admin::generic.permalink_action_edit') }}
                            </span>
                        </button>
                    @endif

                    @if ($otherAddresses !== null)
                        <a
                            href="{{ $otherAddresses['url'] }}"
                            class="hover:text-primary-600 focus-visible:ring-primary-500 dark:hover:text-primary-400 ml-3 shrink-0 text-xs font-medium whitespace-nowrap text-gray-600 underline decoration-gray-300 underline-offset-2 transition focus-visible:ring-2 focus-visible:outline-none dark:text-gray-300"
                            data-other-addresses
                            >{{ trans_choice('capell-admin::generic.permalink_other_addresses', $otherAddresses['count'], ['count' => $otherAddresses['count']]) }}</a
                        >
                    @endif

                    @if ($getSlugLabelPostfix())
                        <span class="ml-0.5 text-gray-400">
                            {{ $getSlugLabelPostfix() }}
                        </span>
                    @endif

                    <span
                        class="ml-2 text-xs font-medium tracking-tight"
                        x-show="context !== 'create' && modified"
                        x-cloak
                    >
                        [{{ __('capell-admin::generic.permalink_status_changed') }}]
                    </span>
                </span>

                <div
                    class="flex min-w-0 flex-1 items-center gap-2"
                    x-show="editing"
                    x-cloak
                >
                    <span
                        x-text="basePath"
                        class="shrink-0 text-gray-400"
                    ></span>

                    <div class="fi-input-wrp">
                        <div class="fi-input-wrp-content-ctn">
                            <input
                                type="text"
                                x-ref="slugInput"
                                x-bind:disabled="! editing"
                                x-on:input="updateAutoUpdateDisabled($event.target.value)"
                                x-on:keydown.enter.prevent="submitModification()"
                                x-on:keydown.escape.prevent.stop="cancelModification()"
                                @if ($autocomplete = $getAutocomplete()) autocomplete="{{ $autocomplete }}" @endif
                                id="{{ $getId() }}"
                                aria-label="{{ __('capell-admin::generic.permalink_input_label') }}"
                                @if ($errors->has($statePath)) aria-invalid="true" aria-describedby="{{ $getId() }}-error" @endif
                                {{ $wireModelAttribute }}="{{ $statePath }}"
                                @if ($placeholder = $getPlaceholder()) placeholder="{{ $placeholder }}" @endif
                                {!! $isRequired() ? 'required' : null !!}
                                {{
                                    $getExtraInputAttributeBag()->class([
                                        'fi-input text-sm font-semibold',
                                        'border-danger-600 ring-danger-600' => $errors->has($statePath)])
                                }}
                            />
                        </div>
                    </div>
                </div>

                <div
                    class="ml-2 flex items-center gap-1.5"
                    x-show="editing"
                    x-cloak
                >
                    <x-filament::button
                        x-on:click.prevent="submitModification()"
                    >
                        {{ __('capell-admin::generic.permalink_action_ok') }}
                    </x-filament::button>

                    <x-filament::icon-button
                        icon="heroicon-o-arrow-path"
                        size="sm"
                        color="info"
                        x-show="context === 'edit' && modified"
                        x-cloak
                        x-on:click.prevent="resetModification()"
                        :label="__('capell-admin::generic.permalink_action_reset')"
                        :tooltip="__('capell-admin::generic.permalink_action_reset')"
                    />

                    <x-filament::icon-button
                        icon="heroicon-o-x-mark"
                        size="sm"
                        color="danger"
                        x-on:click.prevent="cancelModification()"
                        :label="__('capell-admin::generic.permalink_action_cancel')"
                        :tooltip="__('capell-admin::generic.permalink_action_cancel')"
                    />
                </div>
            @endif
        </div>

        @if ($helperText = $getHelperText())
            <p class="text-sm text-gray-500 dark:text-gray-400 mt-1">
                {{ $helperText }}
            </p>
        @endif

        @error($statePath)
            <p
                id="{{ $getId() }}-error"
                role="alert"
                class="text-danger-600 dark:text-danger-400 mt-1 text-sm"
            >
                {{ $message }}
            </p>
        @enderror
    </div>
</div>
