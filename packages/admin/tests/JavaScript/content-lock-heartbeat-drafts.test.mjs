import assert from 'node:assert/strict'
import test from 'node:test'
import heartbeatSource from '../../resources/js/components/content-lock-heartbeat.js'
import { printOfWords } from '../../resources/js/filament/words.js'

const PAGE_KEY = 'capell:page-editor:7:12:en'
const OTHER_PAGE_KEY = 'capell:page-editor:7:99:en'
const OTHER_USER_KEY = 'capell:page-editor:8:12:en'
const UNRELATED_KEY = 'capell-ui:sidebar'

function draft(value) {
    return JSON.stringify({
        version: 1,
        data: { title: value },
        savedAt: Date.now(),
        revision: value,
    })
}

class MemoryStorage {
    map = new Map()
    get length() {
        return this.map.size
    }
    key(index) {
        return Array.from(this.map.keys())[index] ?? null
    }
    getItem(key) {
        return this.map.has(key) ? this.map.get(key) : null
    }
    setItem(key, value) {
        this.map.set(key, String(value))
    }
    removeItem(key) {
        this.map.delete(key)
    }
    keys() {
        return Array.from(this.map.keys()).sort()
    }
}

// Runs the component against a stubbed browser. `respond` decides what the
// heartbeat endpoint answers; it may throw to simulate a network failure.
async function mount(
    heartbeatFactory,
    respond = () => ({ ok: true, status: 200 }),
    { secureContext = true, config = {} } = {},
) {
    const storage = new MemoryStorage()
    storage.setItem(PAGE_KEY, draft('current'))
    storage.setItem(`${PAGE_KEY}:page-editor:ctx-1`, draft('session'))
    storage.setItem(`${PAGE_KEY}:emergency:abc`, draft('emergency'))
    storage.setItem(OTHER_PAGE_KEY, draft('other page'))
    storage.setItem(OTHER_USER_KEY, draft('other user'))
    storage.setItem(UNRELATED_KEY, 'collapsed')

    const logoutListeners = {}
    const logoutForm = {
        action: 'https://admin.test/logout',
        addEventListener: (name, cb) => (logoutListeners[name] = cb),
        removeEventListener() {},
        requestSubmit() {},
    }
    const previous = {
        window: globalThis.window,
        document: globalThis.document,
        navigator: globalThis.navigator,
    }
    globalThis.window = {
        localStorage: storage,
        // A plain HTTP admin (not HTTPS or localhost) has neither API.
        crypto: secureContext ? { randomUUID: () => 'uuid' } : {},
        navigator: secureContext
            ? { locks: { request: async (_n, cb) => cb() } }
            : {},
        fetch: async () => respond(),
        setInterval: () => 1,
        clearInterval() {},
        setTimeout: () => 1,
        clearTimeout() {},
        addEventListener() {},
        confirm: () => true,
    }
    Object.defineProperty(globalThis, 'navigator', {
        value: { sendBeacon: () => true },
        configurable: true,
        writable: true,
    })
    globalThis.document = {
        querySelector: () => null,
        forms: [logoutForm],
    }

    const component = Object.assign(
        heartbeatFactory({
            heartbeatUrl: 'https://admin.test/heartbeat',
            releaseUrl: 'https://admin.test/release',
            logoutUrl: 'https://admin.test/logout',
            storageKey: PAGE_KEY,
            localDraftSession: 'page-editor:ctx-1',
            ...config,
        }),
        {
            $nextTick: (cb) => cb(),
            $wire: { data: { title: 'unsaved edit' } },
        },
    )
    component.init()
    // Let the heartbeat promise chain settle.
    await new Promise((resolve) => setTimeout(resolve, 0))
    await new Promise((resolve) => setTimeout(resolve, 0))

    return {
        component,
        storage,
        logoutListeners,
        restore() {
            globalThis.window = previous.window
            globalThis.document = previous.document
            if (previous.navigator === undefined) delete globalThis.navigator
            else
                Object.defineProperty(globalThis, 'navigator', {
                    value: previous.navigator,
                    configurable: true,
                    writable: true,
                })
        },
    }
}

