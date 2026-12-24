@php
    use Capell\Admin\Support\Media\MediaDisplay;
    use Capell\Core\Models\Media;
    use Capell\Core\Support\Dates\DisplayDate;
    use Illuminate\Support\Number;

    /** @var Media|null $record */
    $summaryMedia = $record instanceof Media ? $record : null;
    $previewUrl = $summaryMedia?->isImage() ? $summaryMedia->getFullUrl() : null;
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

    @if ($facts !== [])
        <p class="text-xs text-gray-500 dark:text-gray-400">{{ implode(' · ', $facts) }}</p>
    @endif
</div>
