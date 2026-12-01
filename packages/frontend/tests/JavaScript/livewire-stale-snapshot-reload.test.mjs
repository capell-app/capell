import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import vm from 'node:vm'

const source = readFileSync(
    new URL(
        '../../resources/js/livewire-stale-snapshot-reload.js',
        import.meta.url,
    ),
    'utf8',
)

// Mirrors Livewire 4's request interceptor contract: interceptRequest(callback) calls the callback
// per request with onError(handler), and an error handler receives {response, body, preventDefault}.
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

function load({ livewireFirst = true, answer = true } = {}) {
    const livewire = fakeLivewire()
    const listeners = {}
    const prompts = []
    let reloads = 0
    const window = {
        confirm: (message) => {
            prompts.push(message)
            return answer
        },
        location: { reload: () => reloads++ },
    }
    if (livewireFirst) window.Livewire = livewire
    const document = {
        addEventListener: (name, listener) => (listeners[name] = listener),
    }

    vm.runInNewContext(source, { window, document })

    if (!livewireFirst) {
        window.Livewire = livewire
        listeners['livewire:init']?.()
    }

    return { livewire, prompts, reloads: () => reloads }
}

for (const livewireFirst of [true, false]) {
    test(`a 404 update offers one reload instead of Livewire's error modal (Livewire loaded ${livewireFirst ? 'first' : 'after'})`, () => {
        const page = load({ livewireFirst })

        assert.equal(page.livewire.fail(404), true)
        assert.equal(page.livewire.fail(404), true)

        assert.equal(page.prompts.length, 1)
        assert.match(page.prompts[0], /refresh the page/)
        assert.equal(page.reloads(), 1)
    })
}

test('declining the prompt keeps the page as it is', () => {
    const page = load({ answer: false })

    assert.equal(page.livewire.fail(404), true)
    assert.equal(page.reloads(), 0)
})

test("other failures keep Livewire's own handling", () => {
    const page = load()

    for (const status of [419, 422, 500, 503]) {
        assert.equal(page.livewire.fail(status), false, String(status))
    }
    assert.equal(page.prompts.length, 0)
})