const SURVIVORS = [OTHER_USER_KEY, UNRELATED_KEY].sort()
const ALL_KEYS = [
    PAGE_KEY,
    `${PAGE_KEY}:page-editor:ctx-1`,
    `${PAGE_KEY}:emergency:abc`,
    OTHER_PAGE_KEY,
    OTHER_USER_KEY,
    UNRELATED_KEY,
].sort()

const sources = [['source', heartbeatSource]]
try {
    const published =
        await import('../../publishes/build/js/components/content-lock-heartbeat.js')
    sources.push(['published', published.default])
} catch {
    // The published bundle is checked separately.
}

for (const [label, factory] of sources) {
    test(`${label}: logging out removes every page editor draft kept for the user`, async () => {
        const m = await mount(factory)
        try {
            let submitted = false
            m.component.logoutForm.requestSubmit = () => (submitted = true)
            m.logoutListeners.submit({ preventDefault() {} })
            await new Promise((resolve) => setTimeout(resolve, 0))
            assert.deepEqual(m.storage.keys(), SURVIVORS)
            assert.equal(submitted, true)
            // The logout itself must not write a fresh emergency copy.
            m.component.saveEmergencyDraft()
            await m.component.persistLocalDraft()
            assert.deepEqual(m.storage.keys(), SURVIVORS)
        } finally {
            m.restore()
        }
    })

    for (const status of [401, 419]) {
        test(`${label}: a ${status} heartbeat removes every page editor draft kept for the user`, async () => {
            const m = await mount(factory, () => ({ ok: false, status }))
            try {
                assert.deepEqual(m.storage.keys(), SURVIVORS)
            } finally {
                m.restore()
            }
        })
    }

    test(`${label}: a 403 heartbeat removes only the drafts for this page`, async () => {
        const m = await mount(factory, () => ({ ok: false, status: 403 }))
        try {
            assert.deepEqual(
                m.storage.keys(),
                [OTHER_PAGE_KEY, OTHER_USER_KEY, UNRELATED_KEY].sort(),
            )
        } finally {
            m.restore()
        }
    })

    for (const [name, respond] of [
        ['a 500', () => ({ ok: false, status: 500 })],
        ['a 503', () => ({ ok: false, status: 503 })],
        ['a 409 lock conflict', () => ({ ok: false, status: 409 })],
        [
            'a network failure',
            () => {
                throw new TypeError('Failed to fetch')
            },
        ],
    ]) {
        test(`${label}: ${name} keeps every draft`, async () => {
            const m = await mount(factory, respond)
            try {
                assert.deepEqual(m.storage.keys(), ALL_KEYS)
            } finally {
                m.restore()
            }
        })
    }

    test(`${label}: a 409 names the editor who now holds the lock`, async () => {
        const config = {
            contentLockReadOnlyMessage: 'Another editor is editing this page.',
            contentLockHeldByMessage: ':name is editing this page.',
        }
        const named = await mount(
            factory,
            () => ({
                ok: false,
                status: 409,
                json: async () => ({ holder: 'Sam Jones' }),
            }),
            { config },
        )
        const unnamed = await mount(
            factory,
            () => ({ ok: false, status: 409 }),
            { config },
        )
        try {
            assert.equal(named.component.conflict, true)
            assert.equal(
                named.component.contentLockReadOnlyMessage,
                'Sam Jones is editing this page.',
            )
            assert.equal(unnamed.component.conflict, true)
            assert.equal(
                unnamed.component.contentLockReadOnlyMessage,
                'Another editor is editing this page.',
            )
        } finally {
            named.restore()
            unnamed.restore()
        }
    })

    test(`${label}: a rejected save with 419 clears the drafts and one with 500 keeps them`, async () => {
        for (const [status, expected] of [
            [419, SURVIVORS],
            [500, ALL_KEYS],
        ]) {
            const m = await mount(factory)
            try {
                let failCallback
                m.component.$wire.$hook = (_name, handler) =>
                    handler({
                        commit: { calls: [{ method: 'save' }] },
                        succeed() {},
                        fail: (cb) => (failCallback = cb),
                    })
                m.component.init()
                failCallback({ status })
                assert.deepEqual(m.storage.keys(), expected)
            } finally {
                m.restore()
            }
        }
    })
}

