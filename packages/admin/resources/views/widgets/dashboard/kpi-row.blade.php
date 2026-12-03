@php($kpis = $this->kpis)
<x-filament-widgets::widget>
    @if ($kpis !== [])
        <section aria-labelledby="capell-kpi-row-heading">
            <div
                class="mb-2 flex flex-wrap items-baseline justify-between gap-x-3"
            >
                <h2
                    id="capell-kpi-row-heading"
                    class="text-sm font-semibold text-gray-950 dark:text-white"
                >
                    {{ __('capell-admin::dashboard.kpis.heading') }}
                </h2>
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('capell-admin::dashboard.kpis.caption') }}</p>
            </div>
            <ul class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                @foreach ($kpis as $kpi)
                    @php($change = $kpi->changePercent())
                    @php($tone = match ($kpi->trendTone()) { 'good' => 'var(--success-500)', 'bad' => 'var(--danger-500)', default => 'var(--gray-400)' })
                    @php($points = $kpi->sparklinePoints())
                    <li
                        data-kpi-card="{{ $kpi->key }}"
                        data-trend="{{ $kpi->trendTone() }}"
                        class="relative overflow-hidden rounded-lg bg-white p-3 pb-7 ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10"
                    >
                        <p class="text-xs font-medium tracking-wide text-gray-600 uppercase dark:text-gray-300">{{ $kpi->label }}</p>
                        <p class="mt-1 text-2xl font-semibold text-gray-950 tabular-nums dark:text-white">{{ $kpi->value }}</p>
                        <p
                            class="mt-0.5 text-sm"
                            style="color: {{ $tone }}"
                        >
                            @if ($change === null)
                                <span
                                    class="text-gray-500 dark:text-gray-400"
                                    >{{ __('capell-admin::dashboard.kpis.no_comparison', ['comparison' => $kpi->comparisonLabel]) }}</span
                                >
                            @else
                                <span
                                    aria-hidden="true"
                                    >{{ $change > 0 ? '↑' : ($change < 0 ? '↓' : '→') }}</span
                                >
                                {{ $change >= 0 ? __('capell-admin::dashboard.kpis.up', ['percent' => abs($change), 'comparison' => $kpi->comparisonLabel]) : __('capell-admin::dashboard.kpis.down', ['percent' => abs($change), 'comparison' => $kpi->comparisonLabel]) }}
                            @endif
                        </p>
                        @if ($points !== null)
                            <svg
                                aria-hidden="true"
                                class="absolute inset-x-0 bottom-0 h-6 w-full"
                                viewBox="0 0 100 24"
                                preserveAspectRatio="none"
                            >
                                <polyline
                                    points="{{ $points }}"
                                    fill="none"
                                    stroke="{{ $tone }}"
                                    stroke-width="1.5"
                                    vector-effect="non-scaling-stroke"
                                />
                            </svg>
                        @endif
                        @if ($kpi->url !== null)
                            <a
                                href="{{ $kpi->url }}"
                                class="absolute inset-0 rounded-lg focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:outline-none"
                                ><span
                                    class="sr-only"
                                    >{{ $kpi->label }}</span
                                ></a
                            >
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</x-filament-widgets::widget>
