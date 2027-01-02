@php
    use Capell\Admin\Support\Media\MediaDisplay;
    use Capell\Core\Models\Media;
    use Filament\Support\Icons\Heroicon;

    /** @var Media $media */
    $media = $getRecord();
    $picture = filled($getState()) ? MediaDisplay::pictureUrl($media, (string) $getState()) : null;
    $length = $media->isVideo() ? MediaDisplay::length($media) : null;
@endphp

<div
    class="capell-media-card-picture"
    data-media-card-picture
>
    @if (filled($picture))
        <img
            src="{{ $picture }}"
            alt=""
            loading="lazy"
        />
    @elseif (! $media->isVideo())
        <x-filament::icon
            :icon="Heroicon::OutlinedDocument"
            class="capell-media-card-file"
        />
    @endif

    @if ($media->isVideo())
        <span
            class="capell-media-card-play"
            data-media-card-play
        >
            <x-filament::icon :icon="Heroicon::Play" />
        </span>
    @endif

    @if ($length !== null)
        <span
            class="capell-media-card-length"
            data-media-card-length
        >
            <span
                class="sr-only"
                >{{ __('capell-admin::media.video_length') }}</span
            >
            {{ $length }}
        </span>
    @endif
</div>
