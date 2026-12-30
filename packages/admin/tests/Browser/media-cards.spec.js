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
