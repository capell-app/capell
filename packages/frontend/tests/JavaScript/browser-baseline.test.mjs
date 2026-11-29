import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'
import path from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

// Capell's public runtimes must parse and run on Safari and iOS Safari 14, the baseline in
// docs/standards/frontend-browser-baseline.md. A script a browser cannot parse throws a
// SyntaxError for the whole file, and a missing built-in throws a TypeError when it is
// reached; either way the feature stops silently for those visitors.
//
// Vite lowers syntax to the build target in vite.config.js, but it never adds built-ins, and
// it leaves regular expressions as written. A script PHP reads and inlines as written is not
// lowered at all.

const packageRoot = fileURLToPath(new URL('../..', import.meta.url))

// Built-ins newer than Safari 14. Vite does not polyfill them, so no runtime may use them.
const newerBuiltIns = [
    ['.at(', 'Array and String at() (Safari 15.4)'],
    ['.findLast', 'findLast() and findLastIndex() (Safari 15.4)'],
    ['Object.hasOwn(', 'Object.hasOwn() (Safari 15.4)'],
    ['structuredClone(', 'structuredClone() (Safari 15.4)'],
    // An optional call with a fallback, crypto.randomUUID?.() || ..., is safe and not matched.
    ['crypto.randomUUID(', 'crypto.randomUUID() (Safari 15.4)'],
    ['.toSorted(', 'Array toSorted() (Safari 16)'],
    ['.toReversed(', 'Array toReversed() (Safari 16)'],
    ['.toSpliced(', 'Array toSpliced() (Safari 16)'],
    ['Object.groupBy(', 'Object.groupBy() (Safari 17.4)'],
    ['Promise.withResolvers(', 'Promise.withResolvers() (Safari 17.4)'],
]

// Regular expression syntax newer than Safari 14, which no build lowers.
const newerRegExpSyntax = [
    ['(?<=', 'regex lookbehind (Safari 16.4)'],
    ['(?<!', 'negative regex lookbehind (Safari 16.4)'],
]

// Other syntax newer than Safari 14. Vite lowers it in bundled runtimes, so only a script
// inlined as written must avoid it.
const newerSyntax = [
    ['static {', 'class static blocks (Safari 16.4)'],
    ['static{', 'class static blocks (Safari 16.4)'],
]

const filesUnder = (directory, extension) =>
    readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const filename = path.join(directory, entry.name)
        if (entry.isDirectory()) return filesUnder(filename, extension)
        return entry.name.endsWith(extension) ? [filename] : []
    })

const relative = (filename) => path.relative(packageRoot, filename)

// Every runtime source, so a new one is covered as soon as it is added.
const runtimeSources = filesUnder(path.join(packageRoot, 'resources/js'), '.js')

// The built bundles also hold the libraries they import.
const builtRuntimes = filesUnder(
    path.join(packageRoot, 'publishes/build'),
    '.js',
)

// Scripts PHP reads from resources/js and inlines into pages as written, found from the
// PHP that reads them, so a new inlined runtime is covered as soon as it is wired in.
const inlinedRuntimes = [
    ...new Set(
        filesUnder(path.join(packageRoot, 'src'), '.php').flatMap((filename) =>
            [
                ...readFileSync(filename, 'utf8').matchAll(
                    /\/resources\/js\/([\w./-]+\.js)'/g,
                ),
            ].map((match) => path.join(packageRoot, 'resources/js', match[1])),
        ),
    ),
]

const uses = (filename, needles) => {
    const source = readFileSync(filename, 'utf8')
    return needles
        .filter(([needle]) => source.includes(needle))
        .map(([, feature]) => `${relative(filename)} uses ${feature}`)
}

test('the scan finds the runtimes it guards', () => {
    const inlined = inlinedRuntimes.map(relative)
    assert.ok(
        inlined.includes('resources/js/activity-beacon.js'),
        inlined.join(),
    )
    assert.ok(
        inlined.includes('resources/js/privacy-runtime.js'),
        inlined.join(),
    )
    assert.ok(
        runtimeSources.map(relative).includes('resources/js/widget-runtime.js'),
    )
    assert.ok(
        builtRuntimes.length > 0,
        'no built runtime found in publishes/build',
    )
})

test('no runtime source or built bundle uses a built-in or regex syntax newer than Safari 14', () => {
    const found = [...runtimeSources, ...builtRuntimes].flatMap((filename) =>
        uses(filename, [...newerBuiltIns, ...newerRegExpSyntax]),
    )
    assert.deepEqual(found, [])
})

test('no runtime inlined as written uses syntax newer than Safari 14', () => {
    const found = inlinedRuntimes.flatMap((filename) =>
        uses(filename, newerSyntax),
    )
    assert.deepEqual(found, [])
})

test('the build lowers bundled runtimes to Safari 14', () => {
    const config = readFileSync(
        path.join(packageRoot, 'vite.config.js'),
        'utf8',
    )
    const target = config.match(/target:\s*\[([^\]]*)\]/)?.[1] ?? ''
    for (const browser of ["'safari14'", "'ios14'"]) {
        assert.ok(
            target.includes(browser),
            `vite.config.js build.target lacks ${browser}`,
        )
    }
})
