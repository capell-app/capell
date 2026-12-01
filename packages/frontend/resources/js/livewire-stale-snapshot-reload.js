// After a release, a page rendered by the previous release still holds Livewire snapshots that the
// new release can refuse (a Livewire upgrade can require snapshot fields the old page never wrote).
// Livewire answers those updates with a 404, which it would otherwise show as an error modal
// containing the 404 page. A 404 can also mean the record behind the page has gone, and a reload is
// the useful answer to both, so offer one. If it is declined, later 404s get Livewire's own modal.
//
// wire:navigate re-runs body scripts while keeping the same Livewire runtime, so the state lives on
// window and the interceptor is registered once per full page load.
;(() => {
    if (window.capellLivewireStaleSnapshotReload) {
        return
    }

    const state = (window.capellLivewireStaleSnapshotReload = {
        installed: false,
        declined: false,
    })
    // Replaced with the translated, JSON-encoded prompt by LivewireStaleSnapshotReloadScript.
    const message = '__CAPELL_STALE_SNAPSHOT_RELOAD_MESSAGE__'

    const install = (livewire) => {
        if (
            state.installed ||
            typeof livewire?.interceptRequest !== 'function'
        ) {
            return
        }

        state.installed = true

        livewire.interceptRequest(({ onError }) => {
            onError(({ response, preventDefault }) => {
                if (response?.status !== 404 || state.declined) {
                    return
                }

                preventDefault()

                if (window.confirm(message)) {
                    window.location.reload()
                } else {
                    state.declined = true
                }
            })
        })
    }

    if (window.Livewire) {
        install(window.Livewire)
    } else {
        document.addEventListener(
            'livewire:init',
            () => install(window.Livewire),
            { once: true },
        )
    }
})()
