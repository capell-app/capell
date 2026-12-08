@php
    use Filament\Support\Enums\IconSize;
    use Filament\Support\Icons\Heroicon;

    /** @var \Illuminate\Support\Collection<int, \Capell\Core\Models\Site> $sites */
    $rowClass = 'fi-dropdown-list-item fi-dropdown-list-item-color-gray flex w-full items-center gap-2 rounded-md p-2 text-sm whitespace-nowrap transition-colors duration-75 outline-none hover:bg-gray-50 focus:bg-gray-50 dark:hover:bg-white/5 dark:focus:bg-white/5';
    $iconClass = 'fi-dropdown-list-item-icon h-5 w-5 text-gray-400 dark:text-gray-500';
@endphp

{{-- The header's Preview site and site switcher, as Tools rows for screens below lg. --}}
@foreach ($sites as $site)
    @php
        $previewUrl = $site->defaultDomain?->full_url ?? $site->siteDomains->first()?->full_url;
        $isCurrentSite = (int) $site->id === $currentSiteId;
    @endphp

    @if ($sites->count() > 1)
        @if ($isCurrentSite)
            <span
                class="{{ $rowClass }}"
                aria-current="true"
                data-capell-site-row
            >
                @svg(Heroicon::CheckCircle->getIconForSize(IconSize::Small), $iconClass)
                {{ $site->name }}
            </span>
        @else
            <a
                class="{{ $rowClass }}"
                href="{{ $switchUrl($site->id) }}"
                data-capell-site-row
            >
                @svg(Heroicon::OutlinedBuildingStorefront->getIconForSize(IconSize::Small), $iconClass)
                {{ __('capell-admin::generic.use_site_in_admin', ['site' => $site->name]) }}
            </a>
        @endif
    @endif

    @if ($previewUrl && ($sites->count() === 1 || $isCurrentSite))
        <a
            class="{{ $rowClass }}"
            href="{{ $previewUrl }}"
            target="_blank"
            rel="noopener"
            data-capell-site-preview-row
        >
            @svg(Heroicon::OutlinedArrowTopRightOnSquare->getIconForSize(IconSize::Small), $iconClass)
            {{ __('capell-admin::generic.preview_site') }}
        </a>
    @endif
@endforeach
