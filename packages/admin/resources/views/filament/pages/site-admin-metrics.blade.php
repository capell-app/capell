<x-filament-panels::page>
    <div
        class="space-y-6"
        data-testid="capell-site-admin-metrics"
    >
        @if ($this->hasMetrics())
            @livewire(\Capell\Admin\Filament\Widgets\SiteAdminMetricsOverviewFilamentWidget::class)
        @else
            <x-filament::empty-state
                icon="heroicon-o-chart-bar-square"
                :heading="__('capell-admin::metrics.empty_heading')"
                :description="__('capell-admin::metrics.empty_description')"
                data-testid="capell-site-admin-metrics-empty"
            />
        @endif
    </div>
</x-filament-panels::page>
