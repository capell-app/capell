@livewire(
    \Capell\Admin\Filament\RelationManagers\ActivityHistoryRelationManager::class,
    ['ownerRecord' => $record, 'pageClass' => $pageClass],
    key('activity-history-' . $record->getKey())
)
