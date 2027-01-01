@props([
    'time',
    'since' => null,
    'continue',
    'discard',
])

{{-- Shown only to somebody who comes back to work they left without saving. --}}
<section
    role="status"
    {{ $attributes->class(['flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3 text-sm shadow-sm dark:border-gray-700 dark:bg-gray-900']) }}
    data-unsaved-changes
>
    <div>
        <p class="text-gray-950 dark:text-white">
            {{ __('capell-admin::page_saving.unsaved', ['time' => $time]) }}
        </p>
        @if ($since)
            <p
                class="text-gray-600 dark:text-gray-400"
                data-saved-since
            >
                {{ $since }}
            </p>
        @endif
    </div>

    <div class="flex flex-wrap gap-2">
        <x-filament::button
            wire:click="{{ $continue }}"
            wire:confirm="{{ __('capell-admin::page_saving.restore_body') }}"
            size="sm"
        >
            {{ __('capell-admin::page_saving.restore') }}
        </x-filament::button>

        <x-filament::button
            wire:click="{{ $discard }}"
            wire:confirm="{{ __('capell-admin::page_saving.unsaved_discard_body') }}"
            color="gray"
            size="sm"
        >
            {{ __('capell-admin::page_saving.discard') }}
        </x-filament::button>
    </div>
</section>
