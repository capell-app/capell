const { test, expect } = require('@playwright/test')

const fixture = require('../fixtures/editor-public-golden-path.json')
const { elementsPastTheEdge } = require('./support/past-the-edge')

const baseUrl = process.env.CAPELL_GOLDEN_PATH_URL

/** Same-origin admin screens linked from the open page, without addresses that act or leave. */
const adminLinks = (page, selector) =>
    page.locator(selector).evaluateAll((links) => [
        ...new Set(
            links
                .map((link) => new URL(link.href, document.baseURI))
                .filter(
                    (url) =>
                        url.origin === location.origin &&
                        url.pathname.startsWith('/admin') &&
                        !/\/(logout|export|download)/.test(url.pathname),
                )
                .map((url) => url.pathname),
        ),
    ])

test('nothing on an admin screen ends beyond the edge of a phone', async ({
    browser,
}) => {
    test.setTimeout(300_000)
    expect(baseUrl, 'CAPELL_GOLDEN_PATH_URL must be set').toBeTruthy()

    const context = await browser.newContext({
        viewport: { width: 390, height: 844 },
    })
    const page = await context.newPage()
    await page.goto(`${baseUrl}/admin/login`)
    await page.getByLabel(/email/i).first().fill(fixture.admin.email)
    await page
        .locator('input[type="password"]')
        .first()
        .fill(fixture.admin.password)
    await page.locator('button[type="submit"]').last().click()
    await page.waitForURL((url) => !url.pathname.endsWith('/admin/login'))

    // Every screen in the menu, every screen listed on Settings, and the first record of each list.
    await page.goto(`${baseUrl}/admin/settings`)
    const screens = new Set([
        '/admin/settings',
        ...(await adminLinks(page, '.fi-sidebar a[href], .fi-main a[href]')),
    ])
    const faults = {}
    const edits = []

    for (const screen of screens) {
        const response = await page.goto(baseUrl + screen)

        if (response.status() !== 200) {
            continue
        }

        await page.waitForLoadState('networkidle')
        const past = await page.evaluate(elementsPastTheEdge)

        if (past.length > 0) {
            faults[screen] = past.slice(0, 3)
        }

        const [edit] = await adminLinks(page, '.fi-main a[href$="/edit"]')

        if (edit && !screens.has(edit)) {
            screens.add(edit)
            edits.push(edit)
        }
    }

    expect(edits.length, 'No edit screen was opened').toBeGreaterThan(2)
    expect(faults).toEqual({})
})
