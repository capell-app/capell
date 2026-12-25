{{-- A small drawn page in the theme's own colours, with its real picture on top when there is one. --}}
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
        loading="lazy"
        decoding="async"
        onerror="this.remove()"
    />
@endif
