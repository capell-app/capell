<x-filament-widgets::widget :hidden="! $this->hasFigures()">
    @if ($this->hasFigures())
        @include('filament-widgets::chart-widget')
    @endif
</x-filament-widgets::widget>
