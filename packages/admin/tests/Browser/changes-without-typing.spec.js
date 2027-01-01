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

const isAutosave = (request) =>
    request.method() === 'POST' &&
    (request.postData() ?? '').includes('"autosave"')

/** Opens or reloads an editor and returns once its script runs. */
async function ready(page) {
    await page.waitForFunction(
        () =>
            document.querySelector('[data-page-editor-autosave]')?._x_dataStack,
    )
}

async function signIn(page) {
    await page.goto(`${baseUrl}/admin/login`, { waitUntil: 'networkidle' })
    await page.getByLabel(/email/i).first().fill(admin.email)
    await page.locator('input[type="password"]').first().fill(admin.password)
    await page.locator('button[type="submit"]').last().click()
    await page.waitForURL((url) => !url.pathname.endsWith('/login'))
}

/** On a page that is not live it is behind the arrow of Publish. Returns once the page says it was saved. */
async function saveDraft(page) {
    const saved = page.waitForResponse((response) =>
        (response.request().postData() ?? '').includes('saveDraft'),
    )
    await page
        .locator('.fi-header-actions-ctn')
        .getByRole('button', { name: 'More', exact: true })
        .click()
    await page
        .getByRole('menuitem', { name: 'Save draft', exact: true })
        .click()
    expect((await saved).ok()).toBe(true)
    await expect(page.getByText('Draft saved.')).toBeVisible()
}

/** What one request asks of the server, in the order the server does it. */
function callsOf(request) {
    if (request.method() !== 'POST') {
        return []
    }

    try {
        return JSON.parse(request.postData() ?? '').components.flatMap(
            ({ calls }) =>
                calls.map(({ method, params }) =>
                    method === 'mountAction' ? params[0] : method,
                ),
        )
    } catch {
        return []
    }
}

/** Creates a page with a name of its own, and returns what the tests do with it. */
async function newPage(page) {
    test.setTimeout(180_000)
    page.setDefaultTimeout(30_000)
    expect(baseUrl, 'CAPELL_GOLDEN_PATH_URL must be set').toBeTruthy()

    const asked = { questions: 0 }
    page.on('dialog', async (dialog) => {
        asked.questions++
        await dialog.accept()
    })
    await signIn(page)

    await page.goto(`${baseUrl}/admin/pages/create`, {
        waitUntil: 'networkidle',
    })
    const name = `Harbour picture ${Date.now()}`
    await page.locator('input[id="form.name"]').first().fill(name)
    await page.getByLabel('Page title', { exact: true }).first().click()
    await page.keyboard.insertText(name)
    // Publish is the one button; Save draft stands behind its arrow.
    await page
        .locator('.fi-header-actions-ctn')
        .getByRole('button', { name: 'More', exact: true })
        .click()
    await page
        .getByRole('menuitem', { name: 'Save draft', exact: true })
        .click()
    await page.waitForURL(/\/admin\/pages\/\d+\/edit/)
    await ready(page)

    const offer = page.getByText('You have unsaved work from')
    const browserOffer = page.getByText('You have unsaved work in this browser')
    const reopenWithoutOffer = async () => {
        asked.questions = 0
        await page.reload()
        await ready(page)
        expect(asked.questions).toBe(0)
        await expect(page.getByLabel('Page title').first()).toBeVisible()
        await expect(offer).toHaveCount(0)
        await expect(browserOffer).toBeHidden()
    }

    const remove = page.getByRole('button', { name: 'Remove', exact: true })
    const addPicture = async () => {
        // The text box has a button of the same name.
        await page
            .locator('button:not(.fi-fo-rich-editor button)')
            .filter({ hasText: /^\s*Add image\s*$/ })
            .first()
            .click()
        await page.getByLabel('Add image from').selectOption('url')
        await page.getByLabel('Image URL').fill('/harbour.jpg')
        await saveDraft(page)
        await reopenWithoutOffer()
        await expect(remove).toBeVisible()
    }

    return { addPicture, asked, offer, remove, reopenWithoutOffer }
}

