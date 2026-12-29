import { expect, test } from '@playwright/test'
import { readFile } from 'node:fs/promises'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

// What a visitor sees in a video's place, in every case. The places are the ones the package's own
// views print (VideoPlaceTest keeps the file true to them); every address is answered here, so the
// test needs no site and asks nothing of YouTube or Vimeo.
const here = path.dirname(fileURLToPath(import.meta.url))
const read = (file, encoding) => readFile(path.resolve(here, file), encoding)

const places = await read('fixtures/video-places.html', 'utf8')
const film = await read('fixtures/film.webm')
const files = {
    '/_capell/video-player/script': {
        contentType: 'text/javascript',
        body: await read('../../resources/js/video-player.js', 'utf8'),
    },
    '/_capell/video-player/style': {
        contentType: 'text/css',
        body: await read('../../resources/css/video-player.css', 'utf8'),
    },
}
const consentRuntime = await read(
    '../../resources/js/privacy-runtime.js',
    'utf8',
)

const picture =
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 9"><path fill="#a63" d="M0 0h16v9H0z"/></svg>'
const captions = 'WEBVTT\n\n00:00.000 --> 00:03.000\nGood morning\n'

// A stand-in for a service's player: it answers as the real one does, or says the film is gone.
const servicePlayer = (answer) => `<!doctype html><script>
    addEventListener('message', (event) => {
        const message = JSON.parse(event.data)
        const say = (value) => parent.postMessage(JSON.stringify(value), '*')
        if (${JSON.stringify(answer)} === 'silent') return
        if (message.event === 'listening') say({ event: 'onReady' })
        if (message.event === 'command' && message.args?.[0] === 'onError' && ${JSON.stringify(answer)} === 'gone')
            say({ event: 'onError', info: 150 })
        if (message.method === 'ping') say(${JSON.stringify(answer)} === 'gone'
            ? { event: 'error', data: { name: 'NotFoundError' } }
            : { event: 'ready' })
    })
</script>`

const section = (name) => {
    const start = places.indexOf(`<section id="${name}">`)
    if (start < 0) throw new Error(`No place named ${name}`)

    return places.slice(start, places.indexOf('</section>', start) + 10)
}

/**
 * Opens a page with one place, or several.
 *
 * consent: 'no tool' (Capell's own runtime), 'unanswered', 'yes' or 'no' (a cookie tool is there).
 * gone: addresses of films that are not there any more.
 */
const open = async (
    page,
    names,
    { consent = 'no tool', gone = [], service = 'fine' } = {},
) => {
    const asked = []
    const answer = { unanswered: null, yes: true, no: false }[consent]
    const consentScript =
        consent === 'no tool'
            ? `<script type="application/json" id="capell-privacy-runtime-config">{"categories":["essential","marketing"],"purposes":{"youtube":"marketing","vimeo":"marketing"},"defaults":{"essential":true,"marketing":null},"optOutCategories":["marketing"]}</script><script>${consentRuntime}</script>`
            : `<script>
                window.answer = ${JSON.stringify(answer)}
                window.opened = 0
                window.CapellPrivacy = { allows: () => window.answer, open: () => { window.opened += 1 } }
                window.decide = (value) => {
                    window.answer = value
                    document.dispatchEvent(new CustomEvent('capell:privacy-consent-changed'))
                }
            </script>`

    await page.route('**/*', async (route) => {
        const url = new URL(route.request().url())
        if (/youtu|ytimg|vimeo|google/.test(url.hostname)) {
            asked.push(url.href)

            if (url.pathname.endsWith('.webm')) {
                return route.fulfill({ contentType: 'video/webm', body: film })
            }

            return route.fulfill({
                contentType: 'text/html',
                body: servicePlayer(service),
            })
        }
        if (url.hostname === 'films.example.test') {
            return gone.some((name) => url.pathname.includes(name))
                ? route.fulfill({ status: 404, body: 'gone' })
                : route.fulfill({ contentType: 'video/webm', body: film })
        }
        if (files[url.pathname]) return route.fulfill(files[url.pathname])
        if (url.pathname.startsWith('/_capell/captions/')) {
            return route.fulfill({ contentType: 'text/vtt', body: captions })
        }
        if (url.pathname.startsWith('/storage/')) {
            return route.fulfill({
                contentType: 'image/svg+xml',
                body: picture,
            })
        }

        return route.fulfill({
            contentType: 'text/html',
            body: `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Bread</title>${consentScript}<style>body{margin:1rem;font-family:sans-serif}section{max-width:36rem;margin-bottom:1rem}</style></head><body><main>${[names].flat().map(section).join('')}<div style="height:150vh"></div></main></body></html>`,
        })
    })
    await page.goto('https://bakery.example.test/')
    await expect(page.locator('[data-film-ready]').first()).toBeAttached()

    return asked
}

