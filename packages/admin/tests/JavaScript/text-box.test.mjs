import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { test } from 'node:test'

const source = await readFile(
    new URL('../../publishes/build/js/components/text-box.js', import.meta.url),
    'utf8',
)
let copy = 0

/** A page with one text box. `styles` are the styles TinyMCE has already. */
async function page({
    script,
    styles = [],
    fails = null,
    isOwn = true,
    away = 0,
}) {
    const asked = []
    const known = new Set(styles)
    const defaults = {}
    const starts = []

    globalThis.starts = starts
    globalThis.location = new URL('https://site.test/admin/pages/1/edit')
    globalThis.window = {}
    globalThis.document = {
        baseURI: location.href,
        querySelector: (selector) =>
            selector === '[data-tinymce]' && away-- <= 0
                ? {
                      dataset: {
                          tinymce: script,
                          ...(isOwn ? { tinymceOwn: '' } : {}),
                          tinyeditor:
                              'data:text/javascript,export default function (config) { return { config, get name() { return config.name }, page: () => this.$wire, init() { starts.push(this.name) } } }',
                      },
                  }
                : null,
        createElement: () => ({ remove() {} }),
        head: {
            append(element) {
                asked.push(element.src)
                if (element.src === script && fails !== script) {
                    window.tinymce = {
                        Resource: { has: (style) => known.has(style) },
                        overrideDefaults: (options) =>
                            Object.assign(defaults, options),
                    }
                }
                queueMicrotask(() =>
                    element.src === fails
                        ? element.onerror()
                        : element.onload(),
                )
            },
        },
    }

    const { default: box } = await import(
        `data:text/javascript,${encodeURIComponent(source)}//${copy++}`
    )

    return { box, asked, defaults, starts }
}

const own = 'https://site.test/js/capell-admin/tinymce/tinymce.min.js?v=8.12.0'
const light = { name: 'body', skin: 'oxide', content_css: 'default' }

test('it loads TinyMCE and the styles before it starts the box', async () => {
    const { box, asked, defaults, starts } = await page({ script: own })
    const component = Object.assign(box(light), { $el: { isConnected: true } })

    assert.deepEqual(asked, [])
    await component.init()

    assert.deepEqual(starts, ['body'])
    assert.deepEqual(asked, [
        own,
        'https://site.test/js/capell-admin/tinymce/skins/ui/oxide/skin.js?v=8.12.0',
        'https://site.test/js/capell-admin/tinymce/skins/ui/oxide/content.js?v=8.12.0',
        'https://site.test/js/capell-admin/tinymce/skins/content/default/content.js?v=8.12.0',
    ])
    assert.equal(defaults.cache_suffix, '?v=8.12.0')
})

test('two boxes share one TinyMCE, and a box in dark mode gets the dark styles', async () => {
    const { box, asked } = await page({ script: own })
    const start = (config) =>
        Object.assign(box(config), { $el: { isConnected: true } }).init()

    await Promise.all([start(light), start({ ...light, name: 'summary' })])
    assert.equal(asked.length, 4)

    await start({ ...light, skin: 'oxide-dark', content_css: 'dark' })
    assert.equal(asked.filter((file) => file === own).length, 1)
    assert.deepEqual(
        asked.slice(4).map((file) => file.split('/tinymce/')[1]),
        [
            'skins/ui/oxide-dark/skin.js?v=8.12.0',
            'skins/ui/oxide-dark/content.js?v=8.12.0',
            'skins/content/dark/content.js?v=8.12.0',
        ],
    )
})

test('a box that left the page while it loaded is not started', async () => {
    const { box, starts } = await page({ script: own })

    await Object.assign(box(light), { $el: { isConnected: false } }).init()
    assert.deepEqual(starts, [])
})

test("with a licence key TinyMCE's own service brings the styles", async () => {
    const cloud = 'https://cdn.tiny.cloud/1/key/tinymce/8/tinymce.min.js'
    const { box, asked, starts } = await page({
        script: cloud,
        isOwn: false,
    })

    await Object.assign(box(light), { $el: { isConnected: true } }).init()
    assert.deepEqual(asked, [cloud])
    assert.deepEqual(starts, ['body'])
})

test('a site that serves its files from another address gets the styles too', async () => {
    const { box, asked } = await page({
        script: 'https://files.test/js/capell-admin/tinymce/tinymce.min.js?v=1',
    })

    await Object.assign(box(light), { $el: { isConnected: true } }).init()
    assert.equal(asked.length, 4)
})

test("the package's component keeps the page it uploads pictures through", async () => {
    const { box } = await page({ script: own })

    assert.equal(box.call({ $wire: 'the page' }, light).page(), 'the page')
})

test('boxes made before the first one starts share one list', async () => {
    const { box } = await page({ script: own })

    box(light)
    const list = window.filamentTinyEditors
    box({ ...light, name: 'summary' })

    assert.ok(list)
    assert.equal(window.filamentTinyEditors, list)
})

test('a box that left before the file arrived does not stop the next one', async () => {
    const { box, starts } = await page({ script: own, away: 1 })

    await Object.assign(box(light), { $el: { isConnected: true } }).init()
    assert.deepEqual(starts, ['body'])
})

test('a file that did not arrive is asked for again by the next box', async () => {
    const { box, asked } = await page({ script: own, fails: own })
    const start = () =>
        Object.assign(box(light), { $el: { isConnected: true } }).init()

    await assert.rejects(start(), /could not load/)
    await assert.rejects(start(), /could not load/)
    assert.equal(asked.length, 2)
})
