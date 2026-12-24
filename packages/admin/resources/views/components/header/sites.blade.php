@php
    use Capell\Admin\Contracts\Support\FlagIconRenderer;
    use Capell\Admin\Enums\ResourceEnum;
    use Capell\Admin\Support\AdminSurfaceLookup;
    use Capell\Admin\Support\SitePermissionScopeResolver;
    use Filament\Support\Icons\Heroicon;

    $flagIconRenderer = app(FlagIconRenderer::class);
    $currentSiteId = $activeSiteId ?? request()->integer('site') ?: (int) session('capell.current_site_id', 0);
    $currentSite = $currentSiteId > 0 ? $sites->firstWhere('id', $currentSiteId) : null;
    // One site: there is nothing to switch between, so the header only offers a link to preview it.
    // Prefer the site's default domain; a site can have several domains and languages in any order.
    $singleSite = $sites->count() === 1 ? $sites->first() : null;
    $singleSitePreviewUrl = $singleSite?->defaultDomain?->full_url ?? $singleSite?->siteDomains->first()?->full_url;
@endphp

{{-- Large screens only: below lg these move into the Tools menu (header.site-rows). --}}
@if ($sites->count() === 1)
    @if ($singleSitePreviewUrl)
        <x-filament::button
            :href="$singleSitePreviewUrl"
            :icon="Heroicon::OutlinedArrowTopRightOnSquare"
            color="gray"
            tag="a"
            target="_blank"
            rel="noopener"
            :aria-label="__('capell-admin::generic.preview_site')"
            class="max-lg:hidden"
            data-capell-site-preview
        >
            {{ __('capell-admin::generic.preview_site') }}
        </x-filament::button>
    @endif
@else
    <x-filament::dropdown
        placement="bottom-end"
        shift
        @class(['block', 'max-lg:hidden' => ! ($onSmallScreens ?? false)])
        data-capell-site-switcher
    >
        <x-slot name="trigger">
            <x-filament::button
                :icon="Heroicon::OutlinedBuildingStorefront"
                color="gray"
                type="button"
                :aria-label="__('capell-admin::generic.site_switcher_label', ['site' => $currentSite?->name ?? __('capell-admin::generic.all_sites')])"
            >
                {{ $currentSite?->name ?? __('capell-admin::generic.all_sites') }}
            </x-filament::button>
        </x-slot>
        @if (($offersEverySite ?? false) && $currentSite !== null)
            <x-filament::dropdown.list>
                <x-filament::dropdown.list.item
                    :href="request()->fullUrlWithQuery(['site' => SitePermissionScopeResolver::EVERY_SITE])"
                    :icon="Heroicon::OutlinedGlobeAlt"
                    tag="a"
                    data-capell-every-site
                >
                    {{ __('capell-admin::generic.all_sites') }}
                </x-filament::dropdown.list.item>
            </x-filament::dropdown.list>
        @endif
        @foreach ($sites as $site)
            @php
            $isCurrentSite = $currentSiteId === (int) $site->id;
            $canEditSite = auth()->user()?->can('update', $site) ?? false;
        @endphp

            <x-filament::dropdown.header class="font-semibold">
                {{ $site->name }}
            </x-filament::dropdown.header>
            <x-filament::dropdown.list>
                @if ($isCurrentSite)
                    <x-filament::dropdown.list.item
                        :icon="Heroicon::CheckCircle"
                        aria-current="true"
                    >
                        {{ __('capell-admin::generic.current_site') }}
                    </x-filament::dropdown.list.item>
                @else
                    <x-filament::dropdown.list.item
                        :href="request()->fullUrlWithQuery(['site' => $site->id])"
                        :icon="Heroicon::OutlinedBuildingStorefront"
                        tag="a"
                    >
                        {{ __('capell-admin::generic.use_site_in_admin', ['site' => $site->name]) }}
                    </x-filament::dropdown.list.item>
                @endif

                @if ($canEditSite)
                    <x-filament::dropdown.list.item
                        :href="AdminSurfaceLookup::resource(ResourceEnum::Site)::getUrl('edit', ['record' => $site->id])"
                        :icon="Heroicon::OutlinedCog6Tooth"
                        tag="a"
                    >
                        {{ __('capell-admin::generic.edit_site_settings') }}
                    </x-filament::dropdown.list.item>
                @endif
            </x-filament::dropdown.list>

            @if ($site->siteDomains->isNotEmpty())
                <x-filament::dropdown.list>
                    @foreach ($site->siteDomains as $siteDomain)
                        <x-filament::dropdown.list.item
                            :href="$siteDomain->full_url"
                            :tooltip="$siteDomain->full_url"
                            tag="a"
                            target="_blank"
                        >
                            <span class="flex items-center gap-2">
                                @if ($siteDomain->language->flag)
                                    {!!
                                    $flagIconRenderer->render(
                                        $siteDomain->language->flag,
                                        $siteDomain->language->name,
                                    )
                                !!}
                                @endif

                                <span>{{ $siteDomain->full_url }}</span>
                            </span>
                        </x-filament::dropdown.list.item>
                    @endforeach
                </x-filament::dropdown.list>
            @endif
        @endforeach
    </x-filament::dropdown>
@endif
