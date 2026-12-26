@php
    /** @var list<\Capell\Admin\Data\Extensions\ExtensionBundleData> $bundles */
    $open = collect($bundles)->reject(fn ($bundle): bool => $bundle->isComplete());
@endphp

@if ($open->isNotEmpty())
    <x-filament::section
        :heading="__('capell-admin::generic.extension_bundles_heading')"
        collapsible
        collapsed
        compact
        data-capell-extension-bundles
    >
        <ul
            class="grid gap-x-8 gap-y-3 @3xl/capell-extensions-dashboard:grid-cols-2"
        >
            @foreach ($bundles as $bundle)
                <li
                    class="min-w-0"
                    data-capell-extension-bundle="{{ $bundle->key }}"
                    @if ($bundle->downloadCommand() !== null) x-data="{ open: false }" @endif
                >
                    <div class="flex items-start gap-3">
                        <div class="min-w-0 grow">
                            <p
                                class="text-sm font-semibold text-gray-950 dark:text-white"
                            >
                                {{ $bundle->label }}
                            </p>
                            <p class="text-sm text-gray-600 dark:text-gray-400">
                                {{ $bundle->description }}
                            </p>
                        </div>

                        <div class="flex shrink-0 items-center gap-3">
                            @if ($bundle->isComplete())
                                <x-filament::badge color="success">
                                    {{ __('capell-admin::generic.extension_bundles_installed_label') }}
                                </x-filament::badge>
                            @endif

                            @if ($bundle->downloadCommand() !== null)
                                <x-filament::link
                                    tag="button"
                                    size="sm"
                                    color="gray"
                                    :aria-label="__('capell-admin::extension_bundles.commands_for', ['bundle' => $bundle->label])"
                                    aria-controls="extension-bundle-{{ $bundle->key }}-commands"
                                    aria-expanded="false"
                                    x-bind:aria-expanded="open.toString()"
                                    x-on:click="open = ! open"
                                >
                                    {{ __('capell-admin::extension_bundles.commands') }}
                                </x-filament::link>
                            @endif

                            @if ($canManage && $bundle->installable !== [])
                                <x-filament::button
                                    size="xs"
                                    wire:click="mountAction('installBundle', {{ \Illuminate\Support\Js::from(['bundle' => $bundle->key]) }})"
                                >
                                    {{ __('capell-admin::generic.extension_bundles_install') }}
                                </x-filament::button>
                            @endif
                        </div>
                    </div>

                    @if ($bundle->downloadCommand() !== null)
                        <div
                            id="extension-bundle-{{ $bundle->key }}-commands"
                            class="mt-2 grid gap-1"
                            x-show="open"
                            x-cloak
                        >
                            <p class="text-xs text-gray-600 dark:text-gray-400">
                                {{ __('capell-admin::extension_bundles.commands_hint') }}
                            </p>
                            <pre
                                class="overflow-x-auto rounded bg-gray-50 p-2 text-xs dark:bg-white/5"
                            ><code>{{ $bundle->downloadCommand() }}</code></pre>
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>
    </x-filament::section>
@endif
