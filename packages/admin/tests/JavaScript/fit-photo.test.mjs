import assert from 'node:assert/strict'
import test from 'node:test'
import { fitPhoto, fitPhotos } from '../../resources/js/components/fit-photo.js'

const LIMIT = 2 * 1024 * 1024

const file = (size, type = 'image/jpeg', name = 'IMG_0042.jpeg', start = '') =>
    new File([start, new Uint8Array(size - start.length)], name, {
        type,
        lastModified: 7,
    })

/** Opens every file as a picture whose bytes follow from its size on screen, and remembers what was asked of it. */
function darkroom({
    width = 4032,
    height = 3024,
    isSeeThrough = false,
    perPixel = 0.5,
    writes = null,
} = {}) {
    const drawn = []
    const asked = { open: 0, atOnce: 0, closed: 0, drawn }
    let now = 0
    const open = async () => {
        asked.open++
        asked.atOnce = Math.max(asked.atOnce, ++now)
        await new Promise((resolve) => setTimeout(resolve, 1))

        return {
            width,
            height,
            draw: (...size) => drawn.push(size),
            isSeeThrough: () => isSeeThrough,
            save: async (type, quality) => {
                const [wide, high] = drawn.at(-1)

                return new Blob(
                    [
                        new Uint8Array(
                            Math.round(wide * high * perPixel * quality),
                        ),
                    ],
                    { type: writes ?? type },
                )
            },
            close: () => {
                now--
                asked.closed++
            },
        }
    }

    return { open, asked }
}

test('a phone photo that is too large is made to fit, with its long side at 2,560', async () => {
    for (const [width, height, size] of [
        [4032, 3024, [2560, 1920]],
        [3024, 4032, [1920, 2560]],
    ]) {
        const { open, asked } = darkroom({ width, height })
        const photo = await fitPhoto(
            file(10 * LIMIT),
            { maxBytes: LIMIT },
            open,
        )

        assert.deepEqual(asked.drawn[0], size)
        assert.ok(photo.size <= LIMIT)
        assert.equal(photo.type, 'image/jpeg')
        assert.equal(photo.name, 'IMG_0042.jpg')
        assert.equal(photo.lastModified, 7)
        assert.equal(asked.closed, 1)
    }
})

test('a photo full of detail is made smaller still, until it fits', async () => {
    const { open } = darkroom({ perPixel: 1.4 })
    const photo = await fitPhoto(file(5 * LIMIT), { maxBytes: LIMIT }, open)

    assert.ok(photo.size <= LIMIT)
})

test('a small picture is never made larger', async () => {
    const { open, asked } = darkroom({ width: 800, height: 600 })
    await fitPhoto(file(2 * LIMIT), { maxBytes: LIMIT }, open)

    assert.deepEqual(asked.drawn, [[800, 600]])
})

test('a picture that fits, a drawing, a GIF and anything that is no picture are not touched', async () => {
    for (const untouched of [
        file(LIMIT),
        file(2 * LIMIT, 'image/gif'),
        file(2 * LIMIT, 'image/svg+xml'),
        file(2 * LIMIT, 'application/pdf'),
    ]) {
        const { open, asked } = darkroom()

        assert.equal(
            await fitPhoto(untouched, { maxBytes: LIMIT }, open),
            untouched,
        )
        assert.equal(asked.open, 0)
    }
})

test('a PNG keeps what shows through it, and one that shows nothing through becomes a photo that fits', async () => {
    const png = file(3 * LIMIT, 'image/png', 'logo.v2.png')
    const see = await fitPhoto(
        png,
        { maxBytes: LIMIT },
        darkroom({ isSeeThrough: true }).open,
    )
    const solid = await fitPhoto(png, { maxBytes: LIMIT }, darkroom().open)

    assert.equal(see, png)
    assert.equal(solid.name, 'logo.v2.jpg')
    assert.ok(solid.size <= LIMIT)
})

test('a picture that moves keeps moving', async () => {
    for (const [type, mark] of [
        ['image/png', '\x89PNG....IHDR....acTL'],
        ['image/webp', 'RIFF....WEBPVP8X....ANIM'],
    ]) {
        const moving = file(3 * LIMIT, type, 'wave', mark)

        assert.equal(
            await fitPhoto(moving, { maxBytes: LIMIT }, darkroom().open),
            moving,
        )
    }
})

test('a box that takes no JPEG gets a WebP, and the photo as it was where the browser writes none', async () => {
    const photo = file(3 * LIMIT)
    const limits = { maxBytes: LIMIT, types: ['image/webp'] }
    const webp = await fitPhoto(photo, limits, darkroom().open)

    assert.equal(webp.type, 'image/webp')
    assert.equal(webp.name, 'IMG_0042.webp')
    assert.equal(
        await fitPhoto(photo, limits, darkroom({ writes: 'image/png' }).open),
        photo,
    )
    assert.equal(
        await fitPhoto(
            photo,
            { maxBytes: LIMIT, types: ['image/png', 'image/svg+xml'] },
            darkroom().open,
        ),
        photo,
    )
})

test('a photo the browser cannot open stays as it was, and the next one is still made smaller', async () => {
    const broken = file(3 * LIMIT)

    assert.equal(
        await fitPhoto(broken, { maxBytes: LIMIT }, async () => {
            throw new Error('Not a photo')
        }),
        broken,
    )

    const next = await fitPhoto(
        file(3 * LIMIT),
        { maxBytes: LIMIT },
        darkroom().open,
    )
    assert.ok(next.size <= LIMIT)
})

test('many photos chosen together are opened one after the other', async () => {
    const { open, asked } = darkroom()
    const photos = await fitPhotos(
        [file(3 * LIMIT), file(3 * LIMIT), file(3 * LIMIT)],
        { maxBytes: LIMIT },
        open,
    )

    assert.equal(asked.open, 3)
    assert.equal(asked.atOnce, 1)
    assert.ok(photos.every(({ size }) => size <= LIMIT))
})

test('a photo the browser never answers for is given back, and the next one is still made smaller', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] })
    const stuck = file(3 * LIMIT)
    const answers = Promise.all([
        fitPhoto(stuck, { maxBytes: LIMIT }, () => new Promise(() => {})),
        fitPhoto(file(3 * LIMIT), { maxBytes: LIMIT }, darkroom().open),
    ])
    let isAnswered = false
    answers.then(() => (isAnswered = true))

    for (let second = 0; second < 90 && !isAnswered; second++) {
        t.mock.timers.tick(1000)
        await new Promise((resolve) => setImmediate(resolve))
    }

    assert.ok(isAnswered, 'The photos still wait.')
    const [given, next] = await answers
    assert.equal(given, stuck)
    assert.ok(next.size <= LIMIT)
})
