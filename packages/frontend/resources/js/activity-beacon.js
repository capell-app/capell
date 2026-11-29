// Capell's page-view and click counter. Inlined into public pages, with the endpoint replaced
// by the site's absolute activity URL and the counter flag by the site's first-party counter
// setting. Granted analytics counts. Undecided analytics counts only under the first-party
// counter, which stores no cookie or visitor identifier. A refusal, an opt-out signal, a
// missing consent runtime or a runtime that fails sends nothing.
//
// A click is sent as a name that says where it went or which control it was, never what the
// control said: link text and labels can hold personal data, so they are never read. No
// coordinates, selectors or identifiers are sent either.
;(() => {
    const firstPartyCounter = false
    const optedOut =
        navigator.doNotTrack === '1' || navigator.globalPrivacyControl === true
    // Read again before each send, so a refusal given after the page loaded stops the clicks.
    const counts = () => {
        if (optedOut) return false
        // A missing runtime or one that throws leaves consent unreadable, so nothing is sent.
        let decision
        try {
            decision = window.CapellPrivacy.allows('analytics')
        } catch {
            return false
        }
        return decision === true || (decision === null && firstPartyCounter)
    }
    if (!counts()) return

    const endpoint = '/_capell/activity'
    const send = (body) => {
        const payload = JSON.stringify(body)
        if (navigator.sendBeacon) {
            navigator.sendBeacon(
                endpoint,
                new Blob([payload], { type: 'application/json' }),
            )
            return
        }
        fetch(endpoint, {
            method: 'POST',
            body: payload,
            headers: { 'Content-Type': 'application/json' },
            credentials: 'omit',
            keepalive: true,
        }).catch(() => {})
    }

    send({ type: 'page_view', path: window.location.pathname })

    // Livewire's wire:navigate runs this script again on every page it swaps in. The page view
    // above is sent each time; the click listeners below are installed only once per document.
    const installed = Symbol.for('capell.activity.clicks')
    if (typeof document === 'undefined' || window[installed]) return
    window[installed] = true

    // The server keeps the same limit and the same name shapes.
    const maxClicks = 20
    const trackLabel = /^[A-Za-z0-9][A-Za-z0-9 ._:/-]{0,79}$/
    const sitePath = /^\/[A-Za-z0-9\-._~%!$&'()*+,;=:@/]{0,119}$/

    const linkName = (link) => {
        let url
        try {
            url = new URL(link.getAttribute('href'), window.location.href)
        } catch {
            return 'link'
        }
        if (url.protocol === 'mailto:') return 'mailto'
        if (url.protocol === 'tel:') return 'tel'
        if (url.protocol !== 'http:' && url.protocol !== 'https:') return 'link'
        if (url.origin === window.location.origin) {
            return sitePath.test(url.pathname) ? url.pathname : 'link'
        }
        return url.hostname === '' ? 'link' : `external:${url.hostname}`
    }

    // Only a click on a link, button or submit input counts. A site's own label, on the
    // control or around it, names the control in place of its destination.
    const clickName = (target) => {
        if (!target || typeof target.closest !== 'function') return null
        const control = target.closest(
            'a[href], button, input[type="submit"], input[type="button"]',
        )
        if (!control) return null
        const tracked = target.closest('[data-capell-track]')
        const label = tracked?.getAttribute('data-capell-track')?.trim()
        if (label && trackLabel.test(label)) return `track:${label}`
        return control.tagName === 'A' ? linkName(control) : 'button'
    }

    // Each click keeps the path it happened on, since navigation can change it before a flush.
    let clicks = []
    const flush = () => {
        if (clicks.length === 0) return
        const pending = clicks
        clicks = []
        if (!counts()) return
        const byPath = new Map()
        for (const { path, name } of pending) {
            byPath.set(path, [...(byPath.get(path) ?? []), name])
        }
        for (const [path, names] of byPath) send({ type: 'click', path, names })
    }

    document.addEventListener(
        'click',
        (event) => {
            const name = clickName(event.target)
            if (name === null) return
            clicks.push({ path: window.location.pathname, name })
            if (clicks.length >= maxClicks) flush()
        },
        { capture: true, passive: true },
    )
    document.addEventListener('livewire:navigating', flush)
    window.addEventListener('pagehide', flush)
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') flush()
    })
})()
