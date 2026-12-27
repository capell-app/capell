import { expect, test } from '@playwright/test'
import { readFile } from 'node:fs/promises'

const picker = await readFile(
    new URL(
        '../../src/Filament/Components/Forms/ImageSourcePicker.php',
        import.meta.url,
    ),
    'utf8',
)
// What the Change button does in the browser, as it is shipped.
const openFileBox = picker.match(/OPEN_FILE_BOX = <<<'JS'\n(.+?)\n\s*JS;/s)?.[1]

const box = (name, style = '') =>
    `<div class="filepond--root" style="${style}"><label>Stored picture</label><input type="file" name="${name}"></div>`

test('Change opens the file box of its own picture', async ({ page }) => {
    // Bug caught: Change only showed the choice of sources. A box that holds a picture says nothing about browsing.
    await page.setContent(`
        <div data-image-source-picker>${box('other-picture')}</div>
        <div data-image-source-picker>
            ${box('source-not-chosen', 'display: none')}
            ${box('this-picture')}
            <button>Change</button>
        </div>
        <div data-image-source-picker><button>Change a link</button></div>
    `)
    await page.evaluate((expression) => {
        for (const button of document.querySelectorAll('button'))
            button.addEventListener('click', () =>
                new Function('$el', expression)(button),
            )
    }, openFileBox)

    const opened = page.waitForEvent('filechooser')
    await page.getByRole('button', { name: 'Change', exact: true }).click()
    expect(await (await opened).element().getAttribute('name')).toBe(
        'this-picture',
    )

    // A picture that is only a link has no file box, and the click is no error.
    const errors = []
    page.on('pageerror', (error) => errors.push(error.message))
    await page.getByRole('button', { name: 'Change a link' }).click()
    expect(errors).toEqual([])
})

test('Change waits for an upload box that is still loading', async ({
    page,
}) => {
    // Bug caught: a click before the upload box had loaded opened nothing, and Change was gone.
    await page.setContent(`
        <div data-image-source-picker>
            <div x-load><input type="file" name="still-loading"></div>
            <button>Change</button>
        </div>
    `)
    await page.evaluate(
        ({ expression, loaded }) => {
            const button = document.querySelector('button')
            button.addEventListener('click', () => {
                new Function('$el', expression)(button)
                // The answer from the server takes Change away while the box still loads.
                button.remove()
                setTimeout(() => {
                    document.querySelector('[x-load]').innerHTML = loaded
                }, 400)
            })
        },
        { expression: openFileBox, loaded: box('this-picture') },
    )

    const opened = page.waitForEvent('filechooser', { timeout: 3000 })
    await page.getByRole('button', { name: 'Change' }).click()
    expect(await (await opened).element().getAttribute('name')).toBe(
        'this-picture',
    )
})
