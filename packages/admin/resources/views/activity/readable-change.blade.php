@php
    use Capell\Admin\Data\Activity\ReadableChangeData;

    /** @var ReadableChangeData $change */
@endphp

<div
    class="py-3"
    data-change
>
    <p class="font-medium text-gray-950 dark:text-white">{{ $change->label }}</p>
    @if ($change->sentence !== null)
        <p class="mt-1 text-gray-700 dark:text-gray-200">{{ $change->sentence }}</p>
    @else
        <div class="{{ $onlyAfter ? '' : 'sm:grid-cols-2' }} mt-1 grid gap-2">
            @unless ($onlyAfter)
                <div class="min-w-0 rounded bg-gray-50 p-2 dark:bg-white/5">
                    <span
                        class="block text-xs text-gray-600 dark:text-gray-300"
                        >{{ $beforeLabel }}</span
                    >
                    <p class="break-words text-gray-700 dark:text-gray-200">
                        @forelse ($change->before as $part)
                            {{-- Struck through and underlined, so a change can be read without its colour. --}}
                            @if ($part['changed'])
                                <del
                                    class="bg-danger-50 dark:bg-danger-400/10 decoration-2"
                                    >{{ $part['text'] }}</del
                                >
                            @else
                                {{ $part['text'] }}
                            @endif
                        @empty
                            <span
                                class="text-gray-500 italic dark:text-gray-400"
                            >
                                {{ __('capell-admin::event-sourcing.empty_value') }}
                            </span>
                        @endforelse
                    </p>
                </div>
            @endunless
            <div
                class="bg-primary-50 dark:bg-primary-900/20 min-w-0 rounded p-2"
            >
                @unless ($onlyAfter)
                    <span
                        class="block text-xs text-gray-600 dark:text-gray-300"
                        >{{ $afterLabel }}</span
                    >
                @endunless
                <p class="break-words text-gray-700 dark:text-gray-200">
                    @forelse ($change->after as $part)
                        @if ($part['changed'] && ! $onlyAfter)
                            <ins
                                class="bg-success-50 dark:bg-success-400/10 font-semibold decoration-2 underline-offset-2"
                                >{{ $part['text'] }}</ins
                            >
                        @else
                            {{ $part['text'] }}
                        @endif
                    @empty
                        <span class="text-gray-500 italic dark:text-gray-400">
                            {{ __('capell-admin::event-sourcing.empty_value') }}
                        </span>
                    @endforelse
                </p>
            </div>
        </div>
    @endif
</div>
