import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import vm from 'node:vm'

const source = readFileSync(
    new URL('../../resources/js/activity-beacon.js', import.meta.url),
    'utf8',
)

// The beacon is inlined into public pages exactly as written, with no transpiling, so it
// must parse and run on the oldest browser it supports: Safari and iOS Safari 14. Syntax a
// browser cannot parse throws a SyntaxError for the whole script, which then counts nothing
// and reports nothing. Each entry is newer than that baseline.
const newerThanBaseline = [
    ['(?<=', 'regex lookbehind (Safari 16.4)'],
    ['(?<!', 'negative regex lookbehind (Safari 16.4)'],
    ['static {', 'class static blocks (Safari 16.4)'],
    ['.at(', 'Array and String at() (Safari 15.4)'],
    ['.findLast', 'findLast() and findLastIndex() (Safari 15.4)'],
    ['Object.hasOwn(', 'Object.hasOwn() (Safari 15.4)'],
    ['structuredClone(', 'structuredClone() (Safari 15.4)'],
    // An optional call with a fallback, crypto.randomUUID?.() || ..., is safe and not matched.
    ['crypto.randomUUID(', 'crypto.randomUUID() (Safari 15.4)'],
    ['.toSorted(', 'Array toSorted() (Safari 16)'],
    ['.toReversed(', 'Array toReversed() (Safari 16)'],
]

test('the beacon uses no syntax or built-in newer than Safari 14', () => {
    for (const [needle, feature] of newerThanBaseline) {
        assert.ok(!source.includes(needle), `the beacon uses ${feature}`)
    }
})

// The server substitutes the site's first-party counter setting into this line.
const withCounter = (enabled) =>
    source.replace(
        'const firstPartyCounter = false',
        `const firstPartyCounter = ${enabled}`,
    )

function pageViews({ privacy, navigator = {}, counter = false } = {}) {
    const beacons = []
    const fetches = []
    const window = { location: { pathname: '/about' } }
    if (privacy !== undefined) window.CapellPrivacy = privacy

    vm.runInNewContext(withCounter(counter), {
        window,
        navigator: {
            ...navigator,
            sendBeacon: (url, body) => beacons.push({ url, body }),
        },
        Blob: class Blob {
            constructor(parts, options) {
                this.parts = parts
                this.type = options.type
            }
        },
        fetch: (url) => {
            fetches.push(url)
            return Promise.resolve()
        },
    })

    return [...beacons, ...fetches]
}

const decides = (decision) => ({ allows: () => decision })

test('sends a page view when analytics is granted', () => {
    const sent = pageViews({
        privacy: { allows: (name) => name === 'analytics' },
    })

    assert.equal(sent.length, 1)
    assert.equal(sent[0].url, '/_capell/activity')
    assert.deepEqual(JSON.parse(sent[0].body.parts[0]), {
        type: 'page_view',
        path: '/about',
    })
})

test('sends nothing for a refusal, with or without the counter', () => {
    assert.deepEqual(pageViews({ privacy: decides(false) }), [])
    assert.deepEqual(pageViews({ privacy: decides(false), counter: true }), [])
})

test('counts an undecided visitor only under the first-party counter', () => {
    assert.deepEqual(pageViews({ privacy: decides(null) }), [])
    assert.equal(pageViews({ privacy: decides(null), counter: true }).length, 1)
})

test('sends nothing under Global Privacy Control or Do Not Track, whatever the decision', () => {
    for (const navigator of [
        { globalPrivacyControl: true },
        { doNotTrack: '1' },
    ]) {
        assert.deepEqual(
            pageViews({ privacy: decides(null), counter: true, navigator }),
            [],
        )
        assert.deepEqual(
            pageViews({ privacy: decides(true), counter: true, navigator }),
            [],
        )
    }
})

test('sends nothing when it cannot read consent', () => {
    const throwing = {
        allows: () => {
            throw new Error('Consent store unavailable')
        },
    }

    assert.deepEqual(pageViews({ counter: true }), [])
    assert.deepEqual(pageViews({ privacy: {}, counter: true }), [])
    assert.deepEqual(pageViews({ privacy: throwing, counter: true }), [])
})

