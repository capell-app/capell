{{-- The versions list and restore, shown in the page editor's Version history drawer. --}}
<div class="capell-version-history">
    @livewire(
        \Capell\Admin\Filament\RelationManagers\EventSourcedHistoryRelationManager::class,
        ['ownerRecord' => $record, 'pageClass' => $pageClass],
        key('version-history-' . $record->getKey())
    )
</div>
