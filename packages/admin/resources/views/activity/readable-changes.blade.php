@php
    use Capell\Admin\Data\Activity\ReadableChangesData;

    /** @var ReadableChangesData $readable */
    /** @var string $beforeLabel */
    /** @var string $afterLabel */
    /** @var bool $onlyAfter The record is new, so there is no value before. */
    $onlyAfter ??= false;
    /** @var bool $showTechnical */
    $showTechnical ??= true;
@endphp

@if ($readable->changes === [])
    <p class="text-gray-600 dark:text-gray-300">{{ __('capell-admin::event-sourcing.no_visible_change') }}</p>
@else
    <div class="divide-y divide-gray-100 dark:divide-gray-800">
        @foreach ($readable->changes as $change)
            @include('capell-admin::activity.readable-change')
        @endforeach
    </div>
@endif

@if ($showTechnical && $readable->technical !== [])
    <details
        class="rounded-lg border border-gray-200 dark:border-gray-800"
        data-technical-changes
    >
        <summary
            class="cursor-pointer px-3 py-2 text-sm font-medium text-gray-700 dark:text-gray-200"
        >
            {{ __('capell-admin::event-sourcing.technical_details') }}
        </summary>
        <div
            class="divide-y divide-gray-100 border-t border-gray-200 px-3 dark:divide-gray-800 dark:border-gray-800"
        >
            @foreach ($readable->technical as $change)
                @include('capell-admin::activity.readable-change')
            @endforeach
        </div>
    </details>
@endif