// A page with a fake document: clicks are dispatched to the beacon's capture listener, and
// pagehide flushes them. Elements answer closest() for the selectors the beacon asks about.
// navigate() runs the script again in the same window, as Livewire's wire:navigate does.
// referrer, search and navigationType describe how the document was reached.
function page({
    privacy = decides(true),
    counter = false,
    referrer = '',
    search = '',
    navigationType = 'navigate',
} = {}) {
    const sent = []
    const warnings = []
    const listeners = {}
    const listen = (name, handler) => {
        listeners[name] = [...(listeners[name] ?? []), handler]
    }
    const dispatch = (name, event) => {
        for (const handler of listeners[name] ?? []) handler(event)
    }
    const window = {
        CapellPrivacy: privacy,
        location: {
            pathname: '/about',
            href: `https://example.test/about${search}`,
            origin: 'https://example.test',
            hostname: 'example.test',
            search,
        },
        addEventListener: listen,
    }
    const document = {
        visibilityState: 'visible',
        addEventListener: listen,
        referrer,
    }
    const context = vm.createContext({
        window,
        document,
        URL,
        URLSearchParams,
        Symbol,
        performance: {
            getEntriesByType: (type) =>
                type === 'navigation' ? [{ type: navigationType }] : [],
        },
        console: { warn: (message) => warnings.push(message) },
        navigator: {
            sendBeacon: (url, body) => sent.push(JSON.parse(body.parts[0])),
        },
        Blob: class Blob {
            constructor(parts, options) {
                this.parts = parts
                this.type = options.type
            }
        },
    })
    const run = () => vm.runInContext(withCounter(counter), context)
    run()

    return {
        click: (target) => dispatch('click', { target }),
        hide: () => dispatch('pagehide'),
        navigate: (path) => {
            dispatch('livewire:navigating')
            window.location.pathname = path
            window.location.href = `https://example.test${path}`
            window.location.search = ''
            run()
        },
        setPrivacy: (next) => {
            window.CapellPrivacy = next
        },
        clicks: () => sent.filter((body) => body.type === 'click'),
        listens: (name) => (listeners[name] ?? []).length,
        sent,
        warnings,
    }
}

function element({
    tag = 'SPAN',
    href,
    track,
    text = 'Jane Smith',
    parent,
} = {}) {
    const self = {
        tagName: tag,
        textContent: text,
        getAttribute: (name) =>
            name === 'href'
                ? href
                : name === 'data-capell-track'
                  ? track
                  : null,
    }
    self.closest = (selector) => {
        if (selector === '[data-capell-track]') {
            return track !== undefined
                ? self
                : (parent?.closest(selector) ?? null)
        }
        const control =
            (tag === 'A' && href !== undefined) ||
            tag === 'BUTTON' ||
            tag === 'INPUT'
        return control ? self : (parent?.closest(selector) ?? null)
    }
    return self
}

test('a page that counts sends its page view once, before any click', () => {
    const view = page()

    assert.deepEqual(view.sent, [{ type: 'page_view', path: '/about' }])
    view.hide()
    assert.deepEqual(view.clicks(), [], 'an empty batch was sent')
})

