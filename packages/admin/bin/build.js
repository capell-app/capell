import * as esbuild from 'esbuild'

async function compile(options) {
    const context = await esbuild.context(options)

    await context.rebuild()
    await context.dispose()
}

const defaultOptions = {
    define: {
        'process.env.NODE_ENV': `'production'`,
    },
    bundle: true,
    mainFields: ['module', 'main'],
    platform: 'neutral',
    sourcemap: false,
    sourcesContent: false,
    treeShaking: true,
    target: ['es2020'],
    minify: true,
}

const formComponents = [
    { entry: 'components/repeater-tabs', output: 'components/repeater-tabs' },
    { entry: 'agent/admin-bridge', output: 'agent/admin-bridge' },
    {
        entry: 'components/html-code-editor',
        output: 'components/html-code-editor',
    },
    {
        entry: 'components/keyboard-shortcuts',
        output: 'components/keyboard-shortcuts',
    },
    {
        entry: 'components/content-lock-heartbeat',
        output: 'components/content-lock-heartbeat',
    },
    {
        entry: 'components/media-drop-upload',
        output: 'components/media-drop-upload',
    },
    // It waits for the package's component while it loads, which takes a newer target than the others.
    {
        entry: 'components/text-box',
        output: 'components/text-box',
        target: ['es2022'],
    },
]

formComponents.forEach((component) => {
    compile({
        ...defaultOptions,
        platform: 'browser',
        format: 'esm',
        entryPoints: [`./resources/js/${component.entry}.js`],
        outfile: `./publishes/build/js/${component.output}.js`,
        ...(component.target ? { target: component.target } : {}),
    })
})

const richContentPlugins = ['highlight', 'stored-html']

richContentPlugins.forEach((plugin) => {
    compile({
        ...defaultOptions,
        entryPoints: [
            `./resources/js/filament/rich-content-plugins/${plugin}.js`,
        ],
        outfile: `./publishes/build/js/filament/rich-content-plugins/${plugin}.js`,
    })
})

// Plain scripts: the text box loads the first once itself, and Capell's own screens load the second in their head.
const plainScripts = ['text-images', 'keep-newer-state']

plainScripts.forEach((script) => {
    compile({
        ...defaultOptions,
        platform: 'browser',
        format: 'iife',
        entryPoints: [`./resources/js/filament/${script}.js`],
        outfile: `./publishes/build/js/filament/${script}.js`,
    })
})
