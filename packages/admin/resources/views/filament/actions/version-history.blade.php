{{-- The page editor's History drawer: versions with restore, then the page's activity. --}}
<div class="capell-version-history space-y-6">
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
