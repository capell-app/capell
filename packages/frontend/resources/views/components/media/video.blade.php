@php
    use Capell\Frontend\Actions\ResolvePublicMediaAltTextAction;
    use Capell\Frontend\Actions\ResolvePublicMediaSourceAction;
    use Capell\Frontend\Enums\PublicMediaKind;
@endphp

@props([
    'height' => null,
    'media' => null,
    'image' => null,
    'width' => null,
])
@php
    $source = ResolvePublicMediaSourceAction::run($media, 'video', $image);
    $title = ResolvePublicMediaAltTextAction::run($media);
@endphp

@if ($source->url === '')
    {{-- The library no longer knows where this film is, so there is nothing to play. --}}
@elseif ($source->kind === PublicMediaKind::ProviderFilm)
    <div class="capell-component capell-media-video relative min-h-full">
        <x-capell::media.film
            :film="\Capell\Frontend\Actions\BuildVideoPlaceAction::run($media, title: $title !== '' ? $title : null, picture: $image instanceof \Capell\Core\Contracts\Media\MediaContract ? $image : null, opensWindow: false)"
        />
    </div>
@else
    <div class="capell-component capell-media-video relative min-h-full">
        <video
            class="aspect-video min-h-full object-cover object-top"
            controls
            playsinline
            preload="{{ $source->poster ? 'none' : 'metadata' }}"
            @if ($title !== '')
                aria-label="{{ $title }}"
            @endif
            @if ($width && $height)
                width="{{ $width }}"
                height="{{ $height }}"
            @endif
            @if ($source->poster)
                poster="{{ $source->poster }}"
            @endif
        >
            <source
                src="{{ $source->url }}"
                @if ($source->mimeType)
                    type="{{ $source->mimeType }}"
                @endif
            />
        </video>
    </div>
@endif
