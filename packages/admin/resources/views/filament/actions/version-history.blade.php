{{-- The page editor's History drawer: versions with restore, then the page's activity. --}}
<div class="capell-version-history space-y-6">
    {{-- The page's draft, or this person's own words where changes need a review: not a version. --}}
    @if ($autosavedAt ?? null)
        <div
            class="rounded-lg border border-dashed border-gray-300 px-4 py-3 text-sm dark:border-white/20"
            data-history-autosave
        >
            <p class="font-medium text-gray-950 dark:text-white">
                {{ __('capell-admin::scratch_drafts.history_autosave') }}
            </p>
            <p
                class="mt-0.5 text-xs text-gray-600 dark:text-gray-400"
                title="{{ \Capell\Core\Support\Dates\DisplayDate::dateTime($autosavedAt, weekday: true) }}"
            >
                {{ $draftSummary ?? __('capell-admin::scratch_drafts.history_autosave_body', ['time' => $autosavedAt->diffForHumans()]) }}
            </p>
        </div>
    @endif

    @livewire(
        \Capell\Admin\Filament\RelationManagers\EventSourcedHistoryRelationManager::class,
        ['ownerRecord' => $record, 'pageClass' => $pageClass],
        key('version-history-' . $record->getKey())
    )

    @if ($showsActivity)
        @livewire(
            \Capell\Admin\Filament\RelationManagers\ActivityHistoryRelationManager::class,
            ['ownerRecord' => $record, 'pageClass' => $pageClass, 'inEditorDrawer' => true],
            key('activity-history-' . $record->getKey())
        )
    @endif
</div>
