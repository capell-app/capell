@php
    /** @var list<\Capell\Admin\Data\Extensions\ExtensionBundleData> $bundles */
    $open = collect($bundles)->reject(fn ($bundle): bool => $bundle->isComplete());
@endphp

@if ($open->isNotEmpty())
    <x-filament::section
        :heading="__('capell-admin::generic.extension_bundles_heading')"
        :description="__('capell-admin::generic.extension_bundles_description')"
        collapsible
        data-capell-extension-bundles
    >
        <ul
            class="grid gap-4 @3xl/capell-extensions-dashboard:grid-cols-2 @6xl/capell-extensions-dashboard:grid-cols-3"
        >
            @foreach ($bundles as $bundle)
                <li
                    class="flex flex-col gap-2 rounded-lg border border-gray-200 p-4 dark:border-white/10"
                    data-capell-extension-bundle="{{ $bundle->key }}"
                >
                    <p class="text-sm font-semibold text-gray-950 dark:text-white">{{ $bundle->label }}</p>
                    <p class="text-sm text-gray-600 dark:text-gray-400">{{ $bundle->description }}</p>

                    @if ($bundle->isComplete())
                        <x-filament::badge
                            color="success"
                            class="self-start"
                        >
                            {{ __('capell-admin::generic.extension_bundles_installed_label') }}
                        </x-filament::badge>
                    @else
                        @if ($bundle->downloadCommand() !== null)
                            <p class="text-xs text-gray-600 dark:text-gray-400">{{ __('capell-admin::generic.extension_bundles_download_hint') }}</p>
                            <pre
                                class="overflow-x-auto rounded bg-gray-50 p-2 text-xs dark:bg-white/5"
                            ><code>{{ $bundle->downloadCommand() }}</code></pre>
                        @endif

                        @if ($canManage && $bundle->installable !== [])
                            <x-filament::button
                                size="sm"
                                class="self-start"
                                wire:click="mountAction('installBundle', {{ \Illuminate\Support\Js::from(['bundle' => $bundle->key]) }})"
                            >
                                {{ __('capell-admin::generic.extension_bundles_install') }}
                            </x-filament::button>
                        @endif
                    @endif
                </li>
            @endforeach
        </ul>
    </x-filament::section>
@endif
