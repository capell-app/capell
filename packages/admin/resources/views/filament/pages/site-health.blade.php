@php
    $siteOptions = $this->siteOptions();
    $selectedSiteId = $this->normalisedSelectedSiteId();
@endphp

<x-filament-panels::page>
    <div class="space-y-6">
        <div class="flex justify-end">
            <div class="w-full max-w-xs">
                <label
                    for="site-health-site-selector"
                    class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300"
                >
                    {{ __('capell-admin::generic.site_health_site') }}
                </label>

                <x-filament::input.wrapper>
                    <x-filament::input.select
                        id="site-health-site-selector"
                        wire:model.live="selectedSiteId"
                    >
                        @forelse ($siteOptions as $siteId => $siteName)
                            <option value="{{ $siteId }}">
                                {{ $siteName }}
                            </option>
                        @empty
                            <option value="">
                                {{ __('capell-admin::generic.no_sites') }}
                            </option>
                        @endforelse
                    </x-filament::input.select>
                </x-filament::input.wrapper>

                <p class="sr-only" role="status" aria-live="polite" wire:loading wire:target="selectedSiteId">
                    {{ __('capell-admin::generic.site_health_updating') }}
                </p>

                @if ($siteOptions !== [])
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                        {{ __('capell-admin::generic.site_health_site_helper') }}
                    </p>
                @else
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                        {{ __('capell-admin::generic.site_health_no_sites_description') }}
                    </p>
                @endif
            </div>
        </div>

        @if (($security = $this->securityAttention()) && $security['count'] > 0)
            <x-filament::section :heading="__('capell-admin::security.title')">
                <p>{{ trans_choice('capell-admin::security.health_attention', $security['count'], ['count' => $security['count']]) }}</p>
                <x-filament::button
                    tag="a"
                    :href="$security['url']"
                    class="mt-3"
                >
                    {{ __('capell-admin::security.open_security') }}
                </x-filament::button>
            </x-filament::section>
        @elseif ($security)
            <p class="text-sm text-gray-600 dark:text-gray-400">
                <a
                    href="{{ $security['url'] }}"
                    class="underline"
                    >{{ __('capell-admin::security.health_quiet_link') }}</a
                >
            </p>
        @endif

        <div
            wire:loading.attr="aria-busy"
            wire:target="selectedSiteId"
        >
            <x-capell-admin::list-kit.report
                :metrics="$this->summary()"
                :findings="$this->findings()"
                :empty-state="__('capell-admin::list_kit.health.nothing_to_do')"
                :empty-description="__('capell-admin::list_kit.health.nothing_to_do_checked')"
                :generated-at="now()"
            />

            @include('capell-admin::filament.pages.site-health.slow-pages')

            <x-filament::section
                class="mt-6"
                data-site-health-quiet
                :heading="__('capell-admin::list_kit.health.quiet_heading', ['count' => $this->quietCount()])"
                :description="__('capell-admin::list_kit.health.quiet_description')"
                collapsible
                collapsed
            >
                @foreach ($this->quietSections() as $section)
                    <h3
                        class="mb-2 text-sm font-semibold text-gray-950 dark:text-white"
                    >
                        {{ $section->label }}
                    </h3>
                    <ul class="mb-4 space-y-3">
                        @foreach ($section->checks as $check)
                            <li
                                class="rounded-lg border border-gray-200 p-3 dark:border-gray-700"
                            >
                                <div
                                    class="flex flex-wrap items-center gap-2 font-medium text-gray-900 dark:text-gray-100"
                                >
                                    {{ $check->label }}
                                    @if ($check->isNote())
                                        <x-filament::badge
                                            color="gray"
                                            size="sm"
                                        >
                                            {{ __('capell-admin::list_kit.health.note') }}
                                        </x-filament::badge>
                                    @endif
                                </div>
                                <div
                                    class="mt-1 text-sm break-words text-gray-600 dark:text-gray-400"
                                >
                                    {{ $check->detail }} {{ $check->isNote() ? $check->remediation : null }}
                                </div>
                                @if ($check->path)
                                    <div
                                        class="mt-2 overflow-x-auto font-mono text-xs break-all text-gray-500 dark:text-gray-400"
                                    >
                                        {{ $check->path }}
                                    </div>
                                @endif
                                @if ($check->generatedAt)
                                    <div
                                        class="mt-1 text-xs text-gray-500 dark:text-gray-400"
                                    >
                                        {{ __('capell-admin::generic.generated') }}: {{ $check->generatedAt }}
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endforeach
            </x-filament::section>
        </div>

        @if (($reports = $this->reports()) !== [])
            <x-filament::section
                :heading="__('capell-admin::generic.site_health_reports')"
                :description="__('capell-admin::generic.site_health_reports_description')"
            >
                <ul class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($reports as $report)
                        <li
                            class="flex items-center justify-between gap-4 py-3"
                        >
                            <div>
                                <div
                                    class="font-medium text-gray-950 dark:text-white"
                                >
                                    {{ $report->resolvedLabel() }}
                                </div>
                                @if (filled($report->resolvedDescription()))
                                    <div
                                        class="mt-1 text-sm text-gray-600 dark:text-gray-400"
                                    >
                                        {{ $report->resolvedDescription() }}
                                    </div>
                                @endif
                            </div>
                            <x-filament::button
                                tag="a"
                                color="gray"
                                size="sm"
                                :href="$report->pageClass::getUrl()"
                            >
                                {{ __('capell-admin::generic.open_report') }}
                            </x-filament::button>
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif

        @foreach ($this->siteHealthWidgets() as $widget)
            @livewire(
                $widget->component(),
                $this->siteHealthWidgetParameters($widget),
                key($widget->key() . '-' . ($selectedSiteId ?? 'none')),
)
        @endforeach
    </div>
</x-filament-panels::page>
