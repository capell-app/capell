@props(['heading', 'action' => null, 'clears' => false])

<div
    class="fi-ta-empty-state"
    role="status"
    data-capell-empty-state
>
    <div class="fi-ta-empty-state-content">
        <p class="fi-ta-empty-state-heading">{{ $heading }}</p>

        @if ($clears)
            <div class="fi-ta-actions fi-align-center fi-wrapped">
                <x-filament::button wire:click="removeTableFilters">
                    {{ __('capell-admin::button.clear_search_and_filters') }}
                </x-filament::button>
            </div>
        @elseif ($action)
            <div class="fi-ta-actions fi-align-center fi-wrapped">
                {{ $action->button()->color('primary') }}
            </div>
        @endif
    </div>
</div>
