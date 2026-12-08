<div
    class="fi-capell-suggested-redirects-banner mb-6 flex flex-col gap-3 rounded-lg bg-warning-50 px-4 py-3 ring-1 ring-warning-100 md:flex-row md:items-center md:justify-between dark:bg-warning-400/10 dark:ring-white/10"
    role="status"
>
    <div class="flex items-start gap-3">
        <x-filament::icon
            icon="heroicon-o-arrow-uturn-right"
            class="h-6 w-6 shrink-0 text-warning-500"
        />
        <div class="space-y-0.5">
            <p class="text-sm font-medium text-warning-800 dark:text-white">
                {{ trans_choice('capell-admin::redirect_suggestions.banner_title', $count, ['count' => $count]) }}
            </p>
            <p class="text-sm text-warning-700 dark:text-gray-300">
                {{ trans_choice('capell-admin::redirect_suggestions.banner_description', $count, ['count' => $count, 'matched' => $matched]) }}
            </p>
        </div>
    </div>

    <x-filament::button
        color="warning"
        size="sm"
        wire:click="mountAction('suggestedRedirects')"
    >
        {{ __('capell-admin::redirect_suggestions.review') }}
    </x-filament::button>
</div>
