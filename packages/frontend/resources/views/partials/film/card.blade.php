@php
    /** @var \Capell\Frontend\Data\VideoPlayerData $player */
    $line = $player->playsFromService()
        ? __('capell-frontend::video.plays_from', ['service' => $player->serviceName])
        : ($player->tracks !== [] ? __('capell-frontend::video.with_captions') : null);
@endphp

<div
    class="capell-film-frame"
    data-film-frame
>
    <a
        class="capell-film-card"
        href="{{ $player->watchUrl }}"
        data-film-play
        data-film-provider="{{ $player->provider }}"
        @if ($player->consentPurpose !== null && $player->consentPurpose !== $player->provider)
            data-film-purpose="{{ $player->consentPurpose }}"
        @endif
        data-film-source="{{ $player->url }}"
        data-film-title="{{ $player->title }}"
        @if ($player->mimeType !== null)
            data-film-type="{{ $player->mimeType }}"
        @endif
    >
        @if ($player->poster !== null)
            <img
                src="{{ $player->poster }}"
                alt=""
                loading="lazy"
                decoding="async"
            />
        @elseif (! $player->playsFromService())
            {{-- No picture of its own: the film's first moment. --}}
            <video
                src="{{ $player->url }}#t=0.1"
                preload="metadata"
                muted
                playsinline
                tabindex="-1"
                aria-hidden="true"
            ></video>
        @endif
        <span class="capell-film-caption">
            <span
                class="capell-film-mark"
                aria-hidden="true"
            >
                <svg viewBox="0 0 20 20" fill="currentColor"><path d="M6 4.5v11l9-5.5z" /></svg>
            </span>
            <span class="capell-film-text">
                <span
                    class="capell-film-hidden"
                    >{{ __('capell-frontend::video.play') }}</span
                >
                <span class="capell-film-title">{{ $player->title }}</span>
                @if ($line !== null)
                    <span class="capell-film-line">{{ $line }}</span>
                @endif
            </span>
        </span>
    </a>
    <template data-film-tracks>
        @foreach ($player->tracks as $track)
            <track
                kind="captions"
                src="{{ $track->url }}"
                srclang="{{ $track->language }}"
                label="{{ $track->label }}"
                @if ($track->default) default @endif
            />
        @endforeach
    </template>
</div>
