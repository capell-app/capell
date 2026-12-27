const { AxeBuilder } = require('@axe-core/playwright')
const { test, expect } = require('@playwright/test')

const { admin } = require('../fixtures/editor-public-golden-path.json')

// Runs on the site that scripts/run-editor-public-golden-path.sh installs.
const baseUrl = process.env.CAPELL_GOLDEN_PATH_URL

/** WCAG 2.2 at level AA, with everything it takes in from the versions before it. */
const STANDARD = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']

async function open(page, path) {
    const response = await page.goto(`${baseUrl}${path}`, {
        waitUntil: 'networkidle',
    })
    expect(response?.status(), path).toBe(200)
}

async function signIn(page) {
    await open(page, '/admin/login')
    await page.getByLabel(/email/i).first().fill(admin.email)
    await page.locator('input[type="password"]').first().fill(admin.password)
    await page.locator('button[type="submit"]').last().click()
    await page.waitForURL((url) => !url.pathname.endsWith('/login'))
    await page.waitForLoadState('networkidle')
}

// The home page the installation makes.
const homePage = '/admin/pages/1'

const screens = {
    'sign-in screen': async (page) => open(page, '/admin/login'),
    'page list': async (page) => {
        await signIn(page)
        await open(page, '/admin/pages')
    },
    'page form': async (page) => {
        await signIn(page)
        await open(page, `${homePage}/edit`)
    },
    'visual editor': async (page) => {
        await signIn(page)
        await open(page, `${homePage}/visual-editor`)
    },
    'starter home page': async (page) => open(page, '/'),
}

for (const [name, visit] of Object.entries(screens)) {
    test(`the ${name} breaks no axe rule`, async ({ browser }) => {
        test.setTimeout(120_000)
        expect(baseUrl, 'CAPELL_GOLDEN_PATH_URL must be set').toBeTruthy()
        const context = await browser.newContext()
        const page = await context.newPage()
        await visit(page)

        const { violations, passes } = await new AxeBuilder({ page })
            .withTags(STANDARD)
            .analyze()

        // An empty or broken page has no faults either.
        expect(passes.length, 'rules that found something').toBeGreaterThan(5)
        expect(
            violations.map(({ id, impact, help, nodes }) => ({
                rule: id,
                impact,
                help,
                places: nodes.length,
                first: nodes.slice(0, 3).map(({ target }) => target.join(' ')),
            })),
        ).toEqual([])
        await context.close()
    })
}
