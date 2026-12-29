@props([
    'film',
])
{{--
    A place for a video, prepared by BuildVideoPlaceAction. Every visitor gets the same HTML; the
    player's script picks what this visitor sees. Without a script the picture is a plain link.
--}}
@php
    /** @var \Capell\Frontend\Data\VideoPlaceData $film */
    $video = $film->video;
    $standard = $film->standard;
    $shown = $video ?? $standard;
    // The buttons of the window and the corner player, which the script draws.
    $words = [
        'close' => __('capell-frontend::video.player_close'),
        'minimise' => __('capell-frontend::video.player_minimise'),
        'expand' => __('capell-frontend::video.player_expand'),
        'play' => __('capell-frontend::video.player_play'),
        'pause' => __('capell-frontend::video.player_pause'),
        'seek' => __('capell-frontend::video.player_seek'),
    ];
    $hasTranscript = $video !== null && ($film->transcriptUrl !== null || $video->transcript !== null);
@endphp

@unless ($film->isEmpty())
    <div
        data-film
        data-film-opens="{{ $film->opensWindow ? 'window' : 'place' }}"
        data-film-shows="{{ $video !== null ? 'video' : ($standard !== null ? 'standard' : 'picture') }}"
        data-film-words="{{ json_encode($words, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) }}"
        {{ $attributes->class(['capell-component capell-film']) }}
    >
        <link
            rel="stylesheet"
            href="{{ $film->styleUrl }}"
        />
        <div data-film-show>
            @if ($shown !== null)
                @include('capell::partials.film.card', ['player' => $shown])
                @if ($video === null)
                    @include('capell::partials.film.transcript', ['player' => $standard])
                @endif
            @else
                @include('capell::partials.film.picture')
            @endif
        </div>
        <div
            data-film-note
            role="status"
        ></div>
        @if ($hasTranscript && $film->transcriptUrl === null)
            @include('capell::partials.film.transcript', ['player' => $video])
        @endif

        @if ($video !== null && $standard !== null)
            <template data-film-part="standard">
                @include('capell::partials.film.card', ['player' => $standard])
                @include('capell::partials.film.transcript', ['player' => $standard])
            </template>
        @endif

        @if ($shown !== null && $film->hasPictureCard())
            <template data-film-part="picture">
                @include('capell::partials.film.picture')
            </template>
        @endif

        @if ($video !== null)
            <template data-film-part="unreachable">
                @include('capell::partials.film.panel', ['message' => __('capell-frontend::video.unreachable'), 'showsTranscriptLink' => $hasTranscript])
            </template>
            <template data-film-part="unreachable-note">
                <p>{{ __('capell-frontend::video.unreachable_named', ['title' => $video->title]) }}</p>
                @if ($hasTranscript)
                    <p>
                        @include('capell::partials.film.transcript-link')
                    </p>
                @endif
            </template>

            @if ($video->playsFromService())
                @php($service = ['service' => $video->serviceName])
                <template data-film-part="ask">
                    <div
                        class="capell-film-panel capell-film-ask"
                        data-film-panel
                        role="group"
                        aria-label="{{ __('capell-frontend::video.plays_from_service', $service) }}"
                    >
                        @if ($video->poster !== null)
                            <img
                                src="{{ $video->poster }}"
                                alt=""
                            />
                        @endif

                        <div>
                            <p>{{ __('capell-frontend::video.plays_from_service', $service) }}</p>
                            <p>
                                <button
                                    type="button"
                                    data-film-allow
                                >
                                    {{ __('capell-frontend::video.allow_and_play', $service) }}
                                </button>
                                <a
                                    href="{{ $video->watchUrl }}"
                                    rel="noopener"
                                    >{{ __('capell-frontend::video.watch_on', $service) }}</a
                                >
                            </p>
                        </div>
                    </div>
                </template>
                <template data-film-part="refused">
                    @include('capell::partials.film.panel', ['message' => $video->title, 'showsWatchLink' => true])
                </template>
                <template data-film-part="refused-note">
                    <p>{{ __('capell-frontend::video.refused', $service) }}</p>
                    <p class="capell-film-links">
                        <button
                            type="button"
                            data-film-choice
                            hidden
                        >
                            {{ __('capell-frontend::video.change_choice') }}
                        </button>
                        <a
                            href="{{ $video->watchUrl }}"
                            rel="noopener"
                            >{{ __('capell-frontend::video.watch_on', $service) }}</a
                        >
                    </p>
                </template>
            @endif
        @endif

        <script
            src="{{ $film->scriptUrl }}"
            defer
        ></script>
    </div>
@endunless
