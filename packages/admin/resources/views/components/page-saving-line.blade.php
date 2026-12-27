{{--
    The one line above the form of a page with something waiting, the same in every editor of a page. The editor has the
    actions `discardPageDraft`, `schedulePage` and `cancelPageSchedule`.
--}}
<div
    class="mb-6 flex flex-wrap items-center justify-between gap-x-6 gap-y-2 rounded-xl border border-gray-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-gray-900"
    role="status"
    data-page-saving-line
>
    <p>
        <span
            class="font-medium text-gray-950 dark:text-white"
            @if ($line->hint) title="{{ $line->hint }}" @endif
            >{{ $line->text }}</span
        >
        @if ($line->draftBy)
            <span
                class="text-gray-600 dark:text-gray-400"
                >{{ $line->draftBy }}</span
            >
        @endif
    </p>

    <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
        @if ($line->canChangeSchedule)
            <x-filament::link
                tag="button"
                type="button"
                wire:click="mountAction('schedulePage')"
                :aria-label="__('capell-admin::page_saving.change_schedule')"
            >
                {{ __('capell-admin::page_saving.change') }}
            </x-filament::link>
            <x-filament::link
                tag="button"
                type="button"
                color="gray"
                wire:click="mountAction('cancelPageSchedule')"
                :aria-label="__('capell-admin::page_saving.cancel_schedule')"
            >
                {{ __('capell-admin::page_saving.cancel') }}
            </x-filament::link>
        @endif

        @if ($line->liveUrl)
            <x-filament::link
                :href="$line->liveUrl"
                target="_blank"
                rel="noopener"
                color="gray"
            >
                {{ __('capell-admin::page_saving.see_live') }}
            </x-filament::link>
        @endif

        @if ($line->canDiscard)
            <x-filament::link
                tag="button"
                type="button"
                color="danger"
                wire:click="mountAction('discardPageDraft')"
            >
                {{ __('capell-admin::page_saving.discard') }}
            </x-filament::link>
        @endif
    </div>
</div>
