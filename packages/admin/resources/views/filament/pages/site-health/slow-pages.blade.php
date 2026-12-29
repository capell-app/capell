@php
    $slowPages = $this->slowPages();
    $slowPageCount = $this->slowPageCount();
    $showsDetails = $this->showsSlowPageDetails();
    $seconds = static fn (\Capell\Core\Enums\Diagnostics\SlowPageKind $kind): string => \Capell\Core\Data\Diagnostics\SlowPageData::seconds(\Capell\Core\Support\SlowPages\SlowPageSettings::limit($kind));
@endphp

@if ($slowPages !== [])
    <x-filament::section
        id="slow-pages"
        class="mt-6 scroll-mt-20"
        :heading="__('capell-admin::slow_pages.heading')"
        :description="__('capell-admin::slow_pages.description', ['visitor' => $seconds(\Capell\Core\Enums\Diagnostics\SlowPageKind::Visitor), 'admin' => $seconds(\Capell\Core\Enums\Diagnostics\SlowPageKind::Admin)])"
    >
        <ol class="divide-y divide-gray-200 dark:divide-white/10">
            @foreach ($slowPages as $page)
                <li
                    wire:key="slow-page-{{ $page->key }}"
                    class="flex flex-col gap-3 py-4 first:pt-0 last:pb-0 sm:flex-row sm:items-start sm:justify-between sm:gap-6"
                >
                    <div
                        class="min-w-0 flex-1 text-sm text-gray-600 dark:text-gray-300"
                    >
                        <h3
                            class="font-semibold break-words text-gray-950 dark:text-white"
                        >
                            {{ $page->title }}
                        </h3>
                        <p class="mt-1">{{ $page->summary }}</p>
                        @foreach ($page->causes as $cause)
                            <p class="mt-1">{{ $cause }}</p>
                        @endforeach
                        <p class="mt-1 font-medium text-gray-700 dark:text-gray-200">
                            {{ $page->advice }}
                        </p>

                        @if ($showsDetails)
                            <details
                                class="mt-2"
                                wire:ignore.self
                            >
                                <summary
                                    class="cursor-pointer py-1 font-medium"
                                >
                                    {{ __('capell-admin::slow_pages.for_developers') }}
                                </summary>
                                <dl class="mt-1 grid gap-2 text-xs">
                                    @foreach ($page->details as $heading => $detail)
                                        <div>
                                            <dt class="font-medium">
                                                {{ $heading }}
                                            </dt>
                                            <dd class="font-mono break-words">
                                                {{ $detail }}
                                            </dd>
                                        </div>
                                    @endforeach
                                </dl>
                            </details>
                        @endif
                    </div>

                    <div class="flex shrink-0 items-center gap-4">
                        @if ($page->url !== null)
                            <x-filament::link :href="$page->url">
                                {{ __('capell-admin::slow_pages.open') }}
                                <span class="sr-only"
                                    >: {{ $page->title }}</span
                                >
                            </x-filament::link>
                        @endif

                        <x-filament::button
                            color="gray"
                            size="sm"
                            wire:click="mendSlowPage({{ \Illuminate\Support\Js::from($page->key) }}, {{ \Illuminate\Support\Js::from($page->title) }})"
                            :aria-label="__('capell-admin::slow_pages.mended_label', ['page' => $page->title])"
                        >
                            {{ __('capell-admin::slow_pages.mended') }}
                        </x-filament::button>
                    </div>
                </li>
            @endforeach
        </ol>

        @if ($slowPageCount > count($slowPages))
            <p class="mt-4 text-sm text-gray-600 dark:text-gray-400">
                {{ __('capell-admin::slow_pages.more', ['shown' => count($slowPages), 'count' => $slowPageCount]) }}
            </p>
        @endif
    </x-filament::section>
@endif
