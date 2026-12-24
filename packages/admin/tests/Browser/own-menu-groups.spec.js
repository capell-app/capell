import { expect, test } from '@playwright/test'
import { readFile } from 'node:fs/promises'

const view = await readFile(
    new URL(
        '../../resources/views/components/own-groups-initial-state.blade.php',
        import.meta.url,
    ),
    'utf8',
)
const script = view.slice(view.indexOf('(() => {'), view.indexOf('</script>'))

const origin = 'http://localhost:4173'
const closedKey = 'filament:sidebar:collapsed_groups'

// The list as Filament draws it, and its script that writes the closed groups when the browser has no list yet.
const menu = (openScreensGroup) => `<!doctype html><html><body><nav>
    ${['Website', 'Settings', 'Boat hire', 'Staff']
        .map(
            (label) => `<li
                class="fi-sidebar-group ${label === openScreensGroup ? 'fi-active' : ''}"
                data-group-label="${label}"
                ${['Boat hire', 'Staff'].includes(label) ? 'data-capell-own-group' : ''}
            ><ul class="fi-sidebar-group-items"><li>${label} screen</li></ul></li>`,
        )
        .join('')}
    <script>
        if (localStorage.getItem('${closedKey}') === null) {
            localStorage.setItem('${closedKey}', JSON.stringify(['Settings', 'Boat hire', 'Staff']))
        }
        document.querySelectorAll('.fi-sidebar-group').forEach((group) => {
            if (JSON.parse(localStorage.getItem('${closedKey}')).includes(group.dataset.groupLabel)) {
                group.querySelector('ul').style.display = 'none'
            }
        })
    </script>
    <script>${script}</script>
</nav></body></html>`

let openScreensGroup

/** Opens a screen and returns the groups that show their links, checked against the list kept in the browser. */
async function openGroups(page, group = 'Website') {
    openScreensGroup = group
    await page.goto(`${origin}/admin`)

    const shown = await page
        .locator('.fi-sidebar-group:has(ul:visible)')
        .evaluateAll((groups) => groups.map((el) => el.dataset.groupLabel))
    const closed = await page.evaluate(
        (key) => JSON.parse(localStorage.getItem(key)),
        closedKey,
    )

    expect(shown.filter((label) => closed.includes(label))).toEqual([])
    expect(new Set([...shown, ...closed]).size).toBe(4)

    return shown
}

/** What a click on a group's heading leaves behind. */
const keepClosed = (page, labels) =>
    page.evaluate(
        ([key, value]) => localStorage.setItem(key, JSON.stringify(value)),
        [closedKey, labels],
    )

test.beforeEach(async ({ page }) => {
    await page.route(`${origin}/**`, (route) =>
        route.fulfill({
            contentType: 'text/html',
            body:
                new URL(route.request().url()).pathname === '/admin'
                    ? menu(openScreensGroup)
                    : '<!doctype html>',
        }),
    )
    await page.goto(`${origin}/blank`)
})

test('new groups start closed in a browser that kept its list before they existed', async ({
    page,
}) => {
    // This person had opened Settings themselves, so the older list is empty.
    await keepClosed(page, [])

    expect(await openGroups(page)).toEqual(['Website', 'Settings'])
    expect(await openGroups(page)).toEqual(['Website', 'Settings'])
})

test('a group somebody opened stays open, and one they closed stays closed', async ({
    page,
}) => {
    expect(await openGroups(page)).toEqual(['Website'])

    await keepClosed(page, ['Settings', 'Staff'])

    expect(await openGroups(page)).toEqual(['Website', 'Boat hire'])
})

test('the group of the open screen is open', async ({ page }) => {
    expect(await openGroups(page, 'Staff')).toEqual(['Website', 'Staff'])

    await keepClosed(page, ['Settings', 'Boat hire', 'Staff'])

    expect(await openGroups(page, 'Staff')).toEqual(['Website', 'Staff'])
})
