@php
    /** @var list<\Capell\Admin\Data\Settings\SettingsSearchResultData> $results */
    $search = trim((string) $this->settingsSearch);
@endphp

<section
    class="grid gap-3"
    aria-labelledby="settings-search-label"
>
    <label
        id="settings-search-label"
        for="settings-search"
        class="sr-only"
    >
        {{ __('capell-admin::form.settings_search_label') }}
    </label>
    <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
        <x-filament::input
            id="settings-search"
            type="search"
            autocomplete="off"
            wire:model.live.debounce.300ms="settingsSearch"
            :placeholder="__('capell-admin::form.settings_search_placeholder')"
        />
    </x-filament::input.wrapper>

    @if ($search !== '')
        @if ($results === [])
            <p
                class="text-sm text-gray-600 dark:text-gray-400"
                data-settings-search-empty
            >
                {{ __('capell-admin::form.settings_search_empty', ['search' => $search]) }}
            </p>
        @else
            <ul
                class="grid gap-2"
                aria-live="polite"
            >
                @foreach ($results as $result)
                    <li>
                        <a
                            href="{{ $result->url }}"
                            data-settings-search-result="{{ $result->key }}"
                            class="flex flex-col gap-1 rounded-xl bg-white p-3 shadow-sm ring-1 ring-gray-950/5 transition hover:ring-primary-500 dark:bg-gray-900 dark:ring-white/10"
                        >
                            <span class="flex flex-wrap items-center gap-2">
                                <span
                                    class="text-sm font-medium text-gray-950 dark:text-white"
                                    >{{ $result->label }}</span
                                >
                                <x-filament::badge
                                    color="gray"
                                    size="sm"
                                    >{{ $result->location }}</x-filament::badge
                                >
                                @if ($result->advanced)
                                    <x-filament::badge
                                        color="gray"
                                        size="sm"
                                        >{{ __('capell-admin::form.settings_advanced') }}</x-filament::badge
                                    >
                                @endif
                            </span>
                            @if ($result->help !== null)
                                <span
                                    class="text-sm text-gray-600 dark:text-gray-400"
                                    >{{ $result->help }}</span
                                >
                            @endif
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
</section>
