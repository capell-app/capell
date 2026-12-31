@php
    use Capell\Admin\Actions\Media\BuildMediaUsageItemsAction;
    use Capell\Admin\Actions\Media\CountOmittedMediaUsageAction;
    use Capell\Admin\Filament\Resources\Media\Actions\DeleteMediaTableAction;
    use Capell\Admin\Support\Media\MediaUseFinder;
    use Capell\Core\Models\Media;

    /** @var Media|null $record */
    $usageMedia = $record instanceof Media ? $record : null;
    $showAll = (bool) ($getLivewire()->showAllMediaUsage ?? false);
    $items = BuildMediaUsageItemsAction::run($usageMedia, $showAll);
    $omitted = $showAll ? 0 : CountOmittedMediaUsageAction::run($usageMedia);
    $use = $usageMedia instanceof Media ? resolve(MediaUseFinder::class)->for($usageMedia) : null;
    $reason = $use?->reason(DeleteMediaTableAction::offersReplace($usageMedia));

    // Places the list above does not know, such as an address pasted into a page's words.
    // Compared with the whole list, so one left for "show all" is not brought forward.
    $listed = array_column(BuildMediaUsageItemsAction::run($usageMedia, true), null, 'url');
    foreach ($use->places ?? [] as $place) {
        // By address, because two pages can have the same name; one without an address has only its name.
        if ($place->url !== null ? ! array_key_exists($place->url, $listed) : ! in_array($place->title, array_column($listed, 'title'), true)) {
            $items[] = ['type' => $place->type, 'title' => $place->title, 'url' => $place->url];
        }
    }
@endphp

@if ($reason !== null)
    <p class="mb-3 text-sm font-medium text-gray-950 dark:text-white" role="status" data-capell-media-kept>
        {{ $reason }}
    </p>
@endif

@if ($use !== null && $use->hidden > 0)
    <p class="mb-3 text-sm text-gray-600 dark:text-gray-300">
        {{ trans_choice('capell-admin::media_usage.hidden_places', $use->hidden, ['count' => $use->hidden]) }}
    </p>
@endif

@if ($use?->hasHistory())
    <p class="mb-3 text-sm text-gray-600 dark:text-gray-300">{{ __('capell-admin::media_usage.history_hint') }}</p>
@endif

@if ($items === [] && $reason !== null)
@elseif ($items === [])
    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('capell-admin::media.no_usage') }}</p>
@else
    <div
        class="divide-y divide-gray-200 overflow-hidden rounded-lg border border-gray-200 dark:divide-white/10 dark:border-white/10"
    >
        @foreach ($items as $item)
            <div class="flex items-center justify-between gap-3 px-4 py-3">
                <p class="min-w-0 truncate text-sm font-medium text-gray-950 dark:text-white">
                    <span
                        class="me-2 font-normal text-gray-500 dark:text-gray-400"
                        >{{ $item['type'] }}</span
                    >
                    {{ $item['title'] }}
                </p>

                @if ($item['url'] !== null)
                    <a
                        href="{{ $item['url'] }}"
                        class="text-primary-600 hover:text-primary-500 dark:text-primary-400 shrink-0 text-sm font-medium"
                    >
                        {{ __('capell-admin::media.open') }}
                    </a>
                @endif
            </div>
        @endforeach
    </div>

    @if ($omitted > 0)
        <div
            class="mt-3 flex flex-wrap items-center justify-between gap-3 text-sm text-gray-600 dark:text-gray-300"
        >
            <p>{{ trans_choice('capell-admin::media.usage_omitted', $omitted, ['count' => $omitted]) }}</p>
            <button
                type="button"
                wire:click="showAllUsage"
                class="text-primary-600 hover:text-primary-500 dark:text-primary-400 font-medium"
            >
                {{ __('capell-admin::media.usage_show_all') }}
            </button>
        </div>
    @endif
@endif
