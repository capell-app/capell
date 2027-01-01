@props([
    'kept' => null,
    'problem' => null,
])

{{--
    One small line: when somebody's typing was last kept for them alone, or that it was not. The server says the
    first. That an answer never came is only known in the browser, and the script that asked says so in an event.
--}}
<div
    role="status"
    x-data="{ hasFailed: false, isAway: false, watching: null }"
    x-init="
        watching = new IntersectionObserver(([line]) => (isAway = ! line.isIntersecting), { rootMargin: '-64px 0px 0px' })
        watching.observe($el)
    "
    x-bind:class="{ 'capell-kept-work-away': isAway }"
    x-on:capell-work-not-kept.window="hasFailed = true"
    x-on:capell-work-kept.window="hasFailed = false"
    {{ $attributes->class(['capell-kept-work']) }}
    data-kept-work
>
    <span
        x-show="! hasFailed"
        @class(['capell-kept-work-problem' => $problem !== null])
    >
        {{ $problem ?? $kept }}
    </span>
    <span
        x-cloak
        x-show="hasFailed"
        class="capell-kept-work-problem"
    >
        {{ __('capell-admin::page_saving.not_kept') }}
    </span>
</div>
