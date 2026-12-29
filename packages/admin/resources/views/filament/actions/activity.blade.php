@livewire(
    \Capell\Admin\Filament\RelationManagers\ActivityHistoryRelationManager::class,
    ['ownerRecord' => $record, 'pageClass' => $pageClass, 'inEditorDrawer' => true],
    key('activity-history-' . $record->getKey())
)