for (const [label, factory] of sources) {
    test(`${label}: an admin served over plain HTTP still keeps the unsaved edit in the browser`, async () => {
        const m = await mount(factory, undefined, { secureContext: false })
        try {
            const key = `${PAGE_KEY}:page-editor:ctx-1`
            m.storage.removeItem(key)
            m.component.$wire.data = { title: 'typed after opening' }
            await m.component.persistLocalDraft()
            assert.equal(
                JSON.parse(m.storage.getItem(key)).data.title,
                'typed after opening',
            )
            const before = m.storage
                .keys()
                .filter((k) => k.includes(':emergency:')).length
            m.component.saveEmergencyDraft()
            const after = m.storage
                .keys()
                .filter((k) => k.includes(':emergency:')).length
            assert.equal(after, before + 1)
            assert.equal(m.component.localDraftUnavailable, false)
        } finally {
            m.restore()
        }
    })
}

// The form as the text editors and a later save leave it: the same words, written down differently.
const STORED = {
    name: 'Harbour',
    updated_at: '2026-01-02T10:00:00Z',
    meta: { layout: 'wide', image: [] },
    gallery: {
        '0b6f6a52-4f0e-4a53-9d0f-3f1f5f3c1a01': 'harbour.jpg',
        'f3c1a010-4f0e-4a53-9d0f-0b6f6a523f1f': 'boat.jpg',
    },
    translations: {
        'record-1': {
            title: 'Harbour',
            updated_at: '2026-01-02T10:00:00Z',
            content: {
                one: { type: 'text', data: { size: 'l', text: 'First' } },
                two: { type: 'text', data: { size: 's', text: 'Second' } },
            },
        },
    },
}
const sameWords = () => {
    const copy = structuredClone(STORED)
    copy.updated_at = copy.translations['record-1'].updated_at =
        '2026-01-02T09:00:00Z'
    copy.meta = { image: [], layout: 'wide', hero: null }
    copy.activeTab = 'seo'
    copy.translations['record-1'].content.one.data = {
        text: 'First',
        size: 'l',
        link: null,
    }
    return copy
}
const otherWords = {
    'another word': (copy) => (copy.name = 'Harbours'),
    'an emptied field': (copy) => (copy.translations['record-1'].title = ''),
    'a picture taken away': (copy) => delete copy.meta.layout,
    'blocks that changed places': (copy) => {
        const { one, two } = copy.translations['record-1'].content
        copy.translations['record-1'].content = { two, one }
    },
    'pictures that changed places': (copy) =>
        (copy.gallery = Object.fromEntries(
            Object.entries(copy.gallery).reverse(),
        )),
    'a date a person set': (copy) =>
        (copy.meta.updated_at = '2026-01-02T09:00:00Z'),
}
const reopenedWith = async (factory, data) => {
    const m = await mount(factory)
    for (const key of m.storage.keys())
        if (key.startsWith(PAGE_KEY)) m.storage.removeItem(key)
    const key = `${PAGE_KEY}:emergency:left`
    m.storage.setItem(
        key,
        JSON.stringify({ version: 1, data, savedAt: Date.now() }),
    )
    m.component.$wire.data = structuredClone(STORED)
    m.component.init()
    await new Promise((resolve) => setTimeout(resolve, 0))
    return { ...m, key }
}

for (const [label, factory] of sources) {
    test(`${label}: a copy that holds what the page holds is not offered, and goes`, async () => {
        const m = await reopenedWith(factory, sameWords())
        try {
            assert.equal(m.component.localDraftAvailable, false)
            assert.equal(m.storage.getItem(m.key), null)
        } finally {
            m.restore()
        }
    })

    test(`${label}: leaving a page whose text editors only filled in empty settings leaves no copy`, async () => {
        const m = await reopenedWith(factory, sameWords())
        try {
            m.component.$wire.data = sameWords()
            m.component.release()
            await new Promise((resolve) => setTimeout(resolve, 0))
            assert.deepEqual(
                m.storage.keys().filter((key) => key.startsWith(PAGE_KEY)),
                [],
            )
        } finally {
            m.restore()
        }
    })

    for (const [name, change] of Object.entries(otherWords)) {
        test(`${label}: a copy with ${name} is offered and stays`, async () => {
            const copy = sameWords()
            change(copy)
            const m = await reopenedWith(factory, copy)
            try {
                assert.equal(m.component.localDraftAvailable, true)
                assert.deepEqual(m.component.localDraft, copy)
                assert.notEqual(m.storage.getItem(m.key), null)
            } finally {
                m.restore()
            }
        })
    }
}

