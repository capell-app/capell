import assert from 'node:assert/strict'
import test from 'node:test'
import vm from 'node:vm'
import { readFile } from 'node:fs/promises'

const view = await readFile(
    new URL('../../resources/views/components/language-suggestion-banner.blade.php', import.meta.url),
    'utf8',
)
// The script holds no Blade, so the browser gets it as it is written here.
const script = view.match(/<script>([\s\S]*?)<\/script>/)?.[1]

assert.ok(script, 'the banner has no script')

class Element {
    constructor(attributes = {}, children = [], tag = 'div') {
        this.attributes = attributes
        this.children = children
        this.tag = tag
        this.hidden = true
    }

    getAttribute(name) {
        return this.attributes[name] ?? null
    }

    setAttribute(name, value) {
        this.attributes[name] = String(value)
    }

    addEventListener() {}

    querySelectorAll(selector) {
        const [, name, value] = selector.match(/^\[([a-z-]+)(?:="([^"]*)")?\]$/) ?? []
        const matches = (element) =>
            name === undefined
                ? element.tag === selector
                : element.getAttribute(name) !== null &&
                  (value === undefined || element.getAttribute(name) === value)

        return this.children.flatMap((child) => [
            ...(matches(child) ? [child] : []),
            ...child.querySelectorAll(selector),
        ])
    }

    querySelector(selector) {
        return this.querySelectorAll(selector)[0] ?? null
    }
}

// A visitor whom the site sent from the English page to the French one. The cookie names the page they came from.
function wayBackOffered(origin) {
    const link = new Element({ href: '#', hreflang: 'en' }, [], 'a')
    const banner = new Element(
        {
            'data-capell-language-banner': 'redirect',
            'data-capell-page-language': 'fr',
            'data-capell-cookie': 'language',
            'data-capell-origin-cookie': 'origin',
        },
        [
            new Element({ 'data-capell-language-variant': 'fr' }, [
                new Element({ 'data-capell-language-reverted': 'en' }, [link]),
            ]),
        ],
    )
    const location = new URL('https://example.com/fr/page')

    vm.runInNewContext(script, {
        URL,
        location,
        window: { location, localStorage: { getItem: () => null, setItem() {} } },
        navigator: { languages: ['fr'] },
        document: {
            cookie: `origin=${encodeURIComponent(`en ${origin}`)}`,
            getElementById: (id) => (id === 'capell-language-banner' ? banner : null),
            querySelectorAll: () => [],
        },
    })

    return banner.hidden ? null : link.getAttribute('href')
}

test('offers the way back to a page of the same site', () => {
    assert.equal(wayBackOffered('/en/page'), 'https://example.com/en/page')
    assert.equal(wayBackOffered('https://example.com/en'), 'https://example.com/en')
})

test('offers no way back to a script, data, foreign-host, scheme-relative or other-scheme url', () => {
    for (const value of [
        'javascript:alert(1)',
        ' JaVaScRiPt:alert(1)',
        'data:text/html,x',
        'https://evil.example/',
        '//evil.example/',
        'http://example.com/en',
        'https://example.com.evil.example/',
        'https://[invalid',
    ]) {
        assert.equal(wayBackOffered(value), null, value)
    }
})
