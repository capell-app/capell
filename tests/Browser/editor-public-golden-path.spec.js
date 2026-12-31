const { execFileSync } = require('node:child_process')
const path = require('node:path')

const { test, expect } = require('@playwright/test')

const fixture = require('../fixtures/editor-public-golden-path.json')
const { JourneyDiagnostics } = require('./support/failure-evidence')
const {
    expectDraftIsPrivate,
    expectPublicPage,
    expectSafePublicHtml,
} = require('./support/public-output')

const baseUrl = process.env.CAPELL_GOLDEN_PATH_URL
const artifactDir =
    process.env.CAPELL_GOLDEN_PATH_ARTIFACT_DIR ??
    path.resolve('test-results/editor-public-golden-path')

/** With a real queue the stored page goes when the worker gets to it. Without one there is nothing to wait for. */
const waitForQueue = () => {
    const script = process.env.CAPELL_GOLDEN_PATH_WAIT_FOR_QUEUE

    if (script) {
        execFileSync('php', [script], { stdio: 'inherit', timeout: 90_000 })
    }
}

test.describe('editor to anonymous golden path', () => {
    let diagnostics

    test.afterEach(async ({ browser }, testInfo) => {
        void browser

        if (testInfo.status !== testInfo.expectedStatus && diagnostics) {
            await diagnostics.captureFailure(testInfo)
        }
    })

    test('installs, authors, caches, invalidates, restores, and rechecks anonymously', async ({
        browser,
    }) => {
        test.setTimeout(300_000)
        expect(baseUrl, 'CAPELL_GOLDEN_PATH_URL must be set').toBeTruthy()

        const admin = fixture.admin
        const pageFixture = fixture.page
        const publicPath = `/${pageFixture.slug}`
        const publicUrl = new URL(publicPath, baseUrl).toString()
        const forbiddenValues = [
            admin.name,
            admin.email,
            admin.password,
            pageFixture.internalName,
        ]

        diagnostics = new JourneyDiagnostics({
            artifactDir,
            secretValues: forbiddenValues,
        })
        const allowStylesheetRecovery = (page) =>
            diagnostics.allowResponse({
                page,
                pathname: '/resources/css/app.css',
                status: 404,
                repeat: true,
                allowRequestAbort: true,
            })

        const adminContext = await browser.newContext()
        const adminPage = await adminContext.newPage()
        adminPage.setDefaultTimeout(30_000)
        adminPage.setDefaultNavigationTimeout(60_000)
        diagnostics.registerPage(adminPage, 'admin')

        await diagnostics.step('sign in', async () => {
            const response = await adminPage.goto(`${baseUrl}/admin/login`, {
                waitUntil: 'domcontentloaded',
            })

            expect(response?.status()).toBe(200)
            // Before Livewire listens, a click on the button only loads the sign-in page again.
            await adminPage.waitForFunction(
                () => (window.Livewire?.all?.() ?? []).length > 0,
            )
            await adminPage.getByLabel(/email/i).first().fill(admin.email)
            await adminPage
                .locator('input[type="password"]')
                .first()
                .fill(admin.password)
            await adminPage.locator('button[type="submit"]').last().click()
            // Signing in to a site nobody has set up opens guided setup. Its form fetches
            // more scripts after the page has loaded, so let them arrive: going on to
            // another page sooner cuts them off.
            await adminPage.waitForURL((url) => url.pathname === '/admin/setup')
            await expect(
                adminPage.getByRole('heading', {
                    name: 'Set up your site',
                    exact: true,
                }),
            ).toBeVisible()
            await adminPage.waitForLoadState('networkidle')
            diagnostics.assertHealthy('sign in')
        })

        let pageId
        let editPath

        await diagnostics.step('create draft', async () => {
            await adminPage.goto(`${baseUrl}/admin/pages/create`, {
                waitUntil: 'domcontentloaded',
            })
            const nameInput = adminPage.locator('input[id="form.name"]').first()
            // The form keeps a recovery copy a moment after the last change, and leaving
            // a changed field counts as one. Let the copy with the title finish before
            // saving, or the redirect cuts it off.
            const recoverySaved = adminPage.waitForResponse(
                (response) =>
                    /^\/livewire-[a-z0-9-]+\/update$/i.test(
                        new URL(response.url()).pathname,
                    ) &&
                    (response.request().postData() ?? '').includes(
                        pageFixture.draftTitle,
                    ),
            )
            const titleInput = adminPage
                .getByLabel('Page title', { exact: true })
                .first()
            // A pause while writing the name, longer than the form waits before it keeps
            // a copy, must not leave half of the name in the title. Nor may a copy that is
            // still due from a change in the field before.
            await adminPage.waitForLoadState('networkidle')
            const [firstWord] = pageFixture.internalName.split(' ')
            await adminPage.locator('#form').dispatchEvent('change')
            await nameInput.fill(firstWord)
            await adminPage.waitForTimeout(1500)
            await expect(titleInput).toHaveValue('')
            await nameInput.pressSequentially(
                pageFixture.internalName.slice(firstWord.length),
            )
            // Leaving the name copies it into the empty title and selects it. Click and
            // paste as a person does: their own title must replace the copy, not follow it.
            await titleInput.click()
            await expect
                .poll(() =>
                    titleInput.evaluate((field) =>
                        field.value.slice(
                            field.selectionStart,
                            field.selectionEnd,
                        ),
                    ),
                )
                .toBe(pageFixture.internalName)
            await adminPage.keyboard.insertText(pageFixture.draftTitle)
            await titleInput.blur()
            await expect(titleInput).toHaveValue(pageFixture.draftTitle)
            await expect(nameInput).toHaveValue(pageFixture.internalName)
            expect((await recoverySaved).ok()).toBe(true)
            diagnostics.allowLivewireRedirectOnce({
                page: adminPage,
                destinationPathname: /^\/admin\/pages\/\d+\/edit$/,
            })
            // Publish is the one button; Save draft stands behind its arrow.
            await adminPage
                .locator('.fi-header-actions-ctn')
                .getByRole('button', { name: 'More', exact: true })
                .click()
            await adminPage
                .getByRole('menuitem', { name: 'Save draft', exact: true })
                .click()
            await adminPage.waitForURL(/\/admin\/pages\/\d+\/edit/)

            const match = new URL(adminPage.url()).pathname.match(
                /^\/admin\/pages\/(\d+)\/edit$/,
            )
            expect(
                match,
                'draft redirect must expose the page record id',
            ).not.toBeNull()
            pageId = match[1]
            editPath = `/admin/pages/${pageId}/edit`
            forbiddenValues.push(editPath)
            diagnostics.assertHealthy('create draft')
        })

        let anonymousContext = await browser.newContext()
        let anonymousPage = await anonymousContext.newPage()
        diagnostics.registerPage(anonymousPage, 'anonymous')

        await diagnostics.step('draft stays private', async () => {
            diagnostics.allowResponseOnce({
                page: anonymousPage,
                pathname: publicPath,
                status: 404,
            })
            allowStylesheetRecovery(anonymousPage)
            const response = await anonymousPage.goto(publicUrl, {
                waitUntil: 'domcontentloaded',
            })

            await expectDraftIsPrivate({
                page: anonymousPage,
                response,
                title: pageFixture.draftTitle,
                forbiddenValues,
            })
            diagnostics.assertHealthy('draft public checkpoint')
        })
        await anonymousContext.close()

        await diagnostics.step('publish', async () => {
            await adminPage
                .getByRole('button', { name: 'Publish', exact: true })
                .click()
            await adminPage
                .getByRole('dialog')
                .getByRole('button', { name: 'Publish', exact: true })
                .click()
            await expect(
                adminPage
                    .getByText('Saved. Visitors see your changes now.', {
                        exact: true,
                    })
                    .last(),
            ).toBeVisible()
            diagnostics.assertHealthy('publish')
        })

        await diagnostics.step('cached anonymous delivery', async () => {
            waitForQueue()
            anonymousContext = await browser.newContext()
            anonymousPage = await anonymousContext.newPage()
            diagnostics.registerPage(anonymousPage, 'anonymous-published')
            allowStylesheetRecovery(anonymousPage)
            const missResponse = await anonymousPage.goto(publicUrl, {
                waitUntil: 'domcontentloaded',
            })
            await expectPublicPage({
                page: anonymousPage,
                response: missResponse,
                title: pageFixture.draftTitle,
                cache: 'MISS',
                forbiddenValues,
            })
            diagnostics.assertHealthy('published MISS checkpoint')

            // Another visitor, whose browser has no copy of its own to answer with.
            anonymousContext = await browser.newContext()
            anonymousPage = await anonymousContext.newPage()
            diagnostics.registerPage(anonymousPage, 'anonymous-published-again')
            allowStylesheetRecovery(anonymousPage)
            const hitResponse = await anonymousPage.goto(publicUrl, {
                waitUntil: 'domcontentloaded',
            })
            await expectPublicPage({
                page: anonymousPage,
                response: hitResponse,
                title: pageFixture.draftTitle,
                cache: 'HIT',
                forbiddenValues,
            })
            diagnostics.assertHealthy('published HIT checkpoint')
        })

        await diagnostics.step('republish changed content', async () => {
            await adminPage.bringToFront()
            // Publishing says the same words. While that message is still there, it would pass for the
            // one of this save, and the next step would begin before the save is answered.
            await expect(
                adminPage
                    .locator('.fi-no-notification')
                    .getByText('Saved. Visitors see your changes now.', {
                        exact: true,
                    }),
            ).toHaveCount(0, { timeout: 20_000 })
            await adminPage
                .getByLabel('Page title', { exact: true })
                .first()
                .fill(pageFixture.republishedTitle)
            await adminPage
                .getByRole('button', { name: 'Save', exact: true })
                .click()
            await expect(
                adminPage
                    .locator('.fi-no-notification')
                    .getByText('Saved. Visitors see your changes now.', {
                        exact: true,
                    })
                    .last(),
            ).toBeVisible()
            diagnostics.assertHealthy('republish')
        })

        await diagnostics.step('publish again at once', async () => {
            // A busy server: the notifications are still waiting for an earlier answer when the
            // message above closes and the next one is ready, so both travel in one request.
            const updates = /\/livewire-[a-z0-9-]+\/update$/i
            let letGo
            const isFree = new Promise((resolve) => (letGo = resolve))
            await adminPage.route(updates, async (route) => {
                const { components } = route.request().postDataJSON()
                const calls = JSON.stringify(components.map((c) => c.calls))

                if (calls.includes('an-earlier-message')) {
                    await isFree
                }

                await route.continue()
            })
            const isWaiting = adminPage.waitForRequest((request) =>
                (request.postData() ?? '').includes('an-earlier-message'),
            )
            await adminPage.evaluate(() => {
                const heard = (name, matches = () => true) =>
                    new Promise((resolve) =>
                        window.addEventListener(
                            name,
                            (event) => matches(event) && resolve(),
                        ),
                    )
                window.closedAndSaved = Promise.all([
                    heard(
                        'notificationsClosed',
                        ({ detail }) =>
                            !detail.ids.includes('an-earlier-message'),
                    ),
                    heard('page-editor-saved'),
                ])
                window.dispatchEvent(
                    new CustomEvent('notificationsClosed', {
                        detail: { ids: ['an-earlier-message'] },
                    }),
                )
            })
            await isWaiting

            await adminPage
                .locator('input[id="form.name"]')
                .first()
                .fill(`${pageFixture.internalName} again`)
            // The messages lie over the button for a moment, so publish from the keyboard.
            await adminPage.keyboard.press('ControlOrMeta+s')
            await adminPage.evaluate(async () => {
                await window.closedAndSaved
                // The next message is asked for right after the save.
                await new Promise((resolve) => setTimeout(resolve, 250))
            })
            const answered = adminPage.waitForResponse((response) =>
                (response.request().postData() ?? '').includes(
                    'pullNotifications',
                ),
            )
            letGo()
            await answered
            await expect(
                adminPage
                    .locator('.fi-no-notification')
                    .getByText('Saved. Visitors see your changes now.', {
                        exact: true,
                    })
                    .last(),
            ).toBeVisible()
            await adminPage.unroute(updates)
            diagnostics.assertHealthy('publish again at once')
        })

        await diagnostics.step(
            'republish invalidates cached delivery',
            async () => {
                await anonymousContext.close()
                waitForQueue()
                anonymousContext = await browser.newContext()
                anonymousPage = await anonymousContext.newPage()
                diagnostics.registerPage(anonymousPage, 'anonymous-republished')
                allowStylesheetRecovery(anonymousPage)
                const missResponse = await anonymousPage.goto(publicUrl, {
                    waitUntil: 'domcontentloaded',
                })
                await expectPublicPage({
                    page: anonymousPage,
                    response: missResponse,
                    title: pageFixture.republishedTitle,
                    absentTitles: [pageFixture.draftTitle],
                    cache: 'MISS',
                    forbiddenValues,
                })
                diagnostics.assertHealthy('republish MISS checkpoint')

                // Another visitor, whose browser has no copy of its own to answer with.
                anonymousContext = await browser.newContext()
                anonymousPage = await anonymousContext.newPage()
                diagnostics.registerPage(
                    anonymousPage,
                    'anonymous-republished-again',
                )
                allowStylesheetRecovery(anonymousPage)
                const hitResponse = await anonymousPage.goto(publicUrl, {
                    waitUntil: 'domcontentloaded',
                })
                await expectPublicPage({
                    page: anonymousPage,
                    response: hitResponse,
                    title: pageFixture.republishedTitle,
                    absentTitles: [pageFixture.draftTitle],
                    cache: 'HIT',
                    forbiddenValues,
                })
                diagnostics.assertHealthy('republish HIT checkpoint')
            },
        )

        await diagnostics.step('restore original revision', async () => {
            await adminPage.bringToFront()
            // Restoring reloads the editor, whatever checks it has in flight.
            diagnostics.allowEditorReloadOnce({ page: adminPage })
            // Version history opens from the link in the publish panel.
            await adminPage.locator('[data-version-history-link]').click()
            // The same window lists the page's activity below its versions.
            const versions = adminPage
                .getByRole('dialog', { name: 'History' })
                .getByRole('table', { name: 'Versions' })
            await expect(versions).toBeVisible()
            const rollbackActions = versions.getByRole('button', {
                name: 'Restore',
                exact: true,
            })

            // The oldest complete revision is the intentionally private draft.
            // Restore the next-oldest row: the first snapshot recorded by the
            // publish action, which keeps the original content publicly visible.
            await expect
                .poll(() => rollbackActions.count())
                .toBeGreaterThanOrEqual(2)
            const rollbackActionCount = await rollbackActions.count()
            await rollbackActions.nth(rollbackActionCount - 2).click()
            await expect(
                adminPage.getByRole('heading', {
                    name: /Restore version \d+/,
                }),
            ).toBeVisible()
            await adminPage
                .getByRole('button', {
                    name: 'Restore this version',
                    exact: true,
                })
                .click()
            await expect(
                adminPage
                    .getByText('The page was restored.', { exact: true })
                    .last(),
            ).toBeVisible()
            await expect(
                adminPage.getByLabel('Page title', { exact: true }).first(),
            ).toHaveValue(pageFixture.draftTitle)
            diagnostics.assertHealthy('revision restore')
        })

        await diagnostics.step(
            'restore invalidates cached delivery',
            async () => {
                await anonymousContext.close()
                waitForQueue()
                anonymousContext = await browser.newContext()
                anonymousPage = await anonymousContext.newPage()
                diagnostics.registerPage(anonymousPage, 'anonymous-restored')
                allowStylesheetRecovery(anonymousPage)
                const missResponse = await anonymousPage.goto(publicUrl, {
                    waitUntil: 'domcontentloaded',
                })
                await expectPublicPage({
                    page: anonymousPage,
                    response: missResponse,
                    title: pageFixture.draftTitle,
                    absentTitles: [pageFixture.republishedTitle],
                    cache: 'MISS',
                    forbiddenValues,
                })
                diagnostics.assertHealthy('restore MISS checkpoint')
            },
        )

        await diagnostics.step('sign out', async () => {
            await adminPage.bringToFront()
            await adminPage.locator('.fi-user-menu-trigger').click()
            await adminPage
                .getByRole('menuitem', { name: 'Sign out', exact: true })
                .click()
            await adminPage.waitForURL(/\/admin\/login$/)
            diagnostics.assertHealthy('sign out')
        })

        await diagnostics.step('fresh anonymous recheck', async () => {
            const finalContext = await browser.newContext()
            const finalPage = await finalContext.newPage()
            diagnostics.registerPage(finalPage, 'final-anonymous')
            allowStylesheetRecovery(finalPage)
            const response = await finalPage.goto(publicUrl, {
                waitUntil: 'domcontentloaded',
            })

            await expectPublicPage({
                page: finalPage,
                response,
                title: pageFixture.draftTitle,
                absentTitles: [pageFixture.republishedTitle],
                cache: 'HIT',
                forbiddenValues,
            })
            diagnostics.assertHealthy('fresh anonymous checkpoint')
        })
    })
})
