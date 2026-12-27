import { chromium, expect, firefox, test, webkit } from '@playwright/test'
import { readFile } from 'node:fs/promises'

const source = await readFile(
    new URL(
        '../../src/Filament/Components/Forms/NameInput.php',
        import.meta.url,
    ),
    'utf8',
)
// The script that fills the title, and the one that selects it, as the field joins them.
const script = [...source.matchAll(/<<<'JS'\n(.*?)\n\s*JS\b/gs)]
    .map(([, code]) => code)
    .join('\n')

const form = `<html><body>
    <label>Name <input id="name" wire:model="data.name"></label>
    <label>Page title <input id="title" wire:model="data.translations.en.title"></label>
    <label>Notes <input id="notes" wire:model="data.notes"></label>
    <script>
        const field = (path) => document.querySelector('[wire\\\\:model="data.' + path + '"]')
        const translations = () => ({ en: { title: field('translations.en.title').value } })
        const fill = new Function('$state', '$get', '$set', ${JSON.stringify(script)})
        document.getElementById('name').addEventListener('change', (event) => fill(
            event.target.value,
            translations,
            // Livewire writes the new state to the field a moment later.
            (path, value) => queueMicrotask(() => { field(path).value = value }),
        ))
    </script>
</body></html>`

// Without a doctype no browser matches a bare :active, so the page cannot ask whether a mouse is pressed.
const pages = [
    ['', `<!doctype html>${form}`],
    [' that does not report the press', form],
]

for (const [engine, [kind, html]] of [chromium, firefox, webkit].flatMap(
    (engine) => pages.map((kind) => [engine, kind]),
)) {
    test.describe(`${engine.name()}${kind}`, () => {
        let browser
        let page
        let name
        let title

        const selected = () =>
            title.evaluate((field) =>
                field.value.slice(field.selectionStart, field.selectionEnd),
            )

        test.beforeAll(async () => {
            browser = await engine.launch()
        })
        test.afterAll(() => browser?.close())
        test.beforeEach(async () => {
            page = await browser.newPage()
            await page.setContent(html)
            name = page.getByLabel('Name', { exact: true })
            title = page.getByLabel('Page title', { exact: true })
        })
        test.afterEach(() => page.close())

        for (const [way, enter] of [
            ['a click', () => title.click()],
            [
                'a click on its label',
                () => page.getByText('Page title').click(),
            ],
            ['Tab', () => name.press('Tab')],
        ]) {
            test(`replaces the copied name after ${way}`, async () => {
                await name.click()
                await page.keyboard.type('Internal name')
                await enter()
                await expect(title).toBeFocused()
                await expect(title).toHaveValue('Internal name')

                await page.keyboard.type('Public title')
                await expect(title).toHaveValue('Public title')
            })
        }

        test('leaves the cursor alone in a title the person typed', async () => {
            await title.click()
            await page.keyboard.type('Same words')
            await name.click()
            await page.keyboard.type('Same words')
            await title.click()

            await expect.poll(selected).toBe('')
        })

        test('leaves the cursor alone on the next click', async () => {
            await name.click()
            await page.keyboard.type('Internal name')
            await title.click()
            await expect.poll(selected).toBe('Internal name')

            await title.click()
            await expect.poll(selected).toBe('')
        })
    })
}
