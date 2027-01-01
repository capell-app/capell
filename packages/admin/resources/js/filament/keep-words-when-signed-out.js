import { personOfPage } from './person-of-page.js'

// When a sign-in has ended, Livewire asks to reload the page, or goes to the sign-in screen, and what was
// typed is gone. Here the form stays as it is. A message says what happened, the person signs in in another
// tab, and this page then carries on with the token of the new session. The page editor has its own message.
export function keepWordsWhenSignedOut(livewire, page = document) {
    if (typeof livewire?.interceptRequest !== 'function') return

    const isPageEditor = () =>
        page.querySelector('[data-capell-content-lock-notices]') !== null

    const notice = () =>
        isPageEditor() ? null : page.querySelector('[data-capell-signed-out]')

    const show = (state) => {
        const element = notice()
        if (!element) return false

        element.dataset.state = state
        element.hidden = state === ''
        for (const part of element.querySelectorAll('[data-capell-when]'))
            part.hidden = part.dataset.capellWhen !== state

        return true
    }

    const useToken = (token) => {
        page.querySelector('meta[name="csrf-token"]')?.setAttribute(
            'content',
            token,
        )
        page.querySelector('[data-csrf]')?.setAttribute('data-csrf', token)
        for (const input of page.querySelectorAll('input[name="_token"]'))
            input.value = token
    }

    // The server gives the token to the person who opened this page, and to nobody else.
    const look = async () => {
        const element = notice()
        if (!element || element.hidden || element.dataset.state === 'again')
            return

        try {
            const response = await fetch(element.dataset.check, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                cache: 'no-store',
            })
            if (!response.ok) return

            const { state, token } = await response.json()
            if (token) useToken(token)
            show(state)
        } catch {
            // Offline: the message stays, and the next look asks again.
        }
    }

    const signedOut = (preventDefault) => {
        if (!show('out')) return false

        preventDefault()
        look()

        return true
    }

    const isSignIn = (url) => {
        const signIn = page.querySelector('[data-capell-signed-out]')?.dataset
            .signIn

        return (
            Boolean(signIn) &&
            new URL(url, signIn).pathname === new URL(signIn).pathname
        )
    }

    livewire.interceptRequest(({ request, onError, onRedirect, onSuccess }) => {
        const mark = personOfPage(page)
        if (mark && request.options?.headers)
            request.options.headers['X-Capell-Person'] = mark

        // Nothing is saved in the name of somebody else, as the message says. The request ends before it leaves, as
        // without a network, so that the form can be used again.
        const element = notice()
        if (element?.hidden === false && element.dataset.state === 'other') {
            request.controller.abort()
            look()
            return
        }

        onError(({ response, preventDefault }) => {
            if (response.status !== 401 && response.status !== 419) return
            // The page editor says it itself. Its words stay too, to be copied, instead of a question to load the
            // page again.
            if (isPageEditor()) preventDefault()
            else signedOut(preventDefault)
        })
        onRedirect(({ url, preventDefault }) => {
            // Livewire takes this for the end of the page, so its buttons would stay busy for good.
            if (!isSignIn(url)) return
            if (isPageEditor()) {
                preventDefault()
                page.defaultView?.dispatchEvent(new Event('capell-signed-out'))
                request.cancel()
            } else if (signedOut(preventDefault)) request.cancel()
        })
        onSuccess(() => {
            if (notice()?.hidden === false) show('')
        })
    })

    page.addEventListener('visibilitychange', look)
    page.defaultView?.addEventListener('focus', look)
}