test('words the server offers are not offered a second time from the browser', async () => {
    const stored = async (config) => {
        const { storage } = await mount(heartbeatSource, undefined, { config })
        return storage.keys().filter((key) => key.includes(':emergency:'))
    }

    // A second later than the words themselves, which are written while this runs.
    assert.equal(
        (await stored({ keptOnServerAt: Date.now() + 1000 })).length,
        0,
    )
    // The last words never reached the server, so the browser still offers them.
    assert.ok((await stored({ keptOnServerAt: Date.now() - 60000 })).length > 0)
    assert.ok((await stored({})).length > 0)
})

const comeBack = (copies, config = {}) => {
    const keptOnServerAt = Date.now() - 60000
    const storage = new MemoryStorage()
    copies.forEach(({ after, ...copy }, index) =>
        storage.setItem(
            `${PAGE_KEY}:emergency:${index}`,
            JSON.stringify({
                version: 1,
                data: { title: 'the last words' },
                savedAt: keptOnServerAt + after,
                revision: String(index),
                ...copy,
            }),
        ),
    )
    const before = globalThis.window
    const classes = new Set()
    const classList = {
        toggle: (name, isOn) =>
            isOn ? classes.add(name) : classes.delete(name),
    }
    const document = { documentElement: { classList } }
    globalThis.window = { localStorage: storage, document }
    const component = heartbeatSource({
        storageKey: PAGE_KEY,
        offersOwnCopy: true,
        keptOnServerAt,
        ...config,
    })
    component.$wire = { data: { title: 'stored' } }
    const asked = component.readStoredLocalDraft()
    globalThis.window = before

    return {
        asked: asked?.title ?? null,
        left: storage.keys().length,
        first: [...classes].join(' ') || null,
    }
}

test('words typed just after the server kept the form stay in the browser', () => {
    // The server said it has these words, or got them after this copy was made.
    assert.equal(comeBack([{ after: 1500, autosaved: true }]).left, 0)
    assert.equal(comeBack([{ after: -500, autosaved: false }]).left, 0)
    // It never said so for these, and they are asked about before its own earlier ones.
    assert.deepEqual(comeBack([{ after: 1500, autosaved: false }]), {
        asked: 'the last words',
        left: 1,
        first: 'capell-browser-asks-first',
    })
})

test('words that reached the server as the tab closed are not asked about twice', () => {
    const keptOnServerPrint = printOfWords({ title: 'the last words' })

    assert.equal(comeBack([{ after: 900 }], { keptOnServerPrint }).left, 0)
    assert.equal(
        comeBack([{ after: 900, data: { title: 'and one more' } }], {
            keptOnServerPrint,
        }).asked,
        'and one more',
    )
})

test('only the last words of a tab are asked about', () => {
    const words = (title, after, tab) => ({ data: { title }, after, tab })

    assert.deepEqual(
        comeBack([words('first', 900, 'a'), words('last', 1900, 'a')]),
        { asked: 'last', left: 1, first: 'capell-browser-asks-first' },
    )
    // Two tabs hold different work, so neither is dropped for the other.
    assert.deepEqual(
        comeBack([words('one', 900, 'a'), words('other', 1900, 'b')]),
        { asked: 'other', left: 2, first: 'capell-browser-asks-first' },
    )
})

test('a copy of another tab is no older copy of what the server has', () => {
    const copy = { after: -3000, tab: 'b' }

    assert.deepEqual(comeBack([copy], { keptOnServerTab: 'a' }), {
        asked: 'the last words',
        left: 1,
        first: 'capell-server-asks-first',
    })
    assert.equal(comeBack([copy], { keptOnServerTab: 'b' }).left, 0)
})
