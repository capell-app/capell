@php
    use Capell\Admin\Data\Activity\ReadableChangesData;
    use Capell\Core\EventSourcing\Rollback\RollbackPreviewData;
    use Capell\Core\Support\Dates\DisplayDate;

    /** @var RollbackPreviewData $preview */
    /** @var ReadableChangesData $readable */
    $blockingIssues = $preview->blockingIssues();
    $warnings = $preview->warnings();
@endphp

<div class="space-y-4 text-sm">
    <p class="text-gray-600 dark:text-gray-300">
        {{
            __('capell-admin::event-sourcing.preview_intro', [
                'version' => $targetVersion,
                'actor' => $targetActor ?? __('capell-admin::event-sourcing.system_actor'),
                'date' => DisplayDate::dateTime($targetDate),
            ])
        }}
    </p>

    @if ($blockingIssues !== [])
        <div
            class="border-danger-300 bg-danger-50 dark:border-danger-700/50 dark:bg-danger-900/20 rounded-lg border p-3"
        >
            <p class="text-danger-700 dark:text-danger-300 font-semibold">
                {{ __('capell-admin::event-sourcing.rollback_blocked') }}
            </p>
            <ul
                class="text-danger-700 dark:text-danger-300 mt-2 list-disc space-y-1 ps-5"
            >
                @foreach ($blockingIssues as $issue)
                    <li>{{ $issue->message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($warnings !== [])
        <div
            class="border-warning-300 bg-warning-50 dark:border-warning-700/50 dark:bg-warning-900/20 rounded-lg border p-3"
        >
            <ul
                class="text-warning-700 dark:text-warning-300 list-disc space-y-1 ps-5"
            >
                @foreach ($warnings as $issue)
                    <li>{{ $issue->message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (! $preview->hasChanges())
        <p class="text-gray-600 dark:text-gray-300">{{ __('capell-admin::event-sourcing.rollback_no_changes') }}</p>
    @else
        @include(
            'capell-admin::activity.readable-changes',
            [
                'beforeLabel' => __('capell-admin::event-sourcing.restore_now'),
                'afterLabel' => __('capell-admin::event-sourcing.restore_after'),
            ]
        )
    @endif
</div>
