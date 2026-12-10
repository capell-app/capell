@props(['heading', 'action' => null])

<div
    class="fi-ta-empty-state"
    role="status"
    data-capell-empty-state
>
    <div class="fi-ta-empty-state-content">
        <p class="fi-ta-empty-state-heading">{{ $heading }}</p>

        @if ($action)
            <div class="fi-ta-actions fi-align-center fi-wrapped">
                {{ $action->button()->color('primary') }}
            </div>
        @endif
    </div>
</div>
