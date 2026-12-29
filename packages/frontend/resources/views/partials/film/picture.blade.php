{{-- The place's own picture and link, where there is no video. --}}
<div
    class="capell-film-panel"
    data-film-panel
>
    @if ($film->picture !== null)
        <img
            src="{{ $film->picture }}"
            alt=""
        />
    @endif

    <div>
        @if ($film->title !== null)
            <p class="capell-film-title">{{ $film->title }}</p>
        @endif

        @if ($film->linkUrl !== null)
            <p><a href="{{ $film->linkUrl }}">{{ $film->linkLabel ?? __('capell-frontend::video.see_all') }}</a></p>
        @endif
    </div>
</div>
