import assert from 'node:assert/strict'
import test from 'node:test'
import {
    fitChosen,
    fitUploads,
} from '../../resources/js/filament/fit-uploads.js'

const LIMIT = 2 * 1024 * 1024
const WORDS = ':file is :size MB, up to :limit MB'
const photo = (size = 3 * LIMIT, type = 'image/jpeg') =>
    new File([new Uint8Array(size)], 'beach.jpg', { type })
const query = (name) =>
    ({
        GET_MAX_FILE_SIZE: LIMIT,
        GET_ACCEPTED_FILE_TYPES: ['image/jpeg'],
        GET_LABEL_MAX_FILE_SIZE_EXCEEDED: 'Too large',
    })[name]

/** Lets time go by in the small steps in which the script looks. */
async function pass(t, milliseconds) {
    for (let time = 0; time < milliseconds; time += 50) {
        t.mock.timers.tick(50)
        await Promise.resolve()
        await Promise.resolve()
    }
}

/** A screen with two forms, each with an upload box. The second is the one that takes the file. */
function screen(t, file) {
    const told = []
    const said = []
    const taken = { source: file, origin: 1, status: 7 }
    const box = (name, held) => ({
        pond: { getFiles: () => [held] },
        closest: () => ({
            dispatchEvent: ({ type, detail }) => {
                told.push([name, type])
                detail?.until?.then(() => told.push([name, 'let go']))
            },
        }),
    })
    const boxes = [box('other', { source: photo() }), box('mine', taken)]
    const before = {
        document: globalThis.document,
        window: globalThis.window,
    }
    globalThis.document = {
        querySelectorAll: () => boxes,
        querySelector: () => ({ getAttribute: () => WORDS }),
    }
    globalThis.window = {
        Alpine: { $data: (element) => element },
        FilamentNotification: class {
            title(words) {
                said.push(words)
                return this
            }
            danger() {
                return this
            }
            duration() {
                return this
            }
            send() {}
        },
    }
    t.after(() => Object.assign(globalThis, before))

    return { told, said, taken, mine: boxes[1] }
}

test('the box gets the smaller photo, and its form holds saving from the moment it is chosen', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    const chosen = photo()
    const { told, said, taken: inBox } = screen(t, chosen)
    const smaller = photo(1000)
    let asked

    const taken = await fitChosen(chosen, { query }, async (file, limits) => {
        asked = limits
        assert.deepEqual(told, [
            ['mine', 'form-processing-started'],
            ['mine', 'capell-photo-fitting'],
        ])

        return smaller
    })

    assert.equal(taken, smaller)
    assert.deepEqual(asked, { maxBytes: LIMIT, types: ['image/jpeg'] })
    assert.deepEqual(said, [])
    assert.deepEqual(told.at(-1), ['mine', 'form-processing-finished'])

    // The photo stands in line for a while, and the page's own buttons wait until it is being sent.
    inBox.status = 9
    await pass(t, 3000)
    assert.deepEqual(told.at(-1), ['mine', 'form-processing-finished'])
    inBox.status = 3
    await pass(t, 200)
    assert.deepEqual(told.at(-1), ['mine', 'let go'])
})

test('the page waits from the moment a file is chosen or dropped, before the box has looked at it', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })

    for (const name of ['change', 'drop']) {
        const { told, taken, mine } = screen(t, photo(1000))
        const heard = {}
        fitUploads({
            document: {
                addEventListener: (event, listener) =>
                    (heard[event] = listener),
            },
        })

        heard[name]({ target: { closest: () => mine } })
        assert.deepEqual(told, [['mine', 'capell-photo-fitting']])

        taken.status = 5
        await pass(t, 1000)
        assert.deepEqual(told.at(-1), ['mine', 'let go'])
    }
})

test('the form is let go when its box is taken away while the photo is made smaller', async (t) => {
    const chosen = photo()
    const { told, mine } = screen(t, chosen)

    await fitChosen(chosen, { query }, async () => {
        mine.closest = () => null

        return photo(1000)
    })

    assert.ok(
        told.some(
            ([form, name]) =>
                form === 'mine' && name === 'form-processing-finished',
        ),
    )
})

test('a picture that cannot be made to fit is refused with its name, its size and the limit', async (t) => {
    const chosen = photo(3 * LIMIT, 'image/gif')
    const { said, told } = screen(t, chosen)

    await assert.rejects(
        fitChosen(chosen, { query }, async (file) => file),
        ({ status }) => status.isSaid === true && status.main === 'Too large',
    )
    assert.deepEqual(said, ['beach.jpg is 6.3 MB, up to 2 MB'])
    assert.ok(told.some(([, name]) => name === 'form-processing-finished'))
})

test('a file that fits, a stored one and one that is no picture go through as they are', async (t) => {
    const never = () => assert.fail('This file must not be touched.')

    for (const file of [
        photo(1000),
        photo(3 * LIMIT, 'application/pdf'),
        new Blob([new Uint8Array(3 * LIMIT)], { type: 'image/jpeg' }),
    ]) {
        const { told } = screen(t, file)

        assert.equal(await fitChosen(file, { query }, never), file)
        assert.deepEqual(told, [])
    }
})

test('every upload box learns it, whether Filament has brought it already or brings it later', () => {
    const filePond = () => {
        const learned = { filters: [], options: {} }

        return Object.assign(learned, {
            registerPlugin: (plugin) =>
                plugin({
                    addFilter: (name) => learned.filters.push(name),
                }),
            setOptions: (options) => Object.assign(learned.options, options),
        })
    }
    const early = { FilePond: filePond() }
    const late = {}

    fitUploads(early)
    fitUploads(late)
    late.FilePond = filePond()

    for (const { FilePond } of [early, late]) {
        assert.deepEqual(FilePond.filters, ['LOAD_FILE'])
        // The box still checks the size of everything that is no picture.
        assert.equal(FilePond.options.fileValidateSizeFilter(photo()), false)
        assert.equal(
            FilePond.options.fileValidateSizeFilter(
                photo(10, 'application/pdf'),
            ),
            true,
        )
    }
})
