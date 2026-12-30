{{-- What stands in the video's place when it cannot be shown and nothing can stand in for it. --}}
<div
    class="capell-film-panel"
    data-film-panel
>
    @if ($video->poster !== null)
        <img
            src="{{ $video->poster }}"
            alt=""
        />
    @endif

    <div>
        <p class="capell-film-title">{{ $message }}</p>
        @if ($showsWatchLink ?? false)
            <p class="capell-film-links">
                <a
                    href="{{ $video->watchUrl }}"
                    rel="noopener"
                    >{{ __('capell-frontend::video.watch_on', ['service' => $video->serviceName]) }}</a
                >
                <button
                    type="button"
                    data-film-choice
                    hidden
                >
                    {{ __('capell-frontend::video.change_choice') }}
                </button>
            </p>
        @elseif ($showsTranscriptLink ?? false)
            <p>
                @include('capell::partials.film.transcript-link')
            </p>
        @endif
    </div>
</div>
