<div
    data-guided-setup-look-preview
    class="overflow-hidden rounded-xl border border-gray-200 bg-white p-6 text-gray-900"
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
        class="mt-2 text-sm text-gray-600"
    >
        {{ $tagline !== '' ? $tagline : __('capell-admin::setup.preview_text') }}
    </p>
    <span
        style="background-color: {{ $colour }}; font-family: {{ $bodyFont }}"
        class="mt-4 inline-block rounded-lg px-4 py-2 text-sm font-medium text-white"
    >
        {{ __('capell-admin::setup.preview_button') }}
    </span>
</div>
