@php
    use Capell\Admin\Actions\Media\ResolvePublicMediaLinkAction;
    use Capell\Admin\Support\Media\MediaDisplay;
    use Capell\Core\Models\Media;
    use Capell\Core\Support\Dates\DisplayDate;
    use Illuminate\Support\Number;

    /** @var Media|null $record */
    $summaryMedia = $record instanceof Media ? $record : null;
    $previewUrl = $summaryMedia?->isImage() ? MediaDisplay::pictureUrl($summaryMedia, $summaryMedia->getFullUrl()) : null;
    $film = $summaryMedia?->isVideo() ? $summaryMedia : null;
    $filmAddress = $film === null ? null : ResolvePublicMediaLinkAction::run($film);
    $filmPlaysHere = $filmAddress !== null && $film?->externalVideoProvider()?->isStreamingService() !== true;
    $filmPicture = $film?->videoPoster()?->url();
    $width = $summaryMedia?->getCustomProperty('width');
    $height = $summaryMedia?->getCustomProperty('height');
    $facts = $summaryMedia === null
        ? []
        : array_values(array_filter([
            MediaDisplay::typeLabel($summaryMedia),
            is_numeric($width) && is_numeric($height) ? (int) $width . ' × ' . (int) $height : null,
            $summaryMedia->isFileBacked() ? Number::fileSize((int) $summaryMedia->size) : null,
            MediaDisplay::fileName($summaryMedia),
            DisplayDate::date($summaryMedia->created_at),
        ], fn (mixed $fact): bool => filled($fact)));
@endphp

<div
    class="flex flex-col gap-2"
    data-media-edit-summary
>
    @if ($previewUrl !== null)
        <img
            src="{{ $previewUrl }}"
            alt=""
            class="max-h-80 w-full rounded-lg border border-gray-200 bg-gray-50 object-contain dark:border-white/10 dark:bg-white/5"
        />
    @endif

    @if ($filmPlaysHere)
        <video
            src="{{ $filmAddress }}"
            @if ($filmPicture) poster="{{ $filmPicture }}" @endif
            controls
            playsinline
            preload="metadata"
            aria-label="{{ MediaDisplay::name($film) }}"
            class="aspect-video w-full rounded-lg bg-black"
        ></video>
    @elseif ($filmPicture)
        <img
            src="{{ $filmPicture }}"
            alt=""
            class="aspect-video w-full rounded-lg bg-black object-cover"
        />
    @endif

    @if ($film !== null && ! $filmPlaysHere && $filmAddress !== null)
        <p class="text-sm">
            <a
                href="{{ $filmAddress }}"
                target="_blank"
                rel="noopener noreferrer"
                class="text-primary-600 hover:text-primary-500 dark:text-primary-400 font-medium"
                >{{ __('capell-admin::media.video_watch_on', ['service' => $film->externalVideoProvider()?->serviceName()]) }}</a
            >
        </p>
    @endif

    @if ($facts !== [])
        <p
            class="text-xs text-gray-500 dark:text-gray-400"
            {{-- A file name can be longer than a phone is wide. --}}
            style="overflow-wrap: anywhere"
        >{{ implode(' · ', $facts) }}</p>
    @endif
</div>