const card = (page) => page.locator('[data-film-play]')
const dock = (page) => page.locator('[data-film-dock]')
const playing = (page) =>
    page.waitForFunction(() => {
        const video = document.querySelector(
            '[data-film-dock-stage] video, [data-film-frame] > video',
        )

        return video && video.currentTime > 0
    })

for (const [width, height] of [
    [390, 844],
    [1280, 800],
]) {
    test.describe(`at ${width} wide`, () => {
        test.use({ viewport: { width, height } })

        test('no video: the standard video plays', async ({ page }) => {
            await open(page, 'nothing-standard')
            await expect(card(page)).toContainText('A morning in the shop')
            await card(page).click()
            await playing(page)
            await expect(dock(page)).toHaveAttribute('data-film-dock', 'window')
        })

        test('no video and no standard video: the picture and a link', async ({
            page,
        }) => {
            await open(page, 'nothing')
            await expect(card(page)).toHaveCount(0)
            await expect(
                page.getByRole('link', { name: 'See all videos' }),
            ).toBeVisible()
        })

        test('cannot be reached: the standard video, a line and what is said', async ({
            page,
        }) => {
            await open(page, 'file-standard', { gone: ['sourdough'] })
            await card(page).click()
            await expect(card(page)).toContainText('A morning in the shop')
            await expect(dock(page)).toBeHidden()
            await expect(page.getByRole('status')).toContainText(
                'How we bake a sourdough',
            )
            await page.getByRole('button', { name: /what is said/ }).click()
            await expect(
                page.getByText('Today we bake a sourdough.'),
            ).toBeVisible()
            await card(page).click()
            await playing(page)
        })

        test('cannot be reached without a standard video: the message and what is said', async ({
            page,
        }) => {
            await open(page, 'file', { gone: ['sourdough'] })
            await card(page).click()
            await expect(card(page)).toHaveCount(0)
            await expect(page.locator('[data-film-panel]')).toBeVisible()
            await page.getByRole('button', { name: /what is said/ }).click()
            await expect(
                page.getByText('Today we bake a sourdough.'),
            ).toBeVisible()
        })

        test('a standard video that is gone counts as none', async ({
            page,
        }) => {
            await open(page, 'file-standard', {
                gone: ['sourdough', 'morning'],
            })
            await card(page).click()
            await expect(card(page)).toContainText('A morning in the shop')
            await card(page).click()
            await expect(card(page)).toHaveCount(0)
            await expect(page.locator('[data-film-panel]')).toBeVisible()
        })

        for (const service of ['youtube', 'vimeo']) {
            test(`${service}, not answered yet: play asks first`, async ({
                page,
            }) => {
                const asked = await open(page, service, {
                    consent: 'unanswered',
                })
                await card(page).click()
                const allow = page.locator('[data-film-allow]')
                await expect(allow).toBeFocused()
                await expect(
                    page.locator('[data-film-panel] a'),
                ).toHaveAttribute('href', new RegExp(`${service}\\.com/`))
                expect(asked).toEqual([])

                await allow.click()
                await expect(dock(page).locator('iframe')).toBeVisible()
                await expect.poll(() => asked.length).toBeGreaterThan(0)
            })
        }

        test("a film file on Vimeo's own servers: play asks first, and says why", async ({
            page,
        }) => {
            const asked = await open(page, 'vimeo-file', {
                consent: 'unanswered',
            })
            await page.waitForTimeout(300)
            await card(page).click()
            const allow = page.locator('[data-film-allow]')
            await expect(allow).toBeFocused()
            // Focus lands on the button, so a screen reader hears the reason from the group around it.
            await expect(
                page.getByRole('group', { name: /set cookies/ }),
            ).toBeVisible()
            expect(asked).toEqual([])

            await allow.click()
            await playing(page)
            expect(asked.length).toBeGreaterThan(0)
        })

        test('the visitor said no: the standard video with both ways out', async ({
            page,
        }) => {
            const asked = await open(page, 'youtube-standard', {
                consent: 'no',
            })
            await expect(card(page)).toContainText('A morning in the shop')
            await expect(
                page.getByRole('status').getByRole('link'),
            ).toHaveAttribute('href', /youtube\.com\/watch/)
            await page.locator('[data-film-choice]').click()
            expect(await page.evaluate(() => window.opened)).toBe(1)
            await card(page).click()
            await playing(page)
            expect(asked).toEqual([])
        })

        test('the visitor said no and there is no standard video: the title and both ways out', async ({
            page,
        }) => {
            const asked = await open(page, 'youtube', { consent: 'no' })
            await expect(card(page)).toHaveCount(0)
            const panel = page.locator('[data-film-panel]')
            await expect(panel).toContainText('How to keep bread fresh')
            await expect(panel.getByRole('link')).toBeVisible()
            await expect(panel.locator('[data-film-choice]')).toBeVisible()
            expect(asked).toEqual([])
        })
    })
}

