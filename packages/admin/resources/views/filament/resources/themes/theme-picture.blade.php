{{-- A small drawn page in the theme's own colours, with its real picture on top when there is one.
    A picture that cannot be loaded takes itself away, also when it failed before Alpine was there. --}}
<div
    class="capell-themes__drawing"
    aria-hidden="true"
>
    <i></i>
    <i></i>
    <i></i>
</div>
@if ($card->pictureUrl !== null)
    <img
        src="{{ $card->pictureUrl }}"
        alt="{{ __('capell-admin::themes_screen.theme_picture', ['theme' => $card->title]) }}"
        decoding="async"
        x-data
        x-init="$el.complete && $el.naturalWidth === 0 && $el.remove()"
        x-on:error="$el.remove()"
    />
@endif
