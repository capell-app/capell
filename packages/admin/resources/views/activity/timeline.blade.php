@php
    use Capell\Admin\Data\Activity\ActivityTimelineEntryData;

    /** @var array<string, list<ActivityTimelineEntryData>> $days */
    /** @var bool $hasMore */
@endphp

<div
    class="space-y-6"
    data-activity-timeline
>
    <x-filament::tabs :label="__('capell-admin::activity.source')">
        <x-filament::tabs.item
            :active="! $withSystem"
            aria-pressed="{{ $withSystem ? 'false' : 'true' }}"
            wire:click="show(false)"
        >
            {{ __('capell-admin::activity.source_people') }}
        </x-filament::tabs.item>
        <x-filament::tabs.item
            :active="$withSystem"
            aria-pressed="{{ $withSystem ? 'true' : 'false' }}"
            wire:click="show(true)"
        >
            {{ __('capell-admin::activity.source_everything') }}
        </x-filament::tabs.item>
    </x-filament::tabs>

    @forelse ($days as $day => $entries)
        <section wire:key="activity-day-{{ $entries[0]->id }}">
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                {{ $day }}
            </h3>
            <ol
                class="mt-3 ms-1 space-y-5 border-s border-gray-200 dark:border-gray-700"
            >
                @foreach ($entries as $entry)
                    <li
                        class="relative ps-5 text-sm"
                        wire:key="activity-{{ $entry->id }}"
                        data-activity-entry
                    >
                        <span
                            class="absolute top-1.5 -start-1 size-2 rounded-full bg-gray-400 dark:bg-gray-500"
                            aria-hidden="true"
                        ></span>
                        <p
                            class="font-medium break-words text-gray-950 dark:text-white"
                        >
                            {{ $entry->sentence }}
                        </p>
                        <p class="mt-0.5 text-gray-600 dark:text-gray-300">
                            {{ $entry->person }}, {{ $entry->time }}
                        </p>

                        @if ($entry->changes->changes !== [] || $entry->changes->technical !== [])
                            <details class="mt-1">
                                <summary
                                    class="text-primary-700 dark:text-primary-400 w-fit cursor-pointer py-1 font-medium"
                                >
                                    {{ __('capell-admin::event-sourcing.compare_action') }}
                                </summary>

                                @include(
                                    'capell-admin::activity.readable-changes',
                                    [
                                        'readable' => $entry->changes,
                                        'beforeLabel' => __('capell-admin::event-sourcing.compare_before'),
                                        'afterLabel' => __('capell-admin::event-sourcing.compare_after'),
                                        'onlyAfter' => $entry->isNew,
                                    ]
                                )

                                @if ($entry->canRevert)
                                    <div class="mt-3">
                                        {{ ($this->revertActivityAction)(['activity' => $entry->id]) }}
                                    </div>
                                @endif
                            </details>
                        @endif
                    </li>
                @endforeach
            </ol>
        </section>
    @empty
        <p class="text-sm text-gray-600 dark:text-gray-300">
            {{ $withSystem ? __('capell-admin::activity.relation_empty_heading') : __('capell-admin::activity.nobody_yet') }}
        </p>
    @endforelse

    @if ($hasMore)
        <x-filament::button
            color="gray"
            wire:click="showMore"
        >
            {{ __('capell-admin::activity.show_older') }}
        </x-filament::button>
    @endif

    <x-filament-actions::modals />
</div>
