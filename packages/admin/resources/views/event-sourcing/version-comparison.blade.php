@php
    use Capell\Admin\Data\Activity\ReadableChangesData;

    /** @var ReadableChangesData $readable */
    /** @var bool $isFirstVersion */
@endphp

<div class="space-y-4 text-sm">
    @if ($isFirstVersion)
        <p class="text-gray-600 dark:text-gray-300">{{ __('capell-admin::event-sourcing.compare_first_version') }}</p>
    @endif

    @include(
        'capell-admin::activity.readable-changes',
        [
            'beforeLabel' => __('capell-admin::event-sourcing.compare_before'),
            'afterLabel' => __('capell-admin::event-sourcing.compare_after'),
            'onlyAfter' => $isFirstVersion,
        ]
    )
</div>
