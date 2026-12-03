@php($cards = $this->cards)
<x-filament-widgets::widget>
    @if ($cards !== [])
        <section aria-labelledby="capell-status-strip-heading">
            <div
                class="mb-2 flex flex-wrap items-baseline justify-between gap-x-3"
            >
                <h2
                    id="capell-status-strip-heading"
                    class="text-sm font-semibold text-gray-950 dark:text-white"
                >
                    {{ __('capell-admin::dashboard.alerts.heading') }}
                </h2>
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('capell-admin::dashboard.alerts.caption') }}</p>
            </div>
            <ul class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                @foreach ($cards as $card)
                    @php($state = $card->state())
                    @php($tone = match ($state->value) { 'critical' => 'var(--danger-500)', 'attention' => 'var(--warning-500)', 'healthy' => 'var(--success-500)', default => 'var(--gray-400)' })
                    <li
                        data-status-card="{{ $card->key }}"
                        data-state="{{ $state->value }}"
                        class="relative rounded-lg bg-white p-3 ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10"
                        style="border-inline-start: 3px solid {{ $tone }}"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-xs font-medium tracking-wide text-gray-600 uppercase dark:text-gray-300">{{ $card->title }}</p>
                            <span
                                class="inline-flex items-center gap-1 text-xs text-gray-500 dark:text-gray-400"
                            >
                                <span
                                    aria-hidden="true"
                                    class="inline-block size-2 rounded-full"
                                    style="background: {{ $tone }}"
                                ></span>
                                {{ match ($state->value) { 'critical' => __('capell-admin::dashboard.alerts.state.critical'), 'attention' => __('capell-admin::dashboard.alerts.state.attention'), 'healthy' => __('capell-admin::dashboard.alerts.state.healthy'), default => __('capell-admin::dashboard.alerts.state.unavailable') } }}
                            </span>
                        </div>
                        <p class="mt-1 text-2xl font-semibold text-gray-950 tabular-nums dark:text-white">{{ $card->value() }}</p>
                        <p
                            class="mt-0.5 truncate text-sm text-gray-600 dark:text-gray-400"
                            title="{{ $card->explanation() }}"
                        >{{ $card->explanation() }}</p>
                        @if ($card->url !== null)
                            <a
                                href="{{ $card->url }}"
                                class="absolute inset-0 rounded-lg focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:outline-none"
                                ><span
                                    class="sr-only"
                                    >{{ __('capell-admin::dashboard.alerts.open', ['title' => $card->title]) }}</span
                                ></a
                            >
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</x-filament-widgets::widget>
