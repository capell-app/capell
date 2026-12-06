<x-filament-widgets::widget>
    {{-- One line per busy server; the busiest processes and full readings live on Site Health. --}}
    <x-filament::callout
        :color="$assessments[0]->status->value === 'critical' ? 'danger' : 'warning'"
        icon="heroicon-o-exclamation-triangle"
        :heading="__('capell-admin::host-monitor.title')"
        :description="__('capell-admin::host-monitor.description')"
    >
        <x-slot name="footer">
            <div class="flex w-full flex-col gap-3">
                <ul
                    class="space-y-1 text-sm"
                    data-host-load-nodes
                >
                    @foreach ($assessments as $assessment)
                        <li>
                            <span
                                class="font-semibold"
                                >{{ __('capell-admin::host-monitor.node', ['node' => $assessment->sample?->node, 'status' => $assessment->status->label()]) }}</span
                            >
                            @if (($assessment->reasons[0]['message'] ?? null) !== null)
                                · {{ $assessment->reasons[0]['message'] }}
                            @endif
                        </li>
                    @endforeach
                </ul>

                <div>
                    <x-filament::button
                        tag="a"
                        :href="$siteHealthUrl"
                        color="gray"
                        size="sm"
                    >
                        {{ __('capell-admin::host-monitor.open_site_health') }}
                    </x-filament::button>
                </div>
            </div>
        </x-slot>
    </x-filament::callout>
</x-filament-widgets::widget>
