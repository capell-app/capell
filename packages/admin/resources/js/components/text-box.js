/**
 * The TinyMCE text box. It loads TinyMCE itself, and only on a page that shows the box, before the package's own
 * component starts it.
 */
const shownBox = () => document.querySelector('[data-tinymce]')

// The box can leave the page while this file loads, for example with a window that is closed. A browser does not run a
// file again that failed, until the page is loaded again, so this one waits for the next box.
while (!shownBox()) {
    await new Promise((resolve) => setTimeout(resolve, 200))
}

const { dataset } = shownBox()
const { tinymce: script, tinyeditor: component } = dataset

const { default: textBox } = await import(component)

const loading = {}

const load = (src) =>
    (loading[src] ??= new Promise((resolve, reject) => {
        const element = document.createElement('script')

        element.src = src
        element.nonce = document.querySelector('script[nonce]')?.nonce ?? ''
        element.onload = resolve
        element.onerror = () => {
            delete loading[src]
            element.remove()
            reject(new Error(`The text box could not load ${src}`))
        }
        document.head.append(element)
    }))

// A site may serve its files from another address, so the address does not tell whose file it is.
const isOwnFile = 'tinymceOwn' in dataset

async function loadTinyMce({ skin, content_css: content }) {
    await load(script)

    if (!isOwnFile) {
        return
    }

    const [folder, version] = script.split('/tinymce.min.js')

    // A browser may keep the other files for long, so they are asked for with the version of this one.
    window.tinymce.overrideDefaults({ cache_suffix: version })

    const missing = {
        [`ui/${skin}/skin.css`]: `skins/ui/${skin}/skin.js`,
        [`ui/${skin}/content.css`]: `skins/ui/${skin}/content.js`,
        [`content/${content}/content.css`]: `skins/content/${content}/content.js`,
    }

    await Promise.all(
        Object.entries(missing)
            .filter(([style]) => !window.tinymce.Resource.has(style))
            .map(([, file]) => load(`${folder}/${file}${version}`)),
    )
}

export default function (config) {
    // Every box takes the list of open boxes when it is made, and the package adds that list only when a box starts.
    window.filamentTinyEditors ??= {}

    // The package's component uploads pictures through the page it is given as `this`.
    const box = textBox.call(this, config)
    const start = box.init

    return Object.defineProperties(
        {},
        {
            ...Object.getOwnPropertyDescriptors(box),
            init: {
                configurable: true,
                enumerable: true,
                writable: true,
                async value() {
                    await loadTinyMce(config)

                    if (this.$el.isConnected) {
                        start.call(this)
                    }
                },
            },
        },
    )
}