test('a place whose standard video is gone and that has nothing else closes up or shows its picture', async ({
    page,
}) => {
    await open(page, 'nothing-standard', { gone: ['morning'] })
    await card(page).click()
    await expect(
        page.getByRole('link', { name: 'See all videos' }),
    ).toBeVisible()
    await expect(card(page)).toHaveCount(0)
})

for (const service of ['youtube', 'vimeo']) {
    test(`${service} without a cookie tool: nothing is asked before the press, and the press is the yes`, async ({
        page,
    }) => {
        const asked = await open(page, service)
        await page.waitForTimeout(300)
        expect(asked).toEqual([])
        await card(page).click()
        await expect(dock(page).locator('iframe')).toBeVisible()
        expect(asked.length).toBeGreaterThan(0)
    })

    test(`${service} took the film down: the place says so`, async ({
        page,
    }) => {
        await open(page, service, { service: 'gone' })
        await card(page).click()
        await expect(page.locator('[data-film-panel]')).toBeVisible()
        await expect(dock(page)).toBeHidden()
        await expect(card(page)).toHaveCount(0)
    })
}

test('a service that never answers counts as not reachable', async ({
    page,
}) => {
    await open(page, 'youtube-standard', { service: 'silent' })
    await card(page).click()
    await expect(card(page)).toContainText('A morning in the shop', {
        timeout: 15_000,
    })
})

test('a choice that changes later changes the place, and a no closes the film', async ({
    page,
}) => {
    await open(page, 'youtube-standard', { consent: 'yes' })
    await expect(card(page)).toContainText('How to keep bread fresh')
    await card(page).click()
    await expect(dock(page).locator('iframe')).toBeVisible()
    await page.evaluate(() => window.decide(false))
    await expect(dock(page)).toBeHidden()
    await expect(card(page)).toContainText('A morning in the shop')
    await page.evaluate(() => window.decide(true))
    await expect(card(page)).toContainText('How to keep bread fresh')
})

test('a film from a service plays in its place after the yes, and comes back after a no', async ({
    page,
}) => {
    await open(page, 'youtube-in-place', { consent: 'unanswered' })
    await card(page).click()
    await page.locator('[data-film-allow]').click()
    await expect(page.locator('[data-film-frame] > iframe')).toBeVisible()
    await page.evaluate(() => window.decide(false))
    await expect(page.locator('iframe')).toHaveCount(0)
    await page.evaluate(() => window.decide(null))
    await expect(card(page)).toBeVisible()
})

test('a film without a picture shows its first moment, and is found missing without a press', async ({
    page,
}) => {
    await open(page, 'still')
    await expect(card(page).locator('video')).toBeVisible()
    await page.unrouteAll()
    await open(page, 'still', { gone: ['still'] })
    await expect(card(page)).toHaveCount(0)
})

