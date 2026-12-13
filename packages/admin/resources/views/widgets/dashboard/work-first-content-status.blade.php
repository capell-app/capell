<x-filament-widgets::widget>
    <x-filament::section
        :heading="__('capell-admin::dashboard.work_first_content_status')"
    >
        @if ($this->tiles === [])
            <p class="text-sm text-gray-600 dark:text-gray-400">
                {{ __('capell-admin::dashboard.content_tile_empty') }}
            </p>
        @else
            <ul
                class="grid grid-cols-2 gap-3 md:grid-cols-4"
                data-content-status-tiles
            >
                @foreach ($this->tiles as $tile)
                    <li data-content-tile="{{ $tile->key }}">
                        @if ($tile->url !== null)
                            <a
                                href="{{ $tile->url }}"
                                class="hover:border-primary-300 hover:bg-primary-50/60 dark:hover:border-primary-500/50 dark:hover:bg-primary-500/10 block rounded-lg border border-gray-200 px-3 py-2.5 transition dark:border-white/10"
                            >
                                <span
                                    class="block text-sm text-gray-600 dark:text-gray-400"
                                >
                                    {{ $tile->label }}
                                </span>
                                <span
                                    class="block text-2xl font-semibold text-gray-950 dark:text-white"
                                >
                                    {{ number_format($tile->count) }}
                                </span>
                            </a>
                        @else
                            <div
                                class="rounded-lg border border-gray-200 px-3 py-2.5 dark:border-white/10"
                            >
                                <span
                                    class="block text-sm text-gray-600 dark:text-gray-400"
                                >
                                    {{ $tile->label }}
                                </span>
                                <span
                                    class="block text-2xl font-semibold text-gray-950 dark:text-white"
                                >
                                    {{ number_format($tile->count) }}
                                </span>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
