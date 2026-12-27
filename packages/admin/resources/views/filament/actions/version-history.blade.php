{{-- The page editor's History drawer: versions with restore, then the page's activity. --}}
<div class="capell-version-history space-y-6">
    {{-- The page's draft is not a version yet. --}}
    @if ($draftBy ?? null)
        <p
            class="rounded-lg border border-dashed border-gray-300 px-4 py-3 text-sm text-gray-950 dark:border-white/20 dark:text-white"
            data-history-draft
        >
            {{ $draftBy }}
        </p>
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