test('the window becomes the corner player and plays on, by keyboard too', async ({
    page,
}) => {
    await open(page, ['file', 'youtube'])
    const first = card(page).first()
    await first.focus()
    await page.keyboard.press('Enter')
    await playing(page)
    await page.evaluate(() => {
        window.sameFilm = document.querySelector('[data-film-dock] video')
    })
    await expect(dock(page).locator('[data-film-dock-close]')).toBeFocused()

    await page.keyboard.press('Escape')
    await expect(dock(page)).toHaveAttribute('data-film-dock', 'corner')
    await expect(dock(page).locator('[data-film-dock-expand]')).toBeFocused()
    expect(
        await page.evaluate(
            () =>
                window.sameFilm ===
                    document.querySelector('[data-film-dock] video') &&
                !window.sameFilm.paused,
        ),
    ).toBe(true)
    // The page behind can be used and scrolled again.
    await page.mouse.wheel(0, 300)
    await expect
        .poll(() => page.evaluate(() => window.scrollY))
        .toBeGreaterThan(0)

    await dock(page).locator('[data-film-dock-expand]').click()
    await expect(dock(page)).toHaveAttribute('data-film-dock', 'window')
    await page.keyboard.press('Escape')
    await page.keyboard.press('Escape')
    await expect(dock(page)).toBeHidden()
    await expect(first).toBeFocused()
    expect(await page.locator('[data-film-dock] video').count()).toBe(0)
})

test("captions of the page's language are on", async ({ page }) => {
    await open(page, 'file')
    await card(page).click()
    await expect
        .poll(() =>
            page.evaluate(
                () =>
                    document.querySelector('[data-film-dock] video')
                        ?.textTracks[0]?.mode,
            ),
        )
        .toBe('showing')
})

// The window sizes capell.app's player was checked at.
for (const [width, height] of [
    [1280, 1080],
    [1440, 1600],
    [820, 1180],
    [390, 844],
    [1366, 640],
    [844, 390],
    [640, 400],
]) {
    test(`the film and its buttons fit a window of ${width} by ${height}`, async ({
        page,
    }) => {
        await page.setViewportSize({ width, height })
        await open(page, 'file')
        await card(page).click()
        await playing(page)

        const box = await page.evaluate(() => {
            const of = (selector) =>
                document.querySelector(selector).getBoundingClientRect()
            const video = of('[data-film-dock-stage] video')
            const close = of('[data-film-dock-close]')
            const backdrop = of('[data-film-dock-backdrop]')

            return {
                film: [video.left, video.top, video.right, video.bottom],
                shape: video.width / video.height,
                close: [close.left, close.top, close.right, close.bottom],
                backdrop: [backdrop.width, backdrop.height],
            }
        })
        for (const [left, top, right, bottom] of [box.film, box.close]) {
            expect(left).toBeGreaterThanOrEqual(0)
            expect(top).toBeGreaterThanOrEqual(0)
            expect(right).toBeLessThanOrEqual(width)
            expect(bottom).toBeLessThanOrEqual(height)
        }
        expect(box.shape).toBeCloseTo(16 / 9, 1)
        expect(box.backdrop).toEqual([width, height])

        await dock(page).locator('[data-film-dock-minimise]').click()
        const corner = await dock(page)
            .locator('[data-film-dock-shell]')
            .boundingBox()
        expect(corner.x).toBeGreaterThanOrEqual(0)
        expect(corner.x + corner.width).toBeLessThanOrEqual(width)
        expect(corner.y + corner.height).toBeLessThanOrEqual(height + 1)
        expect(corner.height).toBeLessThan(height)
    })
}

test('without a script the picture opens the film', async ({ browser }) => {
    const context = await browser.newContext({ javaScriptEnabled: false })
    const page = await context.newPage()
    await page.route('**/*', (route) =>
        route.fulfill({ contentType: 'text/html', body: section('youtube') }),
    )
    await page.goto('https://bakery.example.test/')
    await expect(card(page).first()).toHaveAttribute(
        'href',
        /youtube\.com\/watch/,
    )
    await context.close()
})
