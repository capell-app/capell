<x-filament-widgets::widget
    class="capell-list-kit-figures"
    :hidden="! $this->hasFigures()"
>
    @if ($this->hasFigures())
        <x-filament::section
            :heading="__('capell-admin::list_kit.figures')"
            collapsible
            collapsed
            compact
        >
            @include('filament-widgets::chart-widget')
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
