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

    // ActivityHostName::PATTERN, which the server applies to every host it stores.
    const hostLabel = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?'
    const hostName = new RegExp(
        `^(?=[a-z0-9.-]{1,253}$)${hostLabel}(?:\\.${hostLabel})*$`,
    )

    // A light pre-filter, so common names of a machine or a private network never leave the
    // browser: a name with no dot, an IP address or a wildcard-DNS name carrying one
    // (10.0.0.5.nip.io), and a name under a common private or reserved suffix. The server's
    // ActivitySource::referrerKey is the authority: it keeps only names under top-level
    // domains delegated in the DNS root zone.
    // No lookbehind: the beacon must parse on Safari 14 (see the beacon's baseline test).
    const mayBePublicHost = (host) =>
        hostName.test(host) &&
        host.includes('.') &&
        !/(?:^|[^0-9])[0-9]{1,3}(?:[.-][0-9]{1,3}){3}(?![0-9])/.test(host) &&
        !/\.(?:local|localhost|lan|home|corp|internal|localdomain|intranet|test|example|invalid|onion|arpa)$/.test(
            host,
        )

    // Where the visit arrived from: another site's hostname, never the referring path or query,
    // and the landing address's utm values. A reload or a step back or forward is the same
    // visit, so it sends none. The server decides what is stored.
    const arrivalSource = () => {
        let navigation
        try {
            navigation = performance.getEntriesByType('navigation')[0]
        } catch {
            navigation = undefined
        }
        if (
            navigation?.type === 'reload' ||
            navigation?.type === 'back_forward'
        ) {
            return null
        }
        const source = {}
        let referrer
        try {
            referrer = new URL(document.referrer)
        } catch {
            referrer = null
        }
        // A fully qualified name's trailing dot names the same site.
        const referrerHost = referrer?.hostname.replace(/\.$/, '')
        if (
            referrer &&
            (referrer.protocol === 'http:' || referrer.protocol === 'https:') &&
            referrerHost !== window.location.hostname.replace(/\.$/, '') &&
            mayBePublicHost(referrerHost)
        ) {
            source.referrer = referrerHost
        }
        const query = new URLSearchParams(window.location.search)
        for (const key of ['utm_source', 'utm_medium', 'utm_campaign']) {
            const value = query.get(key)?.trim()
            if (value && value.length <= 60) source[key] = value
        }
        return Object.keys(source).length > 0 ? source : null
    }

    // Livewire's page-to-page navigation runs this script again on every page it swaps in. A page view
    // is sent each time, but only a document's first one carries where the visit came from.
    const view = { type: 'page_view', path: window.location.pathname }
    const sourced = Symbol.for('capell.activity.sourced')
    if (!window[sourced]) {
        window[sourced] = true
        // Where the visit came from is extra: a browser that cannot say still sends its view.
        let source = null
        try {
            source = arrivalSource()
        } catch {
            source = null
        }
        if (source) view.source = source
    }
    send(view)

    // The click listeners below are installed only once per document.
    const installed = Symbol.for('capell.activity.clicks')
    if (typeof document === 'undefined' || window[installed]) return
    window[installed] = true

    // The server keeps the same limit and the same name shapes.
    const maxClicks = 20
    // ActivityClickSubject::TRACK_LABEL_PATTERN: a label with no letter has the shape of a record ID.
    const trackLabel =
        /^(?=[a-z0-9-]*[a-z])[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?$/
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
        return hostName.test(url.hostname) ? `external:${url.hostname}` : 'link'
    }

    // A label the server would refuse is not sent, and the author is told once in the console.
    const warned = new Set()
    const refuseLabel = (label) => {
        if (warned.has(label) || typeof console === 'undefined') return
        warned.add(label)
        console.warn(
            `Capell click counting ignored data-capell-track="${label}": use lowercase letters, digits and hyphens, with at least one letter, starting and ending with a letter or digit, up to 64 characters.`,
        )
    }

    // Only a click on a link, button or submit input counts. A site's own label, on the
    // control or around it, names the control in place of its destination; a label outside
    // the slug format means the click is not sent.
    const clickName = (target) => {
        if (!target || typeof target.closest !== 'function') return null
        const control = target.closest(
            'a[href], button, input[type="submit"], input[type="button"]',
        )
        if (!control) return null
        const tracked = target.closest('[data-capell-track]')
        const label = tracked?.getAttribute('data-capell-track')?.trim()
        if (label) {
            if (trackLabel.test(label)) return `track:${label}`
            refuseLabel(label)
            return null
        }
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
