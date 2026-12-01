// After a release, a page rendered by the previous release still holds Livewire snapshots that the
// new release can refuse: a Livewire upgrade can require snapshot fields the old page never wrote,
// and a removed or renamed component no longer resolves. Livewire answers those updates with a 404,
// which it would otherwise show as an error modal containing the 404 page. Reloading renders the
// page afresh, so offer that once instead.
;(() => {
    const message =
        'This page has been updated since you opened it.\nWould you like to refresh the page?'
    let offered = false

    const install = (livewire) => {
        if (typeof livewire?.interceptRequest !== 'function') {
            return
        }

        livewire.interceptRequest(({ onError }) => {
            onError(({ response, preventDefault }) => {
                if (response?.status !== 404) {
                    return
                }

                preventDefault()

                if (offered) {
                    return
                }

                offered = true

                if (window.confirm(message)) {
                    window.location.reload()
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
