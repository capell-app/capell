{{-- Always in the topbar, at every width; narrow screens never move these into the sidebar. --}}
<div
    class="flex items-center gap-x-1"
    data-capell-header-actions
>
    @livewire('capell-admin::header.admin-workspace-switcher')
    @livewire('capell-admin::header.admin-tools')
</div>
