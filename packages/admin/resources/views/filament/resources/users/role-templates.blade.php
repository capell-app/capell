<x-filament-panels::page>
    <p class="text-sm text-gray-600 dark:text-gray-400">
        {{ __('capell-admin::role_presets.page_intro') }}
    </p>

    <div class="grid gap-4 md:grid-cols-3">
        @foreach ($this->roles() as $role)
            <x-filament::section
                :heading="$role['label']"
                :description="$role['summary']"
            >
                <p class="mb-3 text-xs text-gray-500 dark:text-gray-400">{{ __('capell-admin::role_presets.one_site') }}</p>

                <h3 class="text-sm font-medium">
                    {{ __('capell-admin::role_presets.can_heading') }}
                </h3>
                <ul class="mb-3 list-disc ps-5 text-sm">
                    @foreach ($role['can'] as $line)
                        <li>{{ $line }}</li>
                    @endforeach
                </ul>

                <h3 class="text-sm font-medium">
                    {{ __('capell-admin::role_presets.cannot_heading') }}
                </h3>
                <ul class="list-disc ps-5 text-sm">
                    @foreach ($role['cannot'] as $line)
                        <li>{{ $line }}</li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endforeach
    </div>
</x-filament-panels::page>
