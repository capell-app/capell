/**
 * A photo straight from a phone is often larger than a site takes. It is made smaller here, before it is sent.
 *
 * Only a photo that does not fit is touched. What would lose something stays as it is: a picture one can see through,
 * one that moves, and a drawing.
 */
const LONG_SIDES = [2560, 1920, 1440, 1080]
const QUALITIES = [0.86, 0.76, 0.66]
const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp']
// Where a moving PNG or WebP says so: near its start, ahead of the picture itself.
const MOVING = { 'image/png': 'acTL', 'image/webp': 'ANIM' }
const START = 65536
// A browser short of memory can leave a photo without any answer. The ones after it do not wait for it for good.
const LONGEST = 30000

/** In the megabytes a phone shows, rounded up, so a photo just over the limit never reads as the same size as it. */
export function megabytes(bytes) {
    return Math.max(Math.ceil(bytes / 100000) / 10, 0.1).toLocaleString(
        globalThis.document?.documentElement?.lang || 'en',
        { maximumFractionDigits: 1 },
    )
}

async function isMoving(file) {
    const mark = MOVING[file.type]

    if (!mark) return false

    const start = new Uint8Array(await file.slice(0, START).arrayBuffer())

    return new TextDecoder('latin1').decode(start).includes(mark)
}

/** The browser turns the photo the right way up as it opens it, and draws it that way. */
async function openPhoto(file) {
    const address = URL.createObjectURL(file)
    const image = new Image()

    try {
        await new Promise((resolve, reject) => {
            image.onload = resolve
            image.onerror = () =>
                reject(new Error('The photo cannot be opened.'))
            image.src = address
        })
    } catch (error) {
        URL.revokeObjectURL(address)

        throw error
    }

    const canvas = document.createElement('canvas')

    return {
        width: image.naturalWidth,
        height: image.naturalHeight,
        draw(width, height) {
            canvas.width = width
            canvas.height = height

            const pen = canvas.getContext('2d')

            pen.imageSmoothingQuality = 'high'
            pen.drawImage(image, 0, 0, width, height)
        },
        isSeeThrough() {
            const { data } = canvas
                .getContext('2d')
                .getImageData(0, 0, canvas.width, canvas.height)

            for (let alpha = 3; alpha < data.length; alpha += 4)
                if (data[alpha] < 255) return true

            return false
        },
        save: (type, quality) =>
            new Promise((resolve) => canvas.toBlob(resolve, type, quality)),
        close() {
            URL.revokeObjectURL(address)
            // A phone has little memory for these, and frees it late by itself.
            canvas.width = 0
            canvas.height = 0
        },
    }
}

async function makeSmaller(file, { maxBytes, types }, open) {
    const type = ['image/jpeg', 'image/webp'].find(
        (one) =>
            !types.length || types.includes(one) || types.includes('image/*'),
    )

    if (!type || (await isMoving(file))) return file

    const photo = await open(file)

    try {
        const longest = Math.max(photo.width, photo.height)
        let last = 0

        for (const side of LONG_SIDES) {
            const scale = Math.min(1, side / longest)
            const width = Math.max(1, Math.round(photo.width * scale))
            const height = Math.max(1, Math.round(photo.height * scale))

            if (width === last) continue

            last = width
            photo.draw(width, height)

            if (file.type !== 'image/jpeg' && photo.isSeeThrough()) return file

            for (const quality of QUALITIES) {
                const smaller = await photo.save(type, quality)

                // A browser that cannot write a type writes a PNG in its place.
                if (smaller?.type !== type) return file

                if (smaller.size <= maxBytes)
                    return new File(
                        [smaller],
                        `${file.name.replace(/\.[^.]*$/, '')}.${type === 'image/jpeg' ? 'jpg' : 'webp'}`,
                        { type, lastModified: file.lastModified },
                    )
            }
        }

        return file
    } finally {
        photo.close()
    }
}

/** The smaller photo, or the file as it was when none has come in time. */
function inTime(work, file) {
    let clock
    const late = new Promise((resolve) => {
        clock = setTimeout(() => resolve(file), LONGEST)
    })

    return Promise.race([work, late]).finally(() => clearTimeout(clock))
}

// One at a time: ten photos opened together are more than a phone can hold.
let line = Promise.resolve()

/** The photo small enough for the site, or the file as it was when it fits already or cannot be made to. */
export function fitPhoto(file, { maxBytes, types = [] }, open = openPhoto) {
    if (!maxBytes || file.size <= maxBytes || !PHOTO_TYPES.includes(file.type))
        return Promise.resolve(file)

    const fitted = line.then(() =>
        inTime(
            makeSmaller(file, { maxBytes, types: types ?? [] }, open).catch(
                () => file,
            ),
            file,
        ),
    )

    line = fitted

    return fitted
}

export const fitPhotos = (files, limits, open) =>
    Promise.all(Array.from(files, (file) => fitPhoto(file, limits, open)))
