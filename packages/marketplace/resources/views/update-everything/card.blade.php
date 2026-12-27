@php
    $text = static fn (string $key, array $replace = []): string => (string) __('capell-marketplace::update_everything.' . $key, $replace);
    // Somebody ran the command on the server, or opened the site by hand.
    $openedByHand = $state === 'closed' && ! $siteIsClosed;
@endphp

<div
    class="rounded-lg border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900"
    data-update-everything
    data-update-everything-state="{{ $state }}"
>
    <h3 class="text-base font-semibold text-gray-950 dark:text-white">
        {{ $text(match (true) { $state === 'idle' => 'title', $openedByHand => 'opened_title', default => $state . '_title' }) }}
    </h3>

    @if ($state === 'idle')
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $text($obstacles === [] ? 'idle_body' : 'cannot_body') }}</p>
    @elseif ($state === 'ready' && $run->reason !== null)
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $text('failures.' . $run->reason) }}</p>
    @elseif ($openedByHand)
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $text('opened_body') }}</p>
    @elseif (in_array($state, ['refused', 'went_back', 'closed'], true))
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $text('failures.' . ($run->reason ?? 'unknown')) }}</p>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $text($state . '_body') }}</p>
    @else
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $text($state . '_body') }}</p>
    @endif

    @if ($obstacles !== [])
        <ul class="mt-3 space-y-1 text-sm text-gray-700 dark:text-gray-300">
            @foreach ($obstacles as $obstacle)
                <li>{{ $text('obstacles.' . $obstacle) }}</li>
            @endforeach
        </ul>
    @endif

    @if (in_array($state, ['looking', 'working'], true))
        <div
            wire:ignore
            class="mt-4"
            x-data="{
                steps: @js($progress['steps']),
                stopped: @js($progress['stopped']),
                unreachable: false,
                timer: null,
                init() {
                    this.timer = setInterval(() => this.ask(), 4000)
                },
                destroy() {
                    clearInterval(this.timer)
                },
                async ask() {
                    try {
                        const response = await fetch(@js($progressUrl), {
                            headers: { Accept: 'application/json' },
                        })
                        const answer = await response.json()

                        if (! response.ok) {
                            throw new Error()
                        }

                        this.unreachable = false

                        if (! answer.active) {
                            window.location.reload()

                            return
                        }

                        this.steps = answer.steps
                        this.stopped = answer.stopped
                    } catch (error) {
                        this.unreachable = true
                    }
                },
            }"
        >
            @if ($state === 'looking')
                <div
                    class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300"
                >
                    <x-filament::loading-indicator class="h-5 w-5" />
                    <span>{{ $text('looking_now') }}</span>
                </div>
            @else
                <ol class="space-y-3">
                    <template
                        x-for="step in steps"
                        :key="step.label"
                    >
                        <li
                            class="border-l-2 border-gray-200 pl-3 text-sm dark:border-white/10"
                            :aria-current="step.state === 'now' ? 'step' : null"
                        >
                            <span
                                class="font-medium text-gray-950 dark:text-white"
                                x-text="step.label"
                            ></span>
                            <span
                                class="text-gray-600 dark:text-gray-400"
                                x-text="@js(['waiting' => $text('step_waiting'), 'now' => $text('step_now'), 'done' => $text('step_done')])[step.state]"
                            ></span>
                        </li>
                    </template>
                </ol>
            @endif

            <p
                class="mt-3 text-sm text-gray-600 dark:text-gray-400"
                role="status"
                x-show="unreachable || stopped"
                x-text="unreachable ? @js($text('unreachable')) : @js($text('stopped'))"
                x-cloak
            ></p>
        </div>
    @endif

    @if ($state === 'ready')
        <h4 class="mt-4 text-sm font-semibold text-gray-950 dark:text-white">
            {{ $text('changes_title') }}
        </h4>
        <ul class="mt-1 space-y-1 text-sm text-gray-700 dark:text-gray-300">
            @foreach ($changes as $change)
                <li class="break-words">
                    {{ $change['name'] }} {{ $text(match (true) { $change['to'] === null => 'change_removed', $change['from'] === null => 'change_added', default => 'change_moved' }, ['from' => $change['from'], 'to' => $change['to']]) }}
                </li>
            @endforeach
        </ul>

        @if ($otherChanges !== [])
            <details class="mt-2 text-sm text-gray-700 dark:text-gray-300">
                <summary class="cursor-pointer">
                    {{ trans_choice('capell-marketplace::update_everything.other_changes', count($otherChanges)) }}
                </summary>
                <ul class="mt-1 space-y-1">
                    @foreach ($otherChanges as $change)
                        <li class="break-words">
                            {{ $change['name'] }} {{ $text(match (true) { $change['to'] === null => 'change_removed', $change['from'] === null => 'change_added', default => 'change_moved' }, ['from' => $change['from'], 'to' => $change['to']]) }}
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif

        @if ($run->heldBack !== [])
            <h4
                class="mt-4 text-sm font-semibold text-gray-950 dark:text-white"
            >
                {{ $text('held_back_title') }}
            </h4>
            <ul class="mt-1 space-y-1 text-sm text-gray-700 dark:text-gray-300">
                @foreach ($run->heldBack as $package)
                    <li class="break-words">
                        {{ $text('held_back', $package) }}
                    </li>
                @endforeach
            </ul>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $text('held_back_body') }}</p>
        @endif

        <h4 class="mt-4 text-sm font-semibold text-gray-950 dark:text-white">
            {{ $text('no_way_back_title') }}
        </h4>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $text('no_way_back_body') }}</p>
        @if ($majorChanges !== [])
            <p class="mt-1 text-sm break-words text-gray-600 dark:text-gray-400">{{ $text('new_major', ['names' => implode(', ', $majorChanges)]) }}</p>
        @endif

        <h4 class="mt-4 text-sm font-semibold text-gray-950 dark:text-white">
            {{ $text('copy_title') }}
        </h4>
        @if ($run->copy->value === 'person')
            <label
                class="mt-1 flex items-start gap-2 text-sm text-gray-700 dark:text-gray-300"
            >
                <x-filament::input.checkbox wire:model="hasCopy" />
                <span>{{ $text('copy_person') }}</span>
            </label>
            @error('hasCopy')
                <p class="text-danger-600 dark:text-danger-300 mt-1 text-sm" role="alert">{{ $message }}</p>
            @enderror
        @else
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $text('copy_' . $run->copy->value) }}</p>
        @endif
    @endif

    @if ($run?->detail !== null)
        <details
            class="mt-3"
            @if ($state === 'refused') open @endif
        >
            <summary
                class="cursor-pointer text-sm font-semibold text-gray-950 dark:text-white"
            >
                {{ $text('detail') }}
            </summary>
            <pre
                class="mt-2 max-h-96 overflow-auto rounded-md bg-gray-950 px-3 py-2 text-xs whitespace-pre-wrap text-gray-100"
                >{{ $run->detail }}</pre
            >
        </details>
    @endif

    @if ($run !== null && in_array($state, ['succeeded', 'went_back', 'closed'], true))
        @if ($run->copyLocation !== null)
            <p class="mt-3 text-sm break-words text-gray-600 dark:text-gray-400">{{ $text('copy_is_at', ['location' => $run->copyLocation]) }}</p>
        @elseif ($state === 'closed')
            <p class="mt-3 text-sm text-gray-600 dark:text-gray-400">{{ $text('copy_is_yours') }}</p>
        @endif

        @foreach (array_unique($run->notes) as $note)
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ $text('notes.' . $note) }}</p>
        @endforeach
    @endif

    @if ($state === 'closed' && ($siteIsClosed || $run->databaseChanged))
        <p class="mt-3 text-sm text-gray-600 dark:text-gray-400">{{ $text(match (true) { $openedByHand => 'command_opened', $run->continueRequested => 'again_soon', $run->databaseChanged => 'command_again', default => 'command_back' }) }}</p>
        <p class="mt-2 overflow-auto rounded-md bg-gray-950 px-3 py-2 font-mono text-xs text-gray-100 select-all">{{ $run->command }}</p>
        @if ($siteIsClosed && $run->databaseChanged)
            <p class="mt-3 text-sm text-gray-600 dark:text-gray-400">{{ $text('same_again') }}</p>
        @endif

        @if ($wayIn !== null)
            <p class="mt-3 text-sm break-words text-gray-600 dark:text-gray-400">{{ $text('way_in', ['address' => $wayIn]) }}</p>
        @endif
    @endif

    <div class="mt-4 flex flex-wrap gap-3">
        @if ($obstacles === [] && in_array($state, ['idle', 'refused', 'went_back', 'unanswered'], true))
            <x-filament::button
                wire:click="look"
                wire:loading.attr="disabled"
                >{{ $text($state === 'idle' ? 'look' : 'look_again') }}</x-filament::button
            >
        @endif

        @if ($state === 'ready' && $obstacles === [])
            <x-filament::button
                wire:click="start('{{ $run->id }}')"
                wire:loading.attr="disabled"
                >{{ $text('start') }}</x-filament::button
            >
        @endif

        @if ($state === 'closed' && ! $run->continueRequested && $siteIsClosed)
            <x-filament::button
                wire:click="again"
                wire:loading.attr="disabled"
                >{{ $text('again') }}</x-filament::button
            >
        @endif

        @if (in_array($state, ['ready', 'refused', 'succeeded', 'went_back', 'unanswered'], true) || $openedByHand)
            <x-filament::button
                color="gray"
                wire:click="clear"
                wire:loading.attr="disabled"
                >{{ $text($state === 'ready' ? 'not_now' : 'hide') }}</x-filament::button
            >
        @endif
    </div>

    @if (in_array($state, ['idle', 'ready', 'refused', 'went_back', 'unanswered'], true))
        <details
            class="mt-4"
            @if ($obstacles !== []) open @endif
        >
            <summary
                class="cursor-pointer text-sm font-semibold text-gray-950 dark:text-white"
            >
                {{ $text('by_hand') }}
            </summary>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ $text('by_hand_info') }}</p>
            <p class="mt-2 overflow-auto rounded-md bg-gray-950 px-3 py-2 font-mono text-xs text-gray-100 select-all">{{ $command }}</p>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ $text('by_hand_paid') }}</p>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ $text('by_hand_held_back') }}</p>
        </details>
    @endif
</div>
