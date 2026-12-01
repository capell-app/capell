import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import vm from 'node:vm'

const prompt = 'Diese Seite ist veraltet.\nMöchten Sie die Seite neu laden?'
// LivewireStaleSnapshotReloadScript replaces the placeholder with the translated prompt as JSON.
const source = readFileSync(
    new URL(
        '../../resources/js/livewire-stale-snapshot-reload.js',
        import.meta.url,
    ),
    'utf8',
).replace("'__CAPELL_STALE_SNAPSHOT_RELOAD_MESSAGE__'", JSON.stringify(prompt))

// Mirrors Livewire 4's request interceptor contract: interceptRequest(callback) keeps every callback
// and calls each per request with onError(handler); an error handler receives
// {response, body, preventDefault}, and preventDefault skips Livewire's error modal.
function fakeLivewire() {
    const callbacks = []

    return {
        interceptRequest: (callback) => callbacks.push(callback),
        fail(status) {
            let prevented = false
            for (const callback of callbacks) {
                callback({
                    request: {},
                    onError: (handler) =>
                        handler({
                            response: { status },
                            body: '<html>Not Found</html>',
                            preventDefault: () => (prevented = true),
                        }),
                })
            }

            return prevented
        },
    }
}

function page({ livewireFirst = true, answers = [true] } = {}) {
    const livewire = fakeLivewire()
    const listeners = {}
    const prompts = []
    let reloads = 0
    const window = {
        confirm: (message) => {
            prompts.push(message)
            return answers[prompts.length - 1] ?? true
        },
        location: { reload: () => reloads++ },
    }
    if (livewireFirst) window.Livewire = livewire
    const document = {
        addEventListener: (name, listener) => (listeners[name] = listener),
    }
    const context = vm.createContext({ window, document })
    // Each call runs the body script again, as a full load or a wire:navigate visit does.
    const runScript = () => vm.runInContext(source, context)

    runScript()

    if (!livewireFirst) {
        window.Livewire = livewire
        listeners['livewire:init']?.()
    }

    return { livewire, prompts, runScript, reloads: () => reloads }
}

for (const livewireFirst of [true, false]) {
    test(`a 404 update offers a reload instead of Livewire's error modal (Livewire loaded ${livewireFirst ? 'first' : 'after'})`, () => {
        const visit = page({ livewireFirst })

        assert.equal(visit.livewire.fail(404), true)
        assert.equal(visit.prompts.length, 1)
        assert.equal(visit.prompts[0], prompt)
        assert.equal(visit.reloads(), 1)
    })
}

test('wire:navigate re-running the script still asks once per failure', () => {
    const visit = page()
    visit.runScript()
    visit.runScript()

    assert.equal(visit.livewire.fail(404), true)
    assert.equal(visit.prompts.length, 1)
})

test("after a declined reload, later 404s get Livewire's own handling", () => {
    const visit = page({ answers: [false] })

    assert.equal(visit.livewire.fail(404), true)
    assert.equal(visit.reloads(), 0)

    assert.equal(visit.livewire.fail(404), false)
    assert.equal(visit.prompts.length, 1)
})

test("other failures keep Livewire's own handling", () => {
    const visit = page()

    for (const status of [419, 422, 500, 503]) {
        assert.equal(visit.livewire.fail(status), false, String(status))
    }
    assert.equal(visit.prompts.length, 0)
})