test('a picture taken out of a page is kept without any typing, and not once it was saved, whichever runs first', async ({
    page,
}) => {
    const { addPicture, asked, offer, remove, reopenWithoutOffer } =
        await newPage(page)

    // Nothing was changed since the page was created.
    await reopenWithoutOffer()

    // Saved at once: what is in the page is not kept beside it a few seconds later.
    await addPicture()
    let autosaves = 0
    const count = (request) => isAutosave(request) && autosaves++
    await remove.click()
    await expect(remove).toHaveCount(0)
    await saveDraft(page)
    page.on('request', count)
    await page.waitForTimeout(4000)
    page.off('request', count)
    expect(autosaves).toBe(0)
    await reopenWithoutOffer()

    // The menu closes as Save draft is pressed, so the focus leaves it and the autosave goes out right behind the save,
    // in the same request. The server saves first and keeps the words after that.
    await addPicture()
    await remove.click()
    await expect(remove).toHaveCount(0)
    await page
        .locator('.fi-header-actions-ctn')
        .getByRole('button', { name: 'More', exact: true })
        .click()
    const both = page.waitForResponse((response) =>
        callsOf(response.request()).includes('saveDraft'),
    )
    await page
        .getByRole('menuitem', { name: 'Save draft', exact: true })
        .evaluate((item) => {
            item.click()
            item.dispatchEvent(new FocusEvent('focusout', { bubbles: true }))
        })
    const order = callsOf((await both).request())
    expect(order.indexOf('autosave')).toBeGreaterThan(
        order.indexOf('saveDraft'),
    )
    await expect(page.getByText('Draft saved.')).toBeVisible()
    await reopenWithoutOffer()

    // The other way round: the autosave is still being answered when Save draft is pressed.
    await addPicture()
    const slowAutosave = async (route) => {
        if (callsOf(route.request()).includes('autosave')) {
            await new Promise((resolve) => setTimeout(resolve, 2000))
        }

        await route.continue()
    }
    await page.route(/livewire.*update/, slowAutosave)
    const sent = page.waitForRequest((request) =>
        callsOf(request).includes('autosave'),
    )
    await remove.click()
    await expect(remove).toHaveCount(0)
    await sent
    await saveDraft(page)
    await page.unroute(/livewire.*update/, slowAutosave)
    await reopenWithoutOffer()

    // Left without saving.
    await addPicture()
    asked.questions = 0
    const kept = page.waitForResponse((response) =>
        isAutosave(response.request()),
    )
    await remove.click()
    await expect(remove).toHaveCount(0)
    expect((await kept).ok()).toBe(true)

    await page.reload()
    await ready(page)
    expect(asked.questions).toBe(1)
    await expect(offer).toBeVisible()
})

test('a picture taken out after words were kept is kept too', async ({
    page,
}) => {
    const { addPicture, remove, reopenWithoutOffer } = await newPage(page)
    // The message that the page was created goes, so the next one is about the picture.
    await reopenWithoutOffer()
    await addPicture()

    const autosaved = () =>
        page.waitForResponse((response) => isAutosave(response.request()))
    const wordsKept = autosaved()
    const title = page.getByLabel('Page title', { exact: true }).first()
    await title.click()
    await page.keyboard.press('End')
    await page.keyboard.insertText(' at dusk')
    expect((await wordsKept).ok()).toBe(true)
    await remove.click()
    await expect(remove).toHaveCount(0)
    // Leaving the title sent its words once more. Only what is asked from here on has the picture taken out.
    expect((await autosaved()).ok()).toBe(true)

    await page.reload()
    await ready(page)
    await expect(remove).toBeVisible()
    await page
        .locator('[data-unsaved-changes]')
        .getByRole('button', { name: 'Continue', exact: true })
        .click()
    await expect(title).toHaveValue(/ at dusk$/)
    await expect(remove).toHaveCount(0)
})
