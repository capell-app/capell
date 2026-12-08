@php
    use Capell\Admin\Filament\Resources\Media\Tables\MediaTable;
    use Capell\Core\Models\Media;

    $record = $getRecord();
    $card = $record instanceof Media ? MediaTable::cardData($record) : null;
    $badgeClasses = [
        'success' => 'bg-success-50 text-success-700 ring-success-600/20 dark:bg-success-400/10 dark:text-success-300',
        'warning' => 'bg-warning-50 text-warning-700 ring-warning-600/20 dark:bg-warning-400/10 dark:text-warning-300',
        'gray' => 'bg-gray-50 text-gray-700 ring-gray-600/20 dark:bg-white/5 dark:text-gray-300',
    ];
@endphp

@once
    <style>
        .capell-media-card-record {
            padding: 0;
            position: relative;
        }

        .capell-media-card-record.fi-ta-record-with-content-prefix {
            grid-template-columns: minmax(0, 1fr);
        }

        .capell-media-card-record > .fi-ta-record-checkbox {
            position: absolute;
            inset-inline-start: 1rem;
            top: 1rem;
            z-index: 20;
        }

        .capell-media-card-record > .fi-ta-record-content-ctn {
            min-width: 0;
            padding: 0;
        }

        .fi-ta-content-ctn .fi-ta-content .capell-media-card-record > .fi-ta-record-content-ctn .fi-ta-record-content {
            padding: 0;
        }

        .capell-media-card-record .fi-ta-actions {
            align-items: center;
            background: rgb(255 255 255 / 0.92);
            border-radius: 9999px;
            box-shadow: 0 1px 2px rgb(0 0 0 / 0.08);
            inset-inline-end: 0.75rem;
            margin: 0;
            padding: 0.25rem;
            position: absolute;
            top: 0.75rem;
            z-index: 10;
        }

        .dark .capell-media-card-record .fi-ta-actions {
            background: rgb(3 7 18 / 0.82);
            box-shadow: 0 0 0 1px rgb(255 255 255 / 0.1);
        }
    </style>
@endonce

@if ($card !== null)
    <div
        class="group overflow-hidden rounded-lg bg-white shadow-sm ring-1 ring-gray-950/5 transition duration-150 hover:-translate-y-0.5 hover:shadow-md dark:bg-gray-900 dark:ring-white/10"
    >
        <a
            href="{{ $card['editUrl'] }}"
            class="relative block aspect-[16/10] w-full overflow-hidden bg-gray-100 dark:bg-gray-950"
        >
            @if ($card['previewUrl'] !== null)
                <img
                    src="{{ $card['previewUrl'] }}"
                    alt=""
                    class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.02]"
                    loading="lazy"
                />
            @else
                <div
                    class="flex h-full w-full items-center justify-center text-gray-400 dark:text-gray-500"
                >
                    @svg($card['isVideo'] ? 'heroicon-o-film' : 'heroicon-o-document', 'h-12 w-12')
                </div>
            @endif

            @if ($card['isVideo'])
                <span
                    class="absolute inset-0 flex items-center justify-center"
                    aria-hidden="true"
                >
                    <span class="rounded-full bg-black/55 p-3 text-white">
                        @svg('heroicon-s-play', 'h-6 w-6')
                    </span>
                </span>
            @endif
        </a>

        <div class="space-y-3 p-4">
            <div class="min-w-0">
                <h3
                    class="truncate text-sm font-semibold text-gray-950 dark:text-white"
                >
                    <a
                        href="{{ $card['editUrl'] }}"
                        class="hover:underline"
                        >{{ $card['title'] }}</a
                    >
                </h3>
                @if ($card['caption'] !== null)
                    <p class="mt-0.5 truncate text-xs text-gray-500 dark:text-gray-400">{{ $card['caption'] }}</p>
                @endif
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="{{ $badgeClasses['gray'] }} rounded-md px-2 py-1 text-xs font-medium ring-1"
                >
                    {{ $card['typeLabel'] }}
                </span>
                <span
                    class="{{ $badgeClasses['gray'] }} rounded-md px-2 py-1 text-xs font-medium ring-1"
                    @if ($card['sizeTooltip'] !== null) title="{{ $card['sizeTooltip'] }}" @endif
                >
                    {{ $card['sizeLabel'] }}
                </span>
                <span
                    class="{{ $badgeClasses[$card['usageColor']] }} rounded-md px-2 py-1 text-xs font-medium ring-1"
                >
                    {{ $card['usageLabel'] }}
                </span>
                @if ($card['healthLabel'] !== null)
                    <span
                        class="{{ $badgeClasses['warning'] }} rounded-md px-2 py-1 text-xs font-medium ring-1"
                        title="{{ $card['healthTooltip'] }}"
                    >
                        {{ $card['healthLabel'] }}
                    </span>
                @endif
            </div>

            <p class="truncate border-t border-gray-100 pt-3 text-xs text-gray-500 dark:border-white/10 dark:text-gray-400">
                {{ __('capell-admin::media.attached_to') }}:
                @if ($card['ownerUrl'] !== null)
                    <a
                        href="{{ $card['ownerUrl'] }}"
                        class="text-primary-600 dark:text-primary-400 font-medium hover:underline"
                        >{{ $card['ownerLabel'] }}</a
                    >
                @else
                    {{ $card['ownerLabel'] }}
                @endif
            </p>
        </div>
    </div>
@endif
