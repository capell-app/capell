@php
    use Filament\Support\Icons\Heroicon;
@endphp

{{-- The words on the screen, to be kept elsewhere while they cannot be saved here. --}}
<x-filament::button
    color="gray"
    :icon="Heroicon::OutlinedClipboardDocument"
    x-on:click="copyText()"
    data-capell-copy-my-text
>
    {{ $config['copyTextLabel'] ?? __('capell-admin::button.copy_my_text') }}
</x-filament::button>
<div
    x-cloak
    x-show="copiedMessage"
    class="w-full"
>
    <p
        role="status"
        class="text-sm text-gray-700 dark:text-gray-300"
        x-text="copiedMessage"
    ></p>
    <x-filament::input.wrapper
        x-show="uncopiedText"
        class="fi-fo-textarea mt-2"
    >
        <textarea
            x-bind:value="uncopiedText"
            aria-label="{{ $config['copyTextLabel'] ?? __('capell-admin::button.copy_my_text') }}"
            readonly
            rows="6"
        ></textarea>
    </x-filament::input.wrapper>
</div>
