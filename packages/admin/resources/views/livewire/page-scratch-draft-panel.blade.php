@php
    use Capell\Admin\Support\Publishing\SavingMoment;

    $draft = $this->draft;
@endphp

{{-- Shown only to somebody who comes back to a page they left without saving. --}}
<div>
    @if ($draft)
        <section
            role="status"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3 text-sm shadow-sm dark:border-gray-700 dark:bg-gray-900"
            data-unsaved-changes
        >
            <p class="text-gray-950 dark:text-white">
                {{ __('capell-admin::page_saving.unsaved', ['time' => SavingMoment::say($draft->saved_at, $this->zone())]) }}
            </p>

            <div class="flex flex-wrap gap-2">
                <x-filament::button
                    wire:click="restore({{ $draft->id }}, '{{ $draft->revision ?? '' }}', '{{ $draft->content_hash }}')"
                    wire:confirm="{{ __('capell-admin::page_saving.restore_body') }}"
                    size="sm"
                >
                    {{ __('capell-admin::page_saving.restore') }}
                </x-filament::button>

                <x-filament::button
                    wire:click="discard({{ $draft->id }}, '{{ $draft->revision ?? '' }}', '{{ $draft->content_hash }}')"
                    wire:confirm="{{ __('capell-admin::page_saving.unsaved_discard_body') }}"
                    color="gray"
                    size="sm"
                >
                    {{ __('capell-admin::page_saving.discard') }}
                </x-filament::button>
            </div>
        </section>
    @endif
</div>
