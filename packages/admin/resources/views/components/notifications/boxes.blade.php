@props([
    /** @var array<string, \Capell\Admin\Data\Notifications\NotificationChannelData> $channels */
    'channels',
    /** @var \Capell\Admin\Data\Notifications\AdminNotificationGroupData $group */
    'group',
    /** @var list<string> $offered */
    'offered',
    'model',
    'disabled' => false,
])

@php
    use Capell\Admin\Support\Notifications\NotificationTicks;
@endphp

@if ($group->channels === null)
    {{-- Its extension decides where it goes, so there is one box for all of it. --}}
    <td colspan="{{ max(1, count($channels)) }}">
        <label>
            <x-filament::input.checkbox
                wire:model="{{ $model }}.{{ NotificationTicks::ON }}"
                :disabled="$disabled"
                :aria-label="$group->label"
            />
            <span class="capell-notifications-on">
                {{ __('capell-admin::notification_preferences.on') }}
            </span>
        </label>
    </td>
@else
    @foreach ($channels as $channel)
        <td
            @class(['capell-notifications-none' => ! in_array($channel->key, $offered, true)])
        >
            @if (in_array($channel->key, $offered, true))
                <label>
                    <x-filament::input.checkbox
                        wire:model="{{ $model }}.{{ $channel->key }}"
                        :disabled="$disabled"
                        :aria-label="$group->label . ': ' . $channel->label()"
                    />
                    <span>{{ $channel->label() }}</span>
                </label>
            @else
                <span aria-hidden="true">–</span>
                <span class="fi-sr-only">
                    {{ __('capell-admin::notification_preferences.not_possible') }}
                </span>
            @endif
        </td>
    @endforeach
@endif
