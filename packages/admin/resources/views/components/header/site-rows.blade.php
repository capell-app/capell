@php
    use Filament\Support\Icons\Heroicon;

    /** @var \Illuminate\Support\Collection<int, \Capell\Core\Models\Site> $sites */
@endphp

{{-- The header's Preview site and site switcher, as Tools rows for screens below lg. --}}
@foreach ($sites as $site)
    @php
        $previewUrl = $site->defaultDomain?->full_url ?? $site->siteDomains->first()?->full_url;
        $isCurrentSite = (int) $site->id === $currentSiteId;
    @endphp

    @if ($sites->count() > 1)
        @if ($isCurrentSite)
            <x-filament::dropdown.list.item
                :icon="Heroicon::CheckCircle"
                disabled
                aria-current="true"
                data-capell-site-row
            >
                {{ $site->name }}
            </x-filament::dropdown.list.item>
        @else
            <x-filament::dropdown.list.item
                tag="a"
                :href="$switchUrl($site->id)"
                :icon="Heroicon::OutlinedBuildingStorefront"
                data-capell-site-row
            >
                {{ __('capell-admin::generic.use_site_in_admin', ['site' => $site->name]) }}
            </x-filament::dropdown.list.item>
        @endif
    @endif

    @if ($previewUrl && ($sites->count() === 1 || $isCurrentSite))
        <x-filament::dropdown.list.item
            tag="a"
            :href="$previewUrl"
            target="_blank"
            :icon="Heroicon::OutlinedArrowTopRightOnSquare"
            data-capell-site-preview-row
        >
            {{ __('capell-admin::generic.preview_site') }}
        </x-filament::dropdown.list.item>
    @endif
@endforeach
