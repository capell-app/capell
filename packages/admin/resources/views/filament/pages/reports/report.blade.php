<x-filament-panels::page>
    @php
        $snapshot = $this->reportSnapshot();
    @endphp

    <div class="mb-4 flex items-center justify-between gap-3">
        <p class="text-xs text-gray-500 dark:text-gray-400">
            {{ __('capell-admin::reports.generated_at', ['time' => \Capell\Core\Support\Dates\DisplayDate::dateTime($snapshot->generatedAt)]) }}
        </p>

        @if (method_exists($this, 'rerun'))
            <button
                type="button"
                wire:click="rerun"
                wire:loading.attr="disabled"
                wire:target="rerun"
                class="text-primary-600 hover:text-primary-500 dark:text-primary-400 inline-flex items-center gap-1.5 text-sm font-medium disabled:opacity-50"
            >
                {{ __('capell-admin::reports.demo_install_health_rerun') }}
            </button>
        @endif
    </div>

    <x-capell-admin::list-kit.report
        :metrics="$snapshot->metrics"
        :findings="$snapshot->findings"
        :empty-state="$snapshot->emptyState"
        :empty-description="$snapshot->emptyDescription"
        :empty-icon="$snapshot->emptyIcon"
        :empty-icon-color="$snapshot->emptyIconColor"
        :generated-at="$snapshot->generatedAt"
    />
</x-filament-panels::page>
