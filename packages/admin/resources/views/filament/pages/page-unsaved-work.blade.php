{{-- Above the form, where somebody who comes back sees it first, also on a phone. --}}
<div class="capell-page-unsaved-work">
    @livewire(
        \Capell\Admin\Filament\Livewire\PageScratchDraftPanel::class,
        ['pageId' => $pageId, 'recordClass' => $recordClass, 'currentContext' => $currentContext],
        key('page-unsaved-work')
    )
</div>