test('a click is named by where it went or which control it was, never by its text', () => {
    const view = page()

    view.click(element({ tag: 'A', href: '/pricing?plan=pro#faq' }))
    view.click(
        element({ tag: 'A', href: 'https://Partner.Example.com/offer?ref=1' }),
    )
    view.click(element({ tag: 'A', href: 'mailto:jane.smith@example.com' }))
    view.click(element({ tag: 'A', href: 'tel:+441234567890' }))
    view.click(element({ tag: 'A', href: 'javascript:void(0)' }))
    // A host the server would refuse, such as an IPv6 literal, is an other link.
    view.click(element({ tag: 'A', href: 'http://[::1]/admin' }))
    view.click(element({ tag: 'BUTTON' }))
    // A child of a link counts as the link.
    view.click(element({ parent: element({ tag: 'A', href: '/contact' }) }))
    // A site's own label wins over the control it is on or inside.
    view.click(
        element({ tag: 'BUTTON', parent: element({ track: 'hero-signup' }) }),
    )
    view.hide()

    assert.deepEqual(view.clicks(), [
        {
            type: 'click',
            path: '/about',
            names: [
                '/pricing',
                'external:partner.example.com',
                'mailto',
                'tel',
                'link',
                'link',
                'button',
                '/contact',
                'track:hero-signup',
            ],
        },
    ])
    const body = JSON.stringify(view.sent)
    for (const leaked of [
        'Jane',
        'jane.smith',
        '441234567890',
        'plan=pro',
        'ref=1',
    ]) {
        assert.ok(!body.includes(leaked), `sent ${leaked}`)
    }
})

test('a click on nothing interactive is not counted', () => {
    const view = page()

    view.click(element())
    // A label on a wrapper names its controls, not every click on the text around them.
    view.click(element({ parent: element({ track: 'pricing' }) }))
    view.hide()

    assert.deepEqual(view.clicks(), [])
})

test('a label outside the slug format is not sent, and the author is told why', () => {
    const view = page()

    for (const track of [
        'Signed up: jane@example.com',
        'Hero Signup',
        'a'.repeat(65),
        // A label with no letter has the shape of a record ID.
        '42',
    ]) {
        view.click(element({ tag: 'BUTTON', track }))
    }
    view.click(element({ tag: 'BUTTON', track: 'Hero Signup' }))
    view.hide()

    assert.deepEqual(view.clicks(), [])
    assert.equal(view.warnings.length, 4, 'one warning per label')
    assert.match(view.warnings[1], /Hero Signup/)
    assert.match(view.warnings[1], /lowercase letters, digits and hyphens/)
    assert.match(view.warnings[3], /at least one letter/)
})

test('clicks are batched, and a full batch is sent without waiting for the page to hide', () => {
    const view = page()
    const button = element({ tag: 'BUTTON' })

    for (let i = 0; i < 21; i++) view.click(button)
    assert.equal(view.clicks().length, 1)
    assert.equal(view.clicks()[0].names.length, 20)

    view.hide()
    assert.deepEqual(
        view.clicks().map((body) => body.names.length),
        [20, 1],
    )
})

test('a refusal after the page loaded stops its clicks being sent', () => {
    const view = page()

    view.click(element({ tag: 'BUTTON' }))
    view.setPrivacy(decides(false))
    view.hide()

    assert.deepEqual(view.clicks(), [])
})

test('a page that may not count listens to no clicks', () => {
    for (const options of [
        { privacy: decides(false) },
        { privacy: decides(null) },
    ]) {
        const view = page(options)
        for (const name of [
            'click',
            'pagehide',
            'visibilitychange',
            'livewire:navigating',
        ]) {
            assert.equal(view.listens(name), 0, `listens to ${name}`)
        }
        view.click(element({ tag: 'BUTTON' }))
        view.hide()
        assert.deepEqual(view.sent, [])
    }

    const counted = page({ privacy: decides(null), counter: true })
    counted.click(element({ tag: 'BUTTON' }))
    counted.hide()
    assert.equal(counted.clicks().length, 1)
})

test('a Livewire navigation counts each click once, on the page it happened on', () => {
    const view = page()

    view.click(element({ tag: 'A', href: '/pricing' }))
    view.navigate('/pricing')
    view.click(element({ tag: 'BUTTON' }))
    view.hide()

    assert.equal(view.listens('click'), 1)
    assert.deepEqual(
        view.sent.map((body) => [body.type, body.path, body.names]),
        [
            ['page_view', '/about', undefined],
            ['click', '/about', ['/pricing']],
            ['page_view', '/pricing', undefined],
            ['click', '/pricing', ['button']],
        ],
    )
})

