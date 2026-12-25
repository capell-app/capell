import { expect, test } from '@playwright/test'
import { readFile } from 'node:fs/promises'
import { fileURLToPath } from 'node:url'

// The editor itself is Filament's, from the installed PHP packages: this checkout's own, or
// those of the site that scripts/run-editor-public-golden-path.sh installs.
// RichEditorStoredHtmlTest.php proves that opening the stored HTML in the fixture gives its
// document, and that saving the edited document gives the stored HTML with one word changed.
const vendor =
    process.env.CAPELL_CONSUMER_VENDOR ??
    fileURLToPath(new URL('../../../../vendor', import.meta.url))
const read = (path) => readFile(new URL(path, import.meta.url), 'utf8')
const [editorSource, pluginSource, fixture] = await Promise.all([
    readFile(`${vendor}/filament/forms/dist/components/rich-editor.js`, 'utf8'),
    read(
        '../../publishes/build/js/filament/rich-content-plugins/stored-html.js',
    ),
    read('../Fixtures/stored-html-documents.json').then(JSON.parse),
])
const pageAddress = 'http://editor.test/'

async function openEditor(page, document) {
    const complaints = []
    page.on('pageerror', (error) => complaints.push(error.message))
    page.on('console', (message) => {
        if (['error', 'warning'].includes(message.type())) {
            complaints.push(message.text())
        }
    })
    await page.route(`${pageAddress}**`, (route) => {
        const { pathname } = new URL(route.request().url())
        const script = {
            '/editor.js': editorSource,
            '/stored.js': pluginSource,
        }

        return script[pathname]
            ? route.fulfill({
                  contentType: 'text/javascript',
                  body: script[pathname],
              })
            : route.fulfill({
                  contentType: 'text/html',
                  body: '<!doctype html><meta charset="utf-8"><div id="field"><div id="editor"></div></div>',
              })
    })
    await page.goto(pageAddress)
    await page.evaluate(async (state) => {
        window.Alpine = {
            debounce: (callback) => callback,
            raw: (value) => value,
        }
        const { default: richEditor } = await import('/editor.js')
        const component = Object.assign(
            richEditor({
                acceptedFileTypes: [],
                activePanel: null,
                canAttachFiles: false,
                extensions: ['/stored.js'],
                floatingToolbars: {},
                isDisabled: false,
                key: 'content',
                linkProtocols: [],
                livewireId: 'one',
                mergeTags: {},
                mentions: [],
                state,
                statePath: 'data.content',
                textColors: {},
            }),
            {
                $el: window.document.querySelector('#field'),
                $refs: { editor: window.document.querySelector('#editor') },
                $dispatch: () => {},
                $nextTick: (callback) => callback(),
                $watch: () => {},
                $wire: {},
            },
        )
        window.component = component
        await component.init()
    }, document)

    return complaints
}

/** A document without its empty settings, as EditPage compares what the browser sends back. */
const filled = (document) =>
    JSON.parse(
        JSON.stringify(document, (key, value) =>
            value === null || (key === 'attrs' && !hasSettings(value))
                ? undefined
                : value,
        ),
    )
const hasSettings = (attributes) =>
    Object.values(attributes).some((value) => value !== null)
const savedState = async (page) =>
    filled(await page.evaluate(() => window.component.state))

for (const [name, piece] of Object.entries(fixture)) {
    test(`a click and typing change only the word clicked: ${name}`, async ({
        page,
    }) => {
        const complaints = await openEditor(page, piece.document)
        const word = page
            .locator('#editor')
            .getByText(piece.from, { exact: true })

        // Opening alone changes nothing, so nobody is told of a change they did not make.
        expect(await page.evaluate(() => window.component.state)).toEqual(
            piece.document,
        )

        // After a save the editor sends the whole text back. That must read as the same text.
        expect(
            filled(
                await page.evaluate(() =>
                    window.component.getEditor().getJSON(),
                ),
            ),
        ).toEqual(filled(piece.document))

        const answer = page.locator('#editor [data-type="details"] > button')
        if (await answer.count()) {
            await answer.click()
        }

        await word.click({ clickCount: 3 })
        await page.keyboard.type(piece.to)

        await expect.poll(() => savedState(page)).toEqual(filled(piece.edited))

        await page.keyboard.press('ControlOrMeta+z')
        await expect(page.locator('#editor')).not.toContainText(piece.to)
        expect(complaints).toEqual([])
    })
}

test('pasted words land in the cell that was clicked', async ({ page }) => {
    const piece = fixture.table
    const complaints = await openEditor(page, piece.document)

    await page.locator('#editor').getByText(piece.from, { exact: true }).click()
    await page.evaluate(() => {
        const clipboardData = new DataTransfer()
        clipboardData.setData('text/plain', '/kg')
        document.activeElement.dispatchEvent(
            new ClipboardEvent('paste', { clipboardData, bubbles: true }),
        )
    })

    await expect(page.locator('#editor td').last()).toContainText('/kg')
    await expect(page.locator('#editor h3')).toHaveText('Bread')
    expect(complaints).toEqual([])
})
