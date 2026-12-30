@php
    use Capell\Admin\Support\Notifications\NotificationTicks;
@endphp

<x-filament-panels::page>
    <x-filament::section>
        @if ($choices === [])
            <p>{{ __('capell-admin::notification_preferences.empty') }}</p>
        @else
            <form
                wire:submit="save"
                class="capell-notifications"
            >
                <table>
                    <thead>
                        <tr>
                            <th scope="col">
                                <span class="fi-sr-only">
                                    {{ __('capell-admin::notification_preferences.message') }}
                                </span>
                            </th>
                            @foreach ($channels as $channel)
                                <th scope="col">{{ $channel->label() }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($choices as $choice)
                            @php($row = NotificationTicks::row($choice->group->key))
                            <tr wire:key="notification-{{ $row }}">
                                <th scope="row">
                                    {{ $choice->group->label }}
                                    <small>
                                        {{ $choice->group->description }}
                                    </small>
                                    <small>
                                        {{
                                            match (true) {
                                                $choice->group->mustBeSent => __('capell-admin::notification_preferences.always_sent'),
                                                ! $choice->mayChange => __('capell-admin::notification_preferences.set_by_role'),
                                                $choice->group->onlyByChoice => __('capell-admin::notification_preferences.off_until_chosen'),
                                                default => $choice->group->frequency?->getLabel(),
                                            }
                                        }}
                                    </small>
                                </th>
                                <x-capell-admin::notifications.boxes
                                    :channels="$channels"
                                    :group="$choice->group"
                                    :offered="$choice->offered"
                                    :model="'ticked.' . $row"
                                    :disabled="! $choice->mayChange"
                                />
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                <x-filament::button
                    type="submit"
                    wire:target="save"
                >
                    {{ __('capell-admin::notification_preferences.save') }}
                </x-filament::button>
            </form>
        @endif
    </x-filament::section>
</x-filament-panels::page>
