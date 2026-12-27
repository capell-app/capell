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

/** On a page that is not live it is behind the arrow of Publish. Returns once the server answered. */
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
}

test('a picture taken out of a page is kept without any typing, and not once it was saved', async ({
    page,
}) => {
    test.setTimeout(180_000)
    page.setDefaultTimeout(30_000)
    expect(baseUrl, 'CAPELL_GOLDEN_PATH_URL must be set').toBeTruthy()

    let questions = 0
    page.on('dialog', async (dialog) => {
        questions++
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
    await page
        .getByRole('button', { name: 'Save draft', exact: true })
        .last()
        .click()
    await page.waitForURL(/\/admin\/pages\/\d+\/edit/)
    await ready(page)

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
        await page.reload()
        await ready(page)
        await expect(remove).toBeVisible()
    }
    const offer = page.getByText('You have unsaved changes from')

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
    questions = 0
    await page.reload()
    await ready(page)
    expect(questions).toBe(0)
    await expect(offer).toHaveCount(0)

    // Left without saving.
    await addPicture()
    questions = 0
    const kept = page.waitForResponse((response) =>
        isAutosave(response.request()),
    )
    await remove.click()
    await expect(remove).toHaveCount(0)
    expect((await kept).ok()).toBe(true)

    await page.reload()
    await ready(page)
    expect(questions).toBe(1)
    await expect(offer).toBeVisible()
})
