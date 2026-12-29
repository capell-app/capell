@php
    use Capell\Admin\Support\Notifications\NotificationTicks;
    use Capell\Admin\Support\Notifications\SlackConnection;
@endphp

<x-filament-panels::page>
    <x-filament::section
        :heading="__('capell-admin::notification_settings.slack')"
    >
        <div class="capell-notifications-slack">
            @if (! $slackInstalled)
                <p>
                    {{ __('capell-admin::notification_settings.slack_missing') }}
                    <code>
                        composer require {{ SlackConnection::PACKAGE }}
                    </code>
                </p>
            @else
                <p>
                    {{ $slackLabel === null ? __('capell-admin::notification_settings.slack_off') : __('capell-admin::notification_settings.slack_connected', ['channel' => $slackLabel]) }}
                </p>
                <div class="capell-notifications-actions">
                    {{ $this->testSlackAction }} {{ $this->connectSlackAction }} {{ $this->disconnectSlackAction }}
                </div>
            @endif
        </div>
    </x-filament::section>

    <x-filament::section>
        <form
            wire:submit="save"
            class="capell-notifications"
        >
            <div class="capell-notifications-role">
                <label for="notification-role">
                    {{ __('capell-admin::notification_settings.role') }}
                </label>
                <x-filament::input.wrapper>
                    <x-filament::input.select
                        id="notification-role"
                        wire:model.live="role"
                    >
                        @foreach ($roles as $roleKey => $roleName)
                            <option value="{{ $roleKey }}">
                                {{ $roleName }}
                            </option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>

            @if ($groups === [])
                <p>{{ __('capell-admin::notification_settings.empty') }}</p>
            @else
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

                            <th scope="col">
                                {{ __('capell-admin::notification_settings.may_change') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($groups as $group)
                            @php($row = NotificationTicks::row($group->key))
                            <tr
                                wire:key="notification-{{ $roleRow }}-{{ $row }}"
                            >
                                <th scope="row">
                                    {{ $group->label }}
                                    <small>{{ $group->description }}</small>
                                    <small>
                                        @if (in_array($group->key, $chosenHere, true))
                                            <x-filament::link
                                                tag="button"
                                                type="button"
                                                size="sm"
                                                wire:click="useDefault('{{ $row }}')"
                                            >
                                                {{ __('capell-admin::notification_settings.use_standard') }}
                                            </x-filament::link>
                                        @else
                                            {{ __('capell-admin::notification_settings.standard') }}
                                        @endif
                                    </small>
                                </th>
                                <x-capell-admin::notifications.boxes
                                    :channels="$channels"
                                    :group="$group"
                                    :offered="array_values(array_intersect($group->channels ?? [], array_keys($channels)))"
                                    :model="'ticked.' . $roleRow . '.' . $row"
                                />
                                <td class="capell-notifications-may">
                                    <label>
                                        <span>
                                            {{ __('capell-admin::notification_settings.may_change') }}
                                        </span>
                                        <x-filament::input.wrapper>
                                            <x-filament::input.select
                                                wire:model="mayChange.{{ $roleRow }}.{{ $row }}"
                                                :aria-label="$group->label . ': ' . __('capell-admin::notification_settings.may_change')"
                                            >
                                                <option value="1">
                                                    {{ __('capell-admin::notification_settings.yes') }}
                                                </option>
                                                <option value="0">
                                                    {{ __('capell-admin::notification_settings.no') }}
                                                </option>
                                            </x-filament::input.select>
                                        </x-filament::input.wrapper>
                                    </label>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                <x-filament::button
                    type="submit"
                    wire:target="save"
                >
                    {{ __('capell-admin::notification_settings.save') }}
                </x-filament::button>
            @endif
        </form>
    </x-filament::section>
</x-filament-panels::page>
