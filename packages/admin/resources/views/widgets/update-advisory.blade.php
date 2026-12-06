<x-filament-widgets::widget>
    {{-- Titles only: the summaries live on the Upgrades page, which is the one place to act. --}}
    <x-filament::callout
        color="danger"
        icon="heroicon-o-shield-exclamation"
        :heading="__('capell-admin::dashboard.update_advisory_title')"
        :description="__('capell-admin::dashboard.update_advisory_description')"
    >
        <x-slot name="footer">
            <div class="flex w-full flex-col gap-3">
                <ul
                    class="list-disc space-y-1 ps-5 text-sm"
                    data-update-advisory-titles
                >
                    @foreach ($this->advisories() as $advisory)
                        <li>
                            {{ data_get($advisory, 'title', __('capell-admin::generic.security_advisory')) }}
                        </li>
                    @endforeach
                </ul>

                <div>
                    <x-filament::button
                        tag="a"
                        :href="$this->upgradeUrl()"
                        color="danger"
                        size="sm"
                        icon="heroicon-m-arrow-up-circle"
                    >
                        {{ __('capell-admin::dashboard.update_advisory_open_upgrade_center') }}
                    </x-filament::button>
                </div>
            </div>
        </x-slot>
    </x-filament::callout>
</x-filament-widgets::widget>
