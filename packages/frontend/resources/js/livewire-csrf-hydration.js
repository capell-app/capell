;(() => {
    if (window.capellLivewireCsrfHydration) {
        return
    }

    const own = 'meta[name="csrf-token"][data-livewire-csrf-endpoint]'
    const script =
        document.currentScript ||
        document.querySelector('script[data-livewire-csrf-endpoint]')
    const state = (window.capellLivewireCsrfHydration = {
        token: '',
        request: null,
        endpoint: script?.getAttribute('data-livewire-csrf-endpoint') || '',
        replaying: false,
    })
    const retried = new WeakSet()
    const ownMeta = () => document.querySelector(own)
    const ensureMeta = () => {
        if (
            !state.endpoint ||
            document.querySelector('meta[name="csrf-token"]')
        ) {
            return
        }

        const element = document.createElement('meta')

        element.setAttribute('name', 'csrf-token')
        element.setAttribute('content', state.token)
        element.setAttribute('data-livewire-csrf-endpoint', state.endpoint)
        document.head.appendChild(element)
    }
    const current = () => {
        ensureMeta()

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

        state.request ??= fetch(state.endpoint, {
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

                return current()
            })
            .finally(() => {
                state.request = null
            })

        return state.request
    }
    const replay = (livewire, action) => {
        state.replaying = true

        try {
            Promise.resolve(
                livewire.fireAction(
                    action.component,
                    action.name,
                    action.params,
                    action.metadata,
                ),
            ).catch(() => {})
        } catch {
            state.replaying = false
        } finally {
            state.replaying = false
        }
    }

    const install = (livewire) => {
        if (
            state.installed ||
            typeof livewire?.interceptAction !== 'function' ||
            typeof livewire?.fireAction !== 'function'
        ) {
            return
        }

        state.installed = true

        livewire.interceptAction(({ action, onError }) => {
            if (state.replaying) {
                retried.add(action)
            }

            if (typeof onError === 'function') {
                onError(({ response, preventDefault }) => {
                    if (
                        response?.status !== 419 ||
                        retried.has(action) ||
                        !ownMeta()
                    ) {
                        return
                    }

                    preventDefault()
                    retried.add(action)
                    state.token = ''
                    ownMeta().setAttribute('content', '')
                    hydrate({ force: true })
                        .catch(() => '')
                        .then(() => replay(livewire, action))
                })
            }

            ensureMeta()

            if (!ownMeta() || current()) {
                return
            }

            action.defer()

            hydrate()
                .catch(() => '')
                .then((token) => {
                    if (!token) {
                        retried.add(action)
                    }

                    action.fire()
                })
        })

        if (typeof livewire.interceptRequest === 'function') {
            livewire.interceptRequest(({ request }) => {
                const headers = request?.options?.headers

                if (headers && current()) {
                    headers['X-CSRF-TOKEN'] = current()
                }
            })
        }
    }

    ensureMeta()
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
