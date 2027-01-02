import { expect, test } from '@playwright/test'
import { readFile } from 'node:fs/promises'

const read = (path) => readFile(new URL(path, import.meta.url), 'utf8')
const [theme, capell, list] = await Promise.all([
    read('../../publishes/styles/admin-theme.css'),
    read('../../resources/css/capell-admin.css'),
    read('./fixtures/media-cards.html'),
])

// A wide window has the menu beside the list, so the list is much narrower than the window.
const screen = `<!doctype html><html><head><meta name="viewport" content="width=device-width">
    <style>${theme}</style><style>${capell}</style>
    <style>main { padding: 1rem } @media (min-width: 1024px) { main { margin-inline-start: 20rem } }</style>
    </head><body class="fi-body"><main>${list}</main></body></html>`

for (const width of [360, 768, 1024, 1280, 1600]) {
    test(`everything on a media card stays inside the card at ${width}`, async ({
        page,
    }) => {
        await page.setViewportSize({ width, height: 900 })
        await page.setContent(screen)

        const outside = await page.evaluate(() =>
            [...document.querySelectorAll('.fi-ta-record')].flatMap((card) => {
                const edge = card.getBoundingClientRect()

                return [
                    ...card.querySelectorAll(
                        'a, button, .fi-badge, .fi-ta-text',
                    ),
                ]
                    .filter((part) => {
                        const box = part.getBoundingClientRect()

                        return (
                            box.width > 0 &&
                            (box.left < edge.left - 1 ||
                                box.right > edge.right + 1)
                        )
                    })
                    .map((part) => part.textContent.trim())
            }),
        )

        expect(outside).toEqual([])
        expect(
            await page.evaluate(
                () => document.documentElement.scrollWidth - innerWidth,
            ),
        ).toBeLessThanOrEqual(0)
    })
}

test('a film shows its play sign and length on the picture, and the picture opens it', async ({
    page,
}) => {
    await page.setViewportSize({ width: 1280, height: 900 })
    await page.setContent(screen)

    const card = page
        .locator('.fi-ta-record')
        .filter({ has: page.locator('[data-media-card-length]') })
        .first()
    const picture = await card
        .locator('[data-media-card-picture]')
        .boundingBox()

    for (const part of ['play', 'length']) {
        const box = await card
            .locator(`[data-media-card-${part}]`)
            .boundingBox()
        expect(box.y).toBeGreaterThanOrEqual(picture.y)
        expect(box.y + box.height).toBeLessThanOrEqual(
            picture.y + picture.height,
        )
    }

    await page.mouse.click(
        picture.x + picture.width / 2,
        picture.y + picture.height / 2,
    )
    expect(await page.evaluate(() => location.hash)).toBe('#open')
})

/** The colours of a few points of the page, as a person sees them. */
const coloursAt = async (page, points) => {
    const png = (await page.screenshot()).toString('base64')

    return page.evaluate(
        async ({ png, points }) => {
            const picture = new Image()
            picture.src = `data:image/png;base64,${png}`
            await picture.decode()
            const brush = document.createElement('canvas').getContext('2d')
            brush.canvas.width = picture.width
            brush.canvas.height = picture.height
            brush.drawImage(picture, 0, 0)

            return points.map(([x, y]) =>
                [...brush.getImageData(x, y, 1, 1).data.slice(0, 3)].join(),
            )
        },
        { png, points },
    )
}

// A logo five times as wide as it is high: red where it starts, blue where it ends.
const logo = `data:image/svg+xml,${encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="1000" height="200"><path fill="#0f0" d="M0 0h1000v200H0z"/><path fill="#f00" d="M0 0h100v200H0z"/><path fill="#00f" d="M900 0h100v200H900z"/></svg>')}`

test('a wide logo is whole on its card, and the ring of a chosen card goes round its picture too', async ({
    page,
}) => {
    await page.setViewportSize({ width: 1280, height: 900 })
    await page.setContent(screen)
    await page.evaluate(async (logo) => {
        document
            .querySelector('.capell-media-cards')
            .classList.add('capell-picture-picker')
        document.documentElement.style.setProperty('--primary-600', '#ff00ff')
        const card = document.querySelector('.fi-ta-record')
        card.classList.add('fi-selected')
        const picture = card.querySelector('[data-media-card-picture]')
        picture.innerHTML = `<img alt="" src="${logo}">`
        await picture.querySelector('img').decode()
    }, logo)

    const card = page.locator('.fi-ta-record').first()
    const edge = await card.boundingBox()
    const picture = await card
        .locator('[data-media-card-picture]')
        .boundingBox()
    const middle = Math.round(picture.y + picture.height / 2)
    const [start, end, top, left, right] = await coloursAt(page, [
        [Math.round(picture.x + picture.width * 0.05), middle],
        [Math.round(picture.x + picture.width * 0.95), middle],
        [Math.round(edge.x + edge.width / 2), Math.round(edge.y + 1)],
        [Math.round(edge.x + 1), middle],
        [Math.round(edge.x + edge.width - 2), middle],
    ])

    expect([start, end]).toEqual(['255,0,0', '0,0,255'])
    expect([top, left, right]).toEqual(Array(3).fill('255,0,255'))
})
