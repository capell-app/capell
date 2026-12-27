import assert from 'node:assert/strict'
import test from 'node:test'
import heartbeatSource from '../../resources/js/components/content-lock-heartbeat.js'
import published from '../../publishes/build/js/components/content-lock-heartbeat.js'

const KEY = 'capell:page-editor:7:12:en'
const OWN_KEY = `${KEY}:page-editor`
const settle = () => new Promise((resolve) => setTimeout(resolve, 0))

const copy = (title, more = {}) =>
    JSON.stringify({
        version: 1,
        data: { title },
        savedAt: Date.now() - 1000,
        revision: title,
        pageVersion: 3,
        ...more,
    })

/** The page editor's component on a stand-in page, with a real-enough browser storage. */
async function open(
    t,
    factory,
    { stored = {}, form = null, clipboard, otherVersion } = {},
) {
    const map = new Map(Object.entries(stored))
    const previous = Object.getOwnPropertyDescriptors(globalThis)
    let status = 200
    let commit
    const dispatched = []
    globalThis.window = {
        localStorage: {
            get length() {
                return map.size
            },
            key: (index) => [...map.keys()][index] ?? null,
            getItem: (key) => map.get(key) ?? null,
            setItem: (key, value) => map.set(key, String(value)),
            removeItem: (key) => map.delete(key),
        },
        navigator: { clipboard },
        fetch: async () => ({ ok: status === 200, status }),
        setInterval: () => 1,
        clearInterval() {},
        setTimeout: () => 1,
        clearTimeout() {},
        addEventListener() {},
        confirm: () => true,
    }
    globalThis.document = { querySelector: () => form, forms: [] }
    t.after(() => {
        for (const name of ['window', 'document'])
            if (previous[name])
                Object.defineProperty(globalThis, name, previous[name])
            else delete globalThis[name]
    })
    const $wire = {
        data: { title: 'Page' },
        pageVersionOpen: 3,
        otherVersionOpen: otherVersion,
        autosavedAt: null,
        notSavedBecauseOf: null,
        autosaves: 0,
        autosave() {
            this.autosaves++
        },
        $set() {
            assert.fail('blocks still on screen would write into the copy')
        },
        takesBrowserCopy: true,
        async restoreBrowserCopy(data) {
            if (this.takesBrowserCopy) this.data = data
            return this.takesBrowserCopy
        },
        $hook: (name, callback) => (commit = callback),
    }
    const component = Object.assign(
        factory({
            heartbeatUrl: '/heartbeat',
            storageKey: KEY,
            localDraftSession: 'page-editor',
            offersOwnCopy: true,
            localDraftAvailableMessage: 'Unsaved changes',
            localDraftOlderMessage: 'Unsaved changes, page saved since',
            localDraftOwnOlderMessage: 'Unsaved changes, saved by you since',
            notSavedMessage: 'Not saved: :name is editing now',
            newerSaveMessage: 'Not saved: :name saved',
            newerOwnSaveMessage: 'Not saved: you saved at :time',
            textCopiedMessage: 'Copied',
            copyTextFailedMessage: 'Copy it here',
        }),
        {
            $wire,
            $nextTick: (callback) => callback(),
            $dispatch: (name) => dispatched.push(name),
        },
    )
    component.init()
    await settle()

    return {
        component,
        $wire,
        map,
        dispatched,
        async check(answer) {
            status = answer
            component.heartbeat()
            await settle()
        },
        /** The editor asks the server to save what the form holds now. */
        save: () =>
            commit({ commit: { calls: [{ method: 'save' }] }, succeed() {} }),
        /** The server answers, and says whether it keeps its own form as it stands. */
        async answered({ data, isFormKept }) {
            let done
            commit({
                commit: { calls: [{ method: 'schedule' }] },
                succeed: (callback) => (done = callback),
            })
            $wire.data = data
            $wire.isFormKept = isFormKept
            $wire.__instance = { canonical: { data } }
            // An undone save forgets when words were last kept.
            $wire.autosavedAt = null
            done()
            await settle()
            await component.persistLocalDraft()
        },
        /** The server answers an autosave of what the form holds now. */
        async autosaved() {
            let done
            commit({
                commit: { calls: [{ method: 'autosave' }] },
                succeed: (callback) => (done = callback),
            })
            $wire.autosavedAt = `saved ${Math.random()}`
            done()
            await settle()
        },
    }
}

