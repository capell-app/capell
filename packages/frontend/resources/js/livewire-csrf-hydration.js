// A public page that runs Livewire is served with an empty CSRF token, so the shared HTML cache can
// store one copy for every visitor. This fetches the visitor's own token from the never-cached
// endpoint named on <meta name="csrf-token" data-livewire-csrf-endpoint>, only when Livewire first
// has something to send. Livewire reads that meta tag before each update.
//
// An action that fires before the token is here is held until it arrives, or cancelled if the fetch
// fails. An update refused with a 419 (the session expired) refetches the token, so the next try works.
// If another script owns the page's csrf-token meta tag (the host application's own), this does nothing.
//
// wire:navigate re-runs body scripts and swaps the head, which puts the empty meta tag back. The
// state lives on window and everything is registered once per full page load.
;(() => {
    if (window.capellLivewireCsrfHydration) {
        return
    }

    const state = (window.capellLivewireCsrfHydration = {
        token: '',
        request: null,
    })
    const ownMeta = () =>
        document.querySelector(
            'meta[name="csrf-token"][data-livewire-csrf-endpoint]',
        )
    const hostOwnsToken = () =>
        document.querySelector(
            'meta[name="csrf-token"]:not([data-livewire-csrf-endpoint])',
        ) !== null
    const current = () => {
        const element = ownMeta()

        if (!element) {
            return ''
        }

        if (state.token && element.getAttribute('content') !== state.token) {
            element.setAttribute('content', state.token)
        }

        return element.getAttribute('content') || ''
    }
    const hydrate = ({ force = false } = {}) => {
        const element = ownMeta()

        if (!element) {
            return Promise.resolve('')
        }

        if (current() && !force) {
            return Promise.resolve(current())
        }

        state.request ??= fetch(
            element.getAttribute('data-livewire-csrf-endpoint'),
            {
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            },
        )
            .then((response) => {
                if (!response.ok) {
                    throw new Error('CSRF token request failed.')
                }

                return response.json()
            })
            .then((payload) => {
                state.token =
                    typeof payload?.token === 'string' ? payload.token : ''

                return current()
            })
            .finally(() => {
                state.request = null
            })

        return state.request
    }

    const install = (livewire) => {
        if (
            state.installed ||
            hostOwnsToken() ||
            typeof livewire?.interceptAction !== 'function'
        ) {
            return
        }

        state.installed = true

        livewire.interceptAction(({ action }) => {
            if (!ownMeta() || current()) {
                return
            }

            action.defer()

            hydrate()
                .then((token) => (token ? action.fire() : action.cancel()))
                .catch(() => action.cancel())
        })

        if (typeof livewire.interceptRequest === 'function') {
            livewire.interceptRequest(({ request, onError }) => {
                const headers = request?.options?.headers

                if (headers && current()) {
                    headers['X-CSRF-TOKEN'] = current()
                }

                if (typeof onError !== 'function') {
                    return
                }

                onError(({ response, preventDefault }) => {
                    if (response?.status !== 419) {
                        return
                    }

                    preventDefault()
                    state.token = ''
                    ownMeta()?.setAttribute('content', '')
                    hydrate({ force: true }).catch(() => {})
                })
            })
        }
    }

    document.addEventListener('livewire:navigated', current)

    if (window.Livewire) {
        install(window.Livewire)
    } else {
        document.addEventListener(
            'livewire:init',
            () => install(window.Livewire),
            {
                once: true,
            },
        )
    }
})()
