<x-filament-widgets::widget>
    <x-filament::section
        :heading="__('capell-admin::dashboard.analytics_insights')"
    >
        @if (! $this->data()->isAvailable())
            <p class="text-sm text-gray-500 dark:text-gray-400">
                {{
                    $this->data()->availability === \Capell\Admin\Enums\DashboardAnalyticsAvailabilityEnum::NotConfigured
                        ? __('capell-admin::dashboard.analytics_not_configured_description')
                        : __('capell-admin::dashboard.analytics_unavailable_description')
                }}
            </p>
        @elseif ($this->data()->topPages === [] && $this->data()->topSearchTerms === [] && $this->data()->topClicks === [] && $this->data()->topSources === [])
            <p class="text-sm text-gray-500 dark:text-gray-400">
                {{ __('capell-admin::dashboard.analytics_no_insights') }}
            </p>
        @else
            <div class="grid gap-6 lg:grid-cols-2">
                <div>
                    <h3 class="text-sm font-medium">
                        {{ __('capell-admin::dashboard.analytics_top_pages') }}
                    </h3>
                    <ol class="mt-3 space-y-2 text-sm">
                        @foreach ($this->data()->topPages as $page)
                            <li class="flex justify-between gap-4">
                                <span class="truncate">{{ $page['url'] }}</span>
                                <span
                                    class="font-medium"
                                    >{{ number_format($page['count']) }}</span
                                >
                            </li>
                        @endforeach
                    </ol>
                </div>
                @if ($this->data()->trendingPages !== [])
                    <div>
                        <h3 class="text-sm font-medium">
                            {{ __('capell-admin::dashboard.analytics_trending_pages') }}
                        </h3>
                        <ol class="mt-3 space-y-2 text-sm">
                            @foreach ($this->data()->trendingPages as $page)
                                <li class="flex justify-between gap-4">
                                    <span
                                        class="truncate"
                                        >{{ $page['url'] }}</span
                                    >
                                    <span class="font-medium text-success-600"
                                        >+{{ number_format($page['change']) }}</span
                                    >
                                </li>
                            @endforeach
                        </ol>
                    </div>
                @endif
                @if ($this->data()->topSearchTerms !== [])
                    <div>
                        <h3 class="text-sm font-medium">
                            {{ __('capell-admin::dashboard.analytics_top_search_terms') }}
                        </h3>
                        <ol class="mt-3 space-y-2 text-sm">
                            @foreach ($this->data()->topSearchTerms as $term)
                                <li class="flex justify-between gap-4">
                                    <span
                                        class="truncate"
                                        >{{ $term['term'] }}</span
                                    >
                                    <span
                                        class="font-medium"
                                        >{{ number_format($term['count']) }}</span
                                    >
                                </li>
                            @endforeach
                        </ol>
                    </div>
                @endif
                @if ($this->data()->topSources !== [])
                    <div>
                        <h3 class="text-sm font-medium">
                            {{ __('capell-admin::dashboard.analytics_top_sources') }}
                        </h3>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            {{ __('capell-admin::dashboard.analytics_top_sources_description') }}
                        </p>
                        <ol class="mt-3 space-y-2 text-sm">
                            @foreach ($this->data()->topSources as $source)
                                <li class="flex justify-between gap-4">
                                    <span class="min-w-0">
                                        <span
                                            class="block truncate"
                                            >{{ $source['label'] }}</span
                                        >
                                        <span
                                            class="block truncate text-xs text-gray-500 dark:text-gray-400"
                                            >{{ $source['type'] === 'campaign' ? __('capell-admin::dashboard.analytics_source_campaign') : __('capell-admin::dashboard.analytics_source_referrer') }}</span
                                        >
                                    </span>
                                    <span
                                        class="font-medium"
                                        >{{ number_format($source['count']) }}</span
                                    >
                                </li>
                            @endforeach
                        </ol>
                    </div>
                @endif
                @if ($this->data()->topClicks !== [])
                    <div>
                        <h3 class="text-sm font-medium">
                            {{ __('capell-admin::dashboard.analytics_top_clicks') }}
                        </h3>
                        <ol class="mt-3 space-y-2 text-sm">
                            @foreach ($this->data()->topClicks as $click)
                                <li class="flex justify-between gap-4">
                                    <span class="min-w-0">
                                        <span
                                            class="block truncate"
                                            >{{ $click['label'] }}</span
                                        >
                                        <span
                                            class="block truncate text-xs text-gray-500 dark:text-gray-400"
                                            >{{ __('capell-admin::dashboard.analytics_click_on_page', ['page' => $click['page']]) }}</span
                                        >
                                    </span>
                                    <span
                                        class="font-medium"
                                        >{{ number_format($click['count']) }}</span
                                    >
                                </li>
                            @endforeach
                        </ol>
                    </div>
                @endif
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