for (const [label, factory] of [
    ['source', heartbeatSource],
    ['published', published],
]) {
    test(`${label}: a copy counts as held by the server only when the server keeps that form`, async (t) => {
        const page = await open(t, factory, {})
        page.$wire.autosavedAt = 'earlier'
        const own = () =>
            [...page.map.values()]
                .map((raw) => JSON.parse(raw))
                .find((kept) => kept.data?.title === 'Typed')

        await page.answered({ data: { title: 'Typed' }, isFormKept: false })
        assert.equal(own().autosaved, false)

        await page.answered({ data: { title: 'Typed' }, isFormKept: true })
        assert.equal(own().autosaved, true)
    })

    test(`${label}: a copy the server could not put back stays in the browser`, async (t) => {
        const page = await open(t, factory, {
            stored: {
                [OWN_KEY]: copy('Typed, then closed', { autosaved: false }),
            },
        })
        const stored = page.map.get(OWN_KEY)
        page.$wire.takesBrowserCopy = false
        await page.component.restoreLocalDraft()
        await settle()
        await page.autosaved()

        assert.equal(page.map.get(OWN_KEY), stored)
        assert.equal(page.component.localDraftAvailable, true)

        page.$wire.takesBrowserCopy = true
        await page.component.restoreLocalDraft()
        await settle()
        assert.deepEqual(page.$wire.data, { title: 'Typed, then closed' })
    })

    test(`${label}: a copy that would replace a colleague's words asks first, also in a form nobody touched`, async (t) => {
        const page = await open(t, factory, {
            stored: {
                [OWN_KEY]: copy('Typed, then closed', { autosaved: false }),
            },
        })
        const asked = []
        let answer = false
        globalThis.window.confirm = (question) => {
            asked.push(question)
            return answer
        }
        page.component.localDraftRestoreConfirm = 'This has words of Ed'
        page.component.localDraftRestoreAlwaysAsks = true
        const before = page.$wire.data
        await page.component.restoreLocalDraft()
        assert.deepEqual(asked, ['This has words of Ed'])
        assert.deepEqual(page.$wire.data, before)

        answer = true
        await page.component.restoreLocalDraft()
        assert.deepEqual(page.$wire.data, { title: 'Typed, then closed' })
    })

    test(`${label}: words the server never got are offered when the page is opened again`, async (t) => {
        const page = await open(t, factory, {
            stored: {
                [OWN_KEY]: copy('Typed, then closed', { autosaved: false }),
            },
        })
        assert.equal(page.component.localDraftAvailable, true)
        assert.deepEqual(page.component.localDraft, {
            title: 'Typed, then closed',
        })
        assert.equal(
            page.component.localDraftAvailableMessage,
            'Unsaved changes',
        )

        // Typing in the reopened page must not overwrite them before they are answered.
        page.$wire.data = { title: 'Typed now' }
        await page.component.persistLocalDraft()
        assert.deepEqual(page.component.readStoredLocalDraft(), {
            title: 'Typed, then closed',
        })

        page.component.localDraft = { title: 'Typed, then closed' }
        await page.component.restoreLocalDraft()
        assert.equal(page.$wire.data.title, 'Typed, then closed')
        assert.equal(page.$wire.autosaves, 1)
        await page.autosaved()
        assert.equal(page.component.localDraftAvailable, false)
    })

    test(`${label}: words the server has, or the form already shows, are not offered`, async (t) => {
        for (const stored of [
            copy('Autosaved', { autosaved: true }),
            copy('Page', { autosaved: false }),
        ]) {
            const page = await open(t, factory, {
                stored: { [OWN_KEY]: stored },
            })
            assert.equal(page.component.localDraftAvailable, false)
        }
    })

    test(`${label}: an autosave marks the browser copy as kept, and typing on unmarks it`, async (t) => {
        const page = await open(t, factory)
        const kept = () => JSON.parse(page.map.get(OWN_KEY)).autosaved
        page.$wire.data = { title: 'Typed' }
        await page.component.persistLocalDraft()
        assert.equal(kept(), false)
        await page.autosaved()
        assert.equal(kept(), true)
        page.$wire.data = { title: 'Typed more' }
        await page.component.persistLocalDraft()
        assert.equal(kept(), false)
    })

    test(`${label}: a save removes the browser copy of what it saved, and a refused one does not`, async (t) => {
        const page = await open(t, factory)
        page.$wire.data = { title: 'Typed', label: null }
        page.save()
        await page.component.persistLocalDraft()
        assert.equal(page.map.has(OWN_KEY), true)

        // The server drops empty settings, so its form is not quite the one that was sent.
        page.save()
        page.$wire.data = { title: 'Typed' }
        await page.component.markEditorSaved({ title: 'Typed' })
        assert.equal(page.map.has(OWN_KEY), false)
    })

    test(`${label}: names who saved the page since it was opened`, async (t) => {
        const page = await open(t, factory)
        assert.equal(page.component.newerSaveMessage(), '')
        page.$wire.newerSaveBy = 'Sam'
        assert.equal(page.component.newerSaveMessage(), 'Not saved: Sam saved')
        page.$wire.newerSaveBy = null
        page.$wire.newerOwnSaveAt = '13 Jul 2027, 19:30'
        assert.equal(
            page.component.newerSaveMessage(),
            'Not saved: you saved at 13 Jul 2027, 19:30',
        )
    })

    test(`${label}: words kept twice as the tab closed are offered once`, async (t) => {
        const page = await open(t, factory, {
            stored: {
                [OWN_KEY]: copy('Closed', { autosaved: false }),
                [`${KEY}:emergency:1`]: copy('Closed'),
            },
        })
        assert.equal(page.component.localDraftAvailable, true)
        await page.component.removeRecoveredDraft()
        page.component.refreshRecoveredDraft()
        assert.equal(page.component.localDraftAvailable, false)
    })

    test(`${label}: says when somebody saved the page after the words were typed`, async (t) => {
        const page = await open(t, factory, {
            stored: {
                [OWN_KEY]: copy('Older', { autosaved: false, pageVersion: 2 }),
            },
        })
        assert.equal(
            page.component.localDraftAvailableMessage,
            'Unsaved changes, page saved since',
        )
    })

    test(`${label}: does not take one's own Publish for somebody else's save`, async (t) => {
        const stored = {
            [OWN_KEY]: copy('Older', { autosaved: false, pageVersion: 2 }),
        }
        const mine = await open(t, factory, { stored, otherVersion: 2 })
        assert.equal(
            mine.component.localDraftAvailableMessage,
            'Unsaved changes, saved by you since',
        )

        const theirs = await open(t, factory, { stored, otherVersion: 3 })
        assert.equal(
            theirs.component.localDraftAvailableMessage,
            'Unsaved changes, page saved since',
        )
    })

    test(`${label}: names who is editing, and tells the editor when the page is free again`, async (t) => {
        const page = await open(t, factory)
        assert.deepEqual(page.dispatched, [])
        assert.equal(page.component.notSavedMessage(), '')
        page.$wire.notSavedBecauseOf = 'Sam'
        await page.check(409)
        assert.equal(
            page.component.notSavedMessage(),
            'Not saved: Sam is editing now',
        )
        await page.check(200)
        assert.deepEqual(page.dispatched, ['content-lock-free'])
    })

    test(`${label}: reloading after a take-over keeps the page, so nobody gets it back in between`, async (t) => {
        const released = []
        const page = await open(t, factory)
        page.component.releaseUrl = '/release'
        globalThis.window.fetch = async (url) => released.push(url)
        page.component.keepLockForReload()
        await page.component.release()
        assert.deepEqual(released, [])

        const leaving = await open(t, factory)
        leaving.component.releaseUrl = '/release'
        globalThis.window.fetch = async (url) => released.push(url)
        await leaving.component.release()
        assert.deepEqual(released, ['/release'])
    })

    test(`${label}: copies the text on screen, and shows it when the browser refuses`, async (t) => {
        const field = (selector, more) => ({
            matches: (query) => query.split(', ').includes(selector),
            parentElement: { closest: () => null },
            nextElementSibling: null,
            ...more,
        })
        const fields = [
            field('input', { value: 'My title' }),
            field('input', { value: '  ' }),
            // TinyMCE hides the textarea it replaces; its frame holds the words.
            field('textarea', {
                value: 'stale',
                nextElementSibling: { matches: () => true },
            }),
            field('iframe', {
                contentDocument: { body: { innerText: 'From the frame' } },
            }),
            field('.ProseMirror', { innerText: 'My words\n' }),
        ]
        const written = []
        const page = await open(t, factory, {
            clipboard: { writeText: async (text) => written.push(text) },
        })
        page.component.form = { querySelectorAll: () => fields }
        await page.component.copyText()
        assert.deepEqual(written, ['My title\n\nFrom the frame\n\nMy words'])
        assert.equal(page.component.copiedMessage, 'Copied')
        assert.equal(page.component.uncopiedText, '')

        page.component.writeToClipboard = async () => false
        await page.component.copyText()
        assert.equal(page.component.uncopiedText, written[0])
        assert.equal(page.component.copiedMessage, 'Copy it here')
    })
}
