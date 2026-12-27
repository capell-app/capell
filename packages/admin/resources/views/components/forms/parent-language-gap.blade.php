@props([
    'message',
    'parentUrl' => null,
])

{{-- The parent opens in another tab, so coming back to this window asks again whether it has the language now. --}}
<span
    x-data
    x-on:focus.window="$wire.$refresh()"
    data-parent-language-gap
>
    {{ $message }}
    @if ($parentUrl)
        <x-filament::link
            :href="$parentUrl"
            target="_blank"
            rel="noopener"
            size="sm"
        >
            {{ __('capell-admin::parent_languages.open_parent') }}
        </x-filament::link>
    @endif
</span>