test('the first page view says where the visit came from, as a hostname and utm values only', () => {
    const view = page({
        referrer: 'https://News.Example.com/story/jane-smith?id=12345#comments',
        search: '?utm_source=Newsletter&utm_medium=email&utm_campaign=autumn+sale&id=7',
    })

    assert.deepEqual(view.sent, [
        {
            type: 'page_view',
            path: '/about',
            source: {
                referrer: 'news.example.com',
                utm_source: 'Newsletter',
                utm_medium: 'email',
                utm_campaign: 'autumn sale',
            },
        },
    ])
    const body = JSON.stringify(view.sent)
    for (const leaked of ['story', 'jane-smith', '12345', 'comments', 'id=7']) {
        assert.ok(!body.includes(leaked), `sent ${leaked}`)
    }
})

test('a visit from this site, with no referrer or with a non-web referrer sends no source', () => {
    for (const referrer of [
        '',
        'https://example.test/pricing',
        'android-app://com.example.reader/',
        'http://[::1]/admin',
    ]) {
        assert.deepEqual(page({ referrer }).sent, [
            { type: 'page_view', path: '/about' },
        ])
    }
})

test('a referrer that names a machine rather than a site is not sent', () => {
    for (const referrer of [
        'http://192.168.1.20/admin',
        'https://203.0.113.7/',
        'http://janes-macbook:8080/',
        'http://localhost:3000/',
        'http://10.0.0.5.nip.io/',
        'https://192-168-1-20.sslip.io/',
    ]) {
        assert.deepEqual(
            page({ referrer }).sent,
            [{ type: 'page_view', path: '/about' }],
            referrer,
        )
    }
})

test('a referrer under a common private or reserved suffix is not sent', () => {
    for (const suffix of [
        'local',
        'localhost',
        'lan',
        'home',
        'corp',
        'internal',
        'localdomain',
        'intranet',
        'test',
        'example',
        'invalid',
        'onion',
        'arpa',
    ]) {
        const referrer = `http://nas.${suffix}/`
        assert.deepEqual(
            page({ referrer }).sent,
            [{ type: 'page_view', path: '/about' }],
            referrer,
        )
    }
    // A public name that only contains one of those words is still sent.
    assert.deepEqual(
        page({ referrer: 'https://the.local.news/' }).sent[0].source,
        { referrer: 'the.local.news' },
    )
})

test('a public name with dates or longer digit runs is still sent', () => {
    for (const host of ['2026-11-29.example.com', 'web-1234-5-6-7.example.com']) {
        assert.deepEqual(
            page({ referrer: `https://${host}/` }).sent[0].source,
            { referrer: host },
        )
    }
})

test('a referrer with a trailing dot is sent without it', () => {
    assert.deepEqual(
        page({ referrer: 'https://news.example.com./story' }).sent[0].source,
        { referrer: 'news.example.com' },
    )
    assert.deepEqual(page({ referrer: 'https://example.test./pricing' }).sent, [
        { type: 'page_view', path: '/about' },
    ])
})

test('a utm value too long to be stored is not sent', () => {
    const view = page({
        search: `?utm_source=${'a'.repeat(61)}&utm_medium=social`,
    })

    assert.deepEqual(view.sent[0].source, { utm_medium: 'social' })
})

test('a reload or a step back or forward is the same visit, so it sends no source', () => {
    for (const navigationType of ['reload', 'back_forward']) {
        const view = page({
            navigationType,
            referrer: 'https://news.example.com/',
            search: '?utm_source=newsletter',
        })

        assert.deepEqual(view.sent, [{ type: 'page_view', path: '/about' }])
    }
})

test("only a document's first page view carries its source, across Livewire navigations", () => {
    const view = page({
        referrer: 'https://news.example.com/',
        search: '?utm_source=newsletter',
    })

    view.navigate('/pricing')

    assert.deepEqual(
        view.sent.map((body) => [body.path, body.source]),
        [
            [
                '/about',
                { referrer: 'news.example.com', utm_source: 'newsletter' },
            ],
            ['/pricing', undefined],
        ],
    )
})

test('a browser that cannot say where the visit came from still sends its page view', () => {
    assert.deepEqual(pageViews({ privacy: decides(true) }).length, 1)
})
