@props([
    'results' => '',
    'resultsFoundText' => null,
])

@php
    if (! $results || (method_exists($results, 'total') ? $results->total() === 0 : $results->isEmpty())) {
        return;
    }

    // Past the last page there is no range to give.
    if (method_exists($results, 'items') && count($results->items()) === 0) {
        return;
    }

    $resultsFoundText ??= $results->total() === 1
        ? __('capell-frontend::messages.result_found')
        : __('capell-frontend::messages.results_found');
@endphp

<div
    {{
    $attributes
        ->merge([
            'aria-label' => __('capell-frontend::messages.pagination_info', [
                'from' => ($results->currentPage() - 1) * $results->perPage() + 1,
                'to' => ($results->currentPage() - 1) * $results->perPage() + count($results->items()),
                'total' => $results->total(),
            ]),
        ])
        ->class('capell-component capell-pagination-summary pagination-info text-sm leading-6 font-normal text-gray-500 dark:text-gray-400')
}}
>
    @if ($results->perPage() < $results->total())
        {{ __('capell-frontend::messages.showing') }}
        <span
            class="pagination-range font-semibold tracking-normal dark:text-white"
        >
            {{
                __('capell-frontend::messages.result_range', [
                    'from' => ($results->currentPage() - 1) * $results->perPage() + 1,
                    'to' => ($results->currentPage() - 1) * $results->perPage() + count($results->items()),
                ])
            }}
        </span>
        {{ __('capell-frontend::messages.of') }}
        <span
            class="pagination-total font-semibold tracking-normal dark:text-white"
        >
            {{ $results->total() }}
        </span>
        {{ $resultsFoundText }}
    @else
        {{ __('capell-frontend::messages.showing') }}
        <span
            class="pagination-total font-semibold tracking-normal dark:text-white"
        >
            {{ $results->total() }}
        </span>
        {{ $resultsFoundText }}
    @endif
</div>
