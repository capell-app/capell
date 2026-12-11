<x-filament-panels::page>
    <div
        class="max-w-xl space-y-4"
        data-admin-problem="{{ $this->status }}"
    >
        <p class="text-base text-gray-700 dark:text-gray-200">
            {{ $this->getMessage() }}
        </p>

        @if (filled($whoToAsk = $this->getWhoToAsk()))
            <p class="text-sm text-gray-600 dark:text-gray-400">
                {{ $whoToAsk }}
            </p>
        @endif

        <x-filament::button
            tag="a"
            :href="$this->getHomeUrl()"
            color="gray"
        >
            {{ __('capell-admin::problem.back_to_dashboard') }}
        </x-filament::button>
    </div>
</x-filament-panels::page>
