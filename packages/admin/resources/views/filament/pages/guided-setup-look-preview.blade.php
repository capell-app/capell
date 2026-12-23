<div
    data-guided-setup-look-preview
    class="overflow-hidden rounded-xl border border-gray-200 p-6"
    style="background-color: {{ $page }}; color: {{ $text }}"
    aria-label="{{ __('capell-admin::setup.preview') }}"
    role="group"
>
    <p
        style="font-family: {{ $headingFont }}"
        class="text-2xl font-semibold"
    >
        {{ $name !== '' ? $name : __('capell-admin::setup.preview') }}
    </p>
    <p
        style="font-family: {{ $bodyFont }}"
        class="mt-2 text-sm"
    >
        {{ $tagline !== '' ? $tagline : __('capell-admin::setup.preview_text') }}
    </p>
    <span
        style="background-color: {{ $colour }}; color: {{ $buttonText }}; font-family: {{ $bodyFont }}"
        class="mt-4 inline-block rounded-lg px-4 py-2 text-sm font-medium"
    >
        {{ __('capell-admin::setup.preview_button') }}
    </span>
</div>
@if ($themeDecides)
    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('capell-admin::setup.preview_theme_decides') }}</p>
@endif
