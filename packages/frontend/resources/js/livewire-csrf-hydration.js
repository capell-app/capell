// Public pages that run Livewire are served with an empty CSRF token, so the shared HTML cache can
// store one copy for every visitor. This fills in the visitor's own token from the never-cached
// endpoint named on <meta name="csrf-token" data-csrf-endpoint>. Livewire reads that meta tag before
// each update, so the token only has to be there before the first one is sent.
//
// wire:navigate re-runs body scripts and swaps the head, which puts the empty meta tag back. The
// state lives on window and the listener is registered once per full page load.
;(() => {
    if (window.capellLivewireCsrfHydration) {
        return
    }

    const state = (window.capellLivewireCsrfHydration = {
        token: '',
        request: null,
    })
    const meta = () =>
        document.querySelector('meta[name="csrf-token"][data-csrf-endpoint]')
    const apply = () => {
        const element = meta()

        if (
            element &&
            state.token &&
            element.getAttribute('content') !== state.token
        ) {
            element.setAttribute('content', state.token)
        }
    }
    const hydrate = () => {
        const element = meta()

        if (!element) {
            return
        }

        if (state.token) {
            apply()

            return
        }

        state.request ??= fetch(element.getAttribute('data-csrf-endpoint'), {
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error('CSRF token request failed.')
                }

                return response.json()
            })
            .then((payload) => {
                state.token =
                    typeof payload?.token === 'string' ? payload.token : ''
                apply()
            })
            .catch(() => {})
            .finally(() => {
                state.request = null
            })
    }

    document.addEventListener('livewire:navigated', hydrate)
    hydrate()
})()
