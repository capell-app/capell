<x-filament-widgets::widget>
    @php
        $warnings = $this->warnings();
        $leadWarning = $this->leadWarning();
    @endphp

    @if ($leadWarning !== null)
        <x-filament::callout
            :color="$leadWarning->severity === 'danger' ? 'danger' : 'warning'"
            icon="heroicon-o-key"
            :heading="__('capell-marketplace::marketplace.purchases.warning.heading')"
            data-capell-marketplace-commercial-warning
        >
            <x-slot name="description">
                <span
                    data-capell-marketplace-commercial-warning-item="{{ $leadWarning->key }}"
                >
                    {{
                        __('capell-marketplace::marketplace.purchases.warning.' . $leadWarning->status . '.body', [
                            'name' => $leadWarning->name,
                            'date' => \Capell\Core\Support\Dates\DisplayDate::date($leadWarning->accessEndsAt),
                        ])
                    }}
                </span>

                @if (count($warnings) > 1)
                    <span data-capell-marketplace-commercial-warning-more>
                        {{ trans_choice('capell-marketplace::marketplace.purchases.warning.more', count($warnings) - 1, ['count' => count($warnings) - 1]) }}
                    </span>
                @endif
            </x-slot>

            <x-slot name="footer">
                <x-filament::button
                    tag="a"
                    :href="$this->purchasesUrl()"
                    size="sm"
                >
                    {{ __('capell-marketplace::marketplace.purchases.warning.view') }}
                </x-filament::button>
            </x-slot>
        </x-filament::callout>
    @endif
</x-filament-widgets::widget>
