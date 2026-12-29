<?php

$roundedImages = \Capell\Frontend\Actions\ResolvePublicRoundedImagesAction::run();

?>

@props([
    'height' => null,
    'lightbox' => false,
    'loop' => null,
    'media',
    'media_type' => null,
    'preview' => null,
    'rounded' => $roundedImages,
    'size' => null,
    'sizes' => null,
    'srcset' => null,
    'square' => false,
    'alt' => null,
    'fetchpriority' => null,
    'decoding' => 'async',
    'width' => null,
    'loading' => null,
])
{{-- format-ignore-start --}}
@php
    use Capell\Core\Contracts\Media\MediaContract;
    use Capell\Core\Enums\MediaConversionEnum;
    use Capell\Frontend\Actions\ResolvePublicMediaAltTextAction;
    use Capell\Frontend\Actions\ResolvePublicMediaSourceAction;
    use Capell\Frontend\Enums\PublicMediaKind;

    /** @var MediaContract $media */
    throw_unless($media instanceof MediaContract, InvalidArgumentException::class, '"media" must be an instance of ' . MediaContract::class . ', ' . $media::class . ' given.');

    $conversionDimensions = MediaConversionEnum::defaultDimensionsByConversionValue();

    $conversionWidths = collect($conversionDimensions)
        ->map(fn (array $dimensions): int => $dimensions['width'])
        ->all();

    $sizeAliases = [
        'thumb' => MediaConversionEnum::Thumbnail->value,
    ];

    $normalizedSize = is_string($size) ? ($sizeAliases[$size] ?? $size) : null;
    $sizeConversion = is_string($normalizedSize) ? MediaConversionEnum::tryFrom($normalizedSize) : null;

    if (! $width && ! $height) {
        if ($sizeConversion instanceof MediaConversionEnum) {
            $width = $sizeConversion->defaultWidth();
            $height = $sizeConversion->defaultHeight();
        } else {
            [$width, $height] = [
                $media->getCustomProperty('width', 600),
                $media->getCustomProperty('height', 400),
            ];
        }
    }

    $alt ??= ResolvePublicMediaAltTextAction::run($media);

    $source = ResolvePublicMediaSourceAction::run($media, $media_type, $preview);
    // A film with a preview picture has always opened enlarged; one without does when it is asked for.
    $opensEnlarged = $lightbox || $preview;

    $preferredConversion = $sizeConversion instanceof MediaConversionEnum
        ? $sizeConversion->value
        : null;

    $targetWidth = is_numeric($width) ? (int) $width : null;

    if ($targetWidth !== null && $targetWidth > 0 && $preferredConversion === null) {
        foreach ($conversionWidths as $conversionName => $conversionWidth) {
            if ($conversionWidth >= $targetWidth) {
                $preferredConversion = $conversionName;
                break;
            }
        }

        $preferredConversion ??= MediaConversionEnum::Large->value;
    }

    $availableConversions = array_keys($conversionWidths);

    if ($preferredConversion !== null) {
        $preferredIndex = array_search($preferredConversion, $availableConversions, true);

        if ($preferredIndex !== false) {
            $higherOrEqual = array_slice($availableConversions, $preferredIndex);
            $lower = array_reverse(array_slice($availableConversions, 0, $preferredIndex));
            $availableConversions = array_merge($higherOrEqual, $lower);
        }
    }

    $imageSrc = $media->getAvailableFullUrl($availableConversions);

    $conversionSrcset = collect($conversionWidths)
        ->map(function (int $conversionWidth, string $conversionName) use ($media): ?string {
            if (! $media->hasConversion($conversionName)) {
                return null;
            }

            return $media->getFullUrl($conversionName) . ' ' . $conversionWidth . 'w';
        })
        ->filter()
        ->implode(', ');

    $resolvedSrcset = null;

    if ($media->hasResponsiveImages()) {
        $resolvedSrcset = $media->getSrcset();
    } elseif ($conversionSrcset !== '') {
        $resolvedSrcset = $conversionSrcset;
    } elseif ($srcset) {
        $resolvedSrcset = is_array($srcset) ? implode(',', $srcset) : $srcset;
    }

    $lcpMediaUrl = \Capell\Frontend\Facades\Frontend::getFrontendData('lcpMediaUrl');
    $canonicalMediaUrl = $media->getFullUrl();

    if ($fetchpriority === null && is_string($lcpMediaUrl) && in_array($lcpMediaUrl, [$canonicalMediaUrl, $imageSrc], true)) {
        $fetchpriority = 'high';
        $loading ??= 'eager';
    }
