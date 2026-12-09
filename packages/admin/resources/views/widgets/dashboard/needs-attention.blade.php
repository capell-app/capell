@php
    $findings = $this->findings();
    $refreshedAt = $this->refreshedAt();
@endphp
<x-filament-widgets::widget>
    {{-- The shared report layout: findings worst first, each with its severity and a link to fix it. --}}
    <div
        class="space-y-4"
        data-capell-dashboard-attention
    >
        <x-capell-admin::list-kit.report
            :findings="$findings"
            :heading="__('capell-admin::dashboard.attention_heading')"
            :description="__('capell-admin::dashboard.attention_description')"
            :empty-state="__('capell-admin::dashboard.attention_clear')"
        />
        @if ($refreshedAt !== null)
            <p class="text-xs text-gray-500 dark:text-gray-400">
                {{ __('capell-admin::dashboard.attention_refreshed', ['time' => $refreshedAt->diffForHumans()]) }}
            </p>
        @endif
        <div class="flex flex-wrap gap-x-5 gap-y-2 text-sm">
            @if (\Capell\Admin\Filament\Pages\Reports\PublishingReadinessReport::canAccess() && \Capell\Admin\Filament\Pages\Reports\PublishingReadinessReport::shouldRegisterNavigation())
                <x-filament::link
                    :href="\Capell\Admin\Filament\Pages\Reports\PublishingReadinessReport::getUrl()"
                    >{{ __('capell-admin::dashboard.review_publishing') }}</x-filament::link
                >
            @endif
            @if (\Capell\Admin\Filament\Pages\SiteHealthPage::canAccess())
                <x-filament::link
                    :href="\Capell\Admin\Filament\Pages\SiteHealthPage::getUrl()"
                    >{{ __('capell-admin::navigation.site_health') }}</x-filament::link
                >
            @endif
            @if (\Capell\Admin\Filament\Pages\ExtensionsPage::canAccess())
                <x-filament::link
                    :href="\Capell\Admin\Filament\Pages\ExtensionsPage::getUrl()"
                    >{{ __('capell-admin::dashboard.review_extensions') }}</x-filament::link
                >
            @endif
        </div>
    </div>
</x-filament-widgets::widget>
