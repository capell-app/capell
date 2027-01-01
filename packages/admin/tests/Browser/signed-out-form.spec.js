import { expect, test } from '@playwright/test'
import { readFile } from 'node:fs/promises'

// Runs on the site that scripts/run-editor-public-golden-path.sh installs.
const baseUrl = process.env.CAPELL_GOLDEN_PATH_URL
const { admin } = JSON.parse(
    await readFile(
        new URL(
            '../../../../tests/fixtures/editor-public-golden-path.json',
            import.meta.url,
        ),
        'utf8',
    ),
)

const firstOf = (list) => async (page) => {
    await page.goto(`${baseUrl}${list}`, { waitUntil: 'networkidle' })
    const link = page.locator(`main a[href*="${list}/"][href$="/edit"]`).first()
    await page.goto(await link.evaluate((element) => element.href), {
        waitUntil: 'networkidle',
    })
}

const openWindow = (page) =>
    page.locator('.fi-modal-window').filter({ visible: true })

// A form of Capell, one of an extension, and a form in a window over a list. None of them knows of the message.
const forms = {
    site: { open: firstOf('/admin/sites') },
    'widget of an extension': {
        open: firstOf('/admin/layout-builder/widgets'),
    },
    'language in a window': {
        open: async (page) => {
            await page.goto(`${baseUrl}/admin/languages`, {
                waitUntil: 'networkidle',
            })
            await page
                .locator('main table tbody')
                .getByRole('button', { name: /^English/ })
                .first()
                .click()
            await expect(openWindow(page)).toBeVisible()
        },
        within: openWindow,
    },
}

// The sign-in page takes five tries a minute, and these tests sign in more often than that.
async function signIn(page) {
    await expect(async () => {
        if (!new URL(page.url()).pathname.endsWith('/login')) return
        await page.getByLabel(/email/i).first().fill(admin.email)
        await page
            .locator('input[type="password"]')
            .first()
            .fill(admin.password)
        await page.locator('button[type="submit"]').last().click()
        await page.waitForURL((url) => !url.pathname.endsWith('/login'), {
            timeout: 10_000,
        })
    }).toPass({ intervals: [20_000], timeout: 100_000 })
}

for (const [name, { open, within = (page) => page }] of Object.entries(forms))
    test(`keeps what was typed in the form of a ${name} when the sign-in has ended`, async ({
        page,
        context,
    }) => {
        test.setTimeout(300_000)
        expect(baseUrl, 'CAPELL_GOLDEN_PATH_URL must be set').toBeTruthy()
        const asked = []
        page.on('dialog', async (dialog) => {
            asked.push(dialog.message())
            await dialog.accept()
        })
        await page.goto(`${baseUrl}/admin/login`, { waitUntil: 'networkidle' })
        await signIn(page)
        await open(page)

        const field = () => within(page).getByLabel('Name').first()
        const save = () =>
            within(page).getByRole('button', { name: /^Save/ }).first().click()
        const saved = () =>
            page
                .locator('.fi-no-notification')
                .filter({ hasText: 'Saved' })
                .first()
        const before = await field().inputValue()
        const typed = `${before} typed`
        await field().fill(typed)
        await context.clearCookies()
        await save()

        const message = page.locator('[data-capell-signed-out]')
        await expect(message).toBeVisible()
        await expect(message).toContainText('You are signed out')
        await expect(field()).toHaveValue(typed)

        const [signInTab] = await Promise.all([
            context.waitForEvent('page'),
            message.getByRole('link', { name: 'Sign in in a new tab' }).click(),
        ])
        await signInTab.waitForLoadState('networkidle')
        // The form keeps its words by itself. Doing so during the sign-in must not end that sign-in again.
        signInTab.on('request', (request) => {
            if (request.postData()?.includes('"method":"authenticate"'))
                page.evaluate(() => {
                    const form = document.querySelector('[data-typed-work]')
                    if (form) window.Alpine.$data(form).keep()
                })
        })
        await signIn(signInTab)
        await signInTab.close()
        await page.bringToFront()
        await page.evaluate(() => window.dispatchEvent(new Event('focus')))

        await expect(message).toContainText('You are signed in again')
        await expect(field()).toHaveValue(typed)
        await save()
        // The message also goes when the form keeps its words by itself, so wait until the save is done: the
        // browser rightly asks when a page is left before that.
        await expect(saved()).toBeVisible()
        await expect(message).toBeHidden()

        await open(page)
        await expect(field()).toHaveValue(typed)
        expect(asked).toEqual([])

        await field().fill(before)
        await save()
        await expect(saved()).toBeVisible()
    })