@endphp
{{-- format-ignore-end --}}
@if ($source->kind !== PublicMediaKind::Picture && $source->url === '')
    {{-- The library no longer knows where this item is, so there is nothing to show. --}}
@elseif ($source->kind === PublicMediaKind::Film)
    <div class="capell-component capell-media-index relative h-full">
        <video
            @if ($opensEnlarged)
                data-group="{{ $loop ? 'gallery-' . ($loop->parent?->iteration ?? 1) : 'gallery' }}"
                data-type="video"
                data-lightbox="{{ $source->url }}"
            @endif
            @if ($source->poster)
                poster="{{ $source->poster }}"
            @endif
            width="{{ $width }}"
            height="{{ $height }}"
            class="{{
                collect([
                    'capell-component capell-media-index',
                    $opensEnlarged ? 'lightbox cursor-pointer transform' : null,
                    'object-cover',
                    $rounded && $size !== 'lg' ? 'rounded' : null,
                    $rounded && $size === 'lg' ? 'rounded-lg' : null,
                    $rounded === 'full' ? 'rounded-full' : null,
                    $square ? 'aspect-square' : null,
                ])->filter()->implode(' ')
            }} {{ $attributes->get('class') }}"
            controls
            playsinline
            preload="{{ $source->poster ? 'none' : 'metadata' }}"
            alt="{{ $alt }}"
            @if ($alt !== '')
                aria-label="{{ $alt }}"
            @endif
            @if ($loading)
                loading="{{ $loading }}"
            @endif
        >
            <source
                src="{{ $source->url }}"
                @if ($source->mimeType)
                    type="{{ $source->mimeType }}"
                @endif
            />
            {{ __('Your browser does not support the video tag.') }}
        </video>
        @if ($opensEnlarged)
            <span
                class="pointer-events-none absolute inset-0 flex items-center justify-center"
                aria-hidden="true"
            >
                @svg('heroicon-s-play', 'text-secondary h-20 w-20 rounded-full bg-white/80 p-4 opacity-75')
            </span>
        @endif
    </div>
@elseif ($source->kind === PublicMediaKind::ProviderFilm)
    <x-capell::media.film
        :film="\Capell\Frontend\Actions\BuildVideoPlaceAction::run($media, title: $alt !== '' ? $alt : null, picture: $preview instanceof MediaContract ? $preview : null, opensWindow: (bool) $opensEnlarged)"
        :class="'capell-media-index ' . $attributes->get('class')"
    />
@elseif ($source->kind === PublicMediaKind::Sound)
    <audio
        src="{{ $source->url }}"
        controls
        preload="none"
        @if ($alt !== '')
            aria-label="{{ $alt }}"
        @endif
        class="capell-component capell-media-index w-full max-w-full"
    ></audio>
@elseif ($source->kind === PublicMediaKind::Document)
    <a
        href="{{ $source->url }}"
        class="capell-component capell-media-index underline"
    >
        {{ $alt !== '' ? $alt : $media->getName() }}
    </a>
@else
    @php
        $loading ??= $fetchpriority === 'high' ? 'eager' : 'lazy';
    @endphp

    <img
        src="{{ $imageSrc }}"
        @if ($resolvedSrcset)
            srcset="{{ $resolvedSrcset }}"
        @endif
        @if ($sizes)
            sizes="{{ $sizes }}"
        @endif
        width="{{ $width }}"
        height="{{ $height }}"
        alt="{{ $alt }}"
        decoding="{{ $decoding }}"
        @if ($fetchpriority)
            fetchpriority="{{ $fetchpriority }}"
        @endif
        @if ($loading)
            loading="{{ $loading }}"
        @endif
        @if ($lightbox)
            role="button"
            tabindex="0"
            aria-label="{{ __('capell-frontend::generic.open_image') }}: {{ $alt }}"
        @endif
        {{
            $attributes->class([
                $rounded && $size !== 'lg' ? 'rounded' : null,
                'capell-component capell-media-index',
                $rounded && $size === 'lg' ? 'rounded-lg' : null,
                $rounded === 'full' ? 'rounded-full' : null,
                $lightbox ? 'lightbox cursor-pointer' : null,
                $square ? 'aspect-square' : null,
            ])
        }}
    />
@endif
