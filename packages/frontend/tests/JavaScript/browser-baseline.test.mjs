import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'
import path from 'node:path'
import test from 'node:test'
import { fileURLToPath, pathToFileURL } from 'node:url'
import { parse } from 'acorn'

// Capell's public runtimes must parse and run on Safari and iOS Safari 14, the baseline in
// docs/standards/frontend-browser-baseline.md. A script a browser cannot parse throws a
// SyntaxError for the whole file, and a missing built-in throws a TypeError when it is
// reached; either way the feature stops silently for those visitors.
//
// Vite lowers syntax to the build target in vite.config.js, but it never adds built-ins, and
// it leaves regular expressions as written. A script PHP inlines as written, or a Blade view
// writes inline, is not lowered at all.

const packageRoot = fileURLToPath(new URL('../..', import.meta.url))

// Safari 14 parses all of ES2021. Newer syntax (class fields and private members, top-level
// await, `#x in obj`, static blocks, the regex d and v flags) fails to parse at this version.
const baselineEcmaVersion = 2021

// Built-ins newer than Safari 14, flagged where they are called, by property name, so `?.at?.(`
// and `['at'](` are caught as well as `.at(`. Vite does not polyfill them.
const newerMethods = new Map([
    ['at', 'Array and String at() (Safari 15.4)'],
    ['findLast', 'findLast() (Safari 15.4)'],
    ['findLastIndex', 'findLastIndex() (Safari 15.4)'],
    ['hasOwn', 'Object.hasOwn() (Safari 15.4)'],
    ['toSorted', 'Array toSorted() (Safari 16)'],
    ['toReversed', 'Array toReversed() (Safari 16)'],
    ['toSpliced', 'Array toSpliced() (Safari 16)'],
    ['fromAsync', 'Array.fromAsync() (Safari 16.4)'],
    ['union', 'Set union() (Safari 17)'],
    ['intersection', 'Set intersection() (Safari 17)'],
    ['difference', 'Set difference() (Safari 17)'],
    ['symmetricDifference', 'Set symmetricDifference() (Safari 17)'],
    ['isSubsetOf', 'Set isSubsetOf() (Safari 17)'],
    ['isSupersetOf', 'Set isSupersetOf() (Safari 17)'],
    ['isDisjointFrom', 'Set isDisjointFrom() (Safari 17)'],
    ['groupBy', 'Object.groupBy() and Map.groupBy() (Safari 17.4)'],
    ['withResolvers', 'Promise.withResolvers() (Safari 17.4)'],
])

const filesUnder = (directory, extension) =>
    readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const filename = path.join(directory, entry.name)
        if (entry.isDirectory()) return filesUnder(filename, extension)
        return entry.name.endsWith(extension) ? [filename] : []
    })

const relative = (filename) => path.relative(packageRoot, filename)

// Scripts PHP reads from the package, `dirname(__DIR__, n) . '/resources/js/x.js'`, and inlines
// into pages as written, found from the PHP that reads them, so a new inlined runtime is
// covered as soon as it is wired in. Paths PHP only names, such as an import line it writes
// into an application's Vite config, are not read.
const inlinedRuntimes = [
    ...new Set(
        filesUnder(path.join(packageRoot, 'src'), '.php').flatMap((filename) =>
            [
                ...readFileSync(filename, 'utf8').matchAll(
                    /dirname\(__DIR__,\s*\d+\)\s*\.\s*'\/(resources\/js|publishes\/build)\/([\w./-]+\.js)'/g,
                ),
            ].map((match) => path.join(packageRoot, match[1], match[2])),
        ),
    ),
]

// Executable inline scripts in Blade views: no src, and no data type such as application/json.
const bladeScripts = filesUnder(
    path.join(packageRoot, 'resources/views'),
    '.blade.php',
).flatMap((filename) =>
    [
        ...readFileSync(filename, 'utf8').matchAll(
            /<script\b([^>]*)>([\s\S]*?)<\/script>/g,
        ),
    ]
        .filter(([, attributes]) => !/\bsrc\s*=/.test(attributes))
        .filter(([, attributes]) => {
            const type = attributes.match(/\btype\s*=\s*["']([^"']*)["']/)?.[1]
            return (
                type === undefined || /^(module|text\/javascript)$/i.test(type)
            )
        })
        .map(([, attributes, code], index) => ({
            name: `${relative(filename)} <script> #${index + 1}`,
            code,
            sourceType: /\btype\s*=\s*["']module["']/i.test(attributes)
                ? 'module'
                : 'script',
        })),
)

const fileScript = (filename, sourceType) => ({
    name: relative(filename),
    code: readFileSync(filename, 'utf8'),
    sourceType,
})

const inlinedNames = new Set(inlinedRuntimes.map(relative))

// Built entries load as modules, except a build output PHP inlines as a classic script.
const builtRuntimes = filesUnder(
    path.join(packageRoot, 'publishes/build'),
    '.js',
).map((filename) =>
    fileScript(
        filename,
        inlinedNames.has(relative(filename)) ? 'script' : 'module',
    ),
)

// What a browser receives exactly as written.
const shippedAsWritten = [
    ...inlinedRuntimes
        .filter((filename) => relative(filename).startsWith('resources/js/'))
        .map((filename) => fileScript(filename, 'script')),
    ...builtRuntimes,
    ...bladeScripts,
]

// Every runtime source, which Vite bundles or PHP inlines, so a new one is covered as soon
// as it is added. Sources may use newer syntax that Vite lowers, so they parse at the latest
// version for the built-in scan.
const runtimeSources = filesUnder(
    path.join(packageRoot, 'resources/js'),
    '.js',
).map((filename) =>
    fileScript(
        filename,
        inlinedNames.has(relative(filename)) ? 'script' : 'module',
    ),
)

const parseScript = ({ code, sourceType }, ecmaVersion) =>
    parse(code, { ecmaVersion, sourceType, locations: true })

const walk = (node, visit) => {
    if (node === null || typeof node !== 'object') return
    if (Array.isArray(node)) {
        node.forEach((child) => walk(child, visit))
        return
    }
    if (typeof node.type === 'string') visit(node)
    for (const [key, value] of Object.entries(node)) {
        if (key !== 'loc') walk(value, visit)
    }
}

const propertyName = (member) => {
    if (member?.type !== 'MemberExpression') return null
    if (!member.computed && member.property.type === 'Identifier')
        return member.property.name
    if (member.computed && typeof member.property.value === 'string')
        return member.property.value
    return null
}

const newerRegExp = (pattern, flags) => {
    const found = []
    if (/\(\?<[=!]/.test(pattern)) found.push('regex lookbehind (Safari 16.4)')
    if (flags.includes('d')) found.push('the regex d flag (Safari 15)')
    if (flags.includes('v')) found.push('the regex v flag (Safari 17)')
    return found
}

const newerBuiltIns = (script) => {
    const found = []
    const report = (node, feature) =>
        found.push(`${script.name}:${node.loc.start.line} uses ${feature}`)

    walk(parseScript(script, 'latest'), (node) => {
        if (node.type === 'Literal' && node.regex) {
            newerRegExp(node.regex.pattern, node.regex.flags).forEach(
                (feature) => report(node, feature),
            )
        }

        if (node.type !== 'CallExpression' && node.type !== 'NewExpression')
            return

        const { callee } = node
        if (callee.type === 'Identifier' && callee.name === 'RegExp') {
            const [pattern, flags] = node.arguments.map((argument) =>
                typeof argument.value === 'string' ? argument.value : '',
            )
            newerRegExp(pattern ?? '', flags ?? '').forEach((feature) =>
                report(node, feature),
            )
        }
        if (callee.type === 'Identifier' && callee.name === 'structuredClone')
            report(node, 'structuredClone() (Safari 15.4)')

        const name = propertyName(callee)
        if (newerMethods.has(name)) report(node, newerMethods.get(name))
        // crypto.randomUUID?.() with a fallback is safe; a direct call is not.
        if (name === 'randomUUID' && !node.optional)
            report(node, 'crypto.randomUUID() without ?.() (Safari 15.4)')
    })

    return found
}

const viteBuildConfig = async () => {
    const { default: config } = await import(
        pathToFileURL(path.join(packageRoot, 'vite.config.js')).href
    )
    const resolved =
        typeof config === 'function'
            ? await config({ command: 'build', mode: 'production' })
            : config
    return resolved.build ?? {}
}

test('the scan finds the scripts it guards', () => {
    const shipped = shippedAsWritten.map(({ name }) => name)
    for (const expected of [
        'resources/js/activity-beacon.js',
        'resources/js/privacy-runtime.js',
        'publishes/build/stylesheet-recovery.js',
    ]) {
        assert.ok(shipped.includes(expected), `${expected} not in ${shipped}`)
    }
    assert.ok(
        shipped.some((name) =>
            name.startsWith(
                'resources/views/components/language-suggestion-banner.blade.php',
            ),
        ),
        shipped.join(),
    )
    assert.ok(
        builtRuntimes.some(({ sourceType }) => sourceType === 'module'),
        'no built module found in publishes/build',
    )
    assert.ok(
        runtimeSources.some(
            ({ name }) => name === 'resources/js/widget-runtime.js',
        ),
    )
})

test('every script shipped as written parses as ES2021, which Safari 14 supports', () => {
    const failures = shippedAsWritten.flatMap((script) => {
        try {
            parseScript(script, baselineEcmaVersion)
            return []
        } catch (error) {
            return [`${script.name}: ${error.message}`]
        }
    })
    assert.deepEqual(failures, [])
})

test('no runtime uses a built-in or regular expression feature newer than Safari 14', () => {
    const found = [
        ...runtimeSources,
        ...builtRuntimes,
        ...bladeScripts,
    ].flatMap(newerBuiltIns)
    assert.deepEqual(found, [])
})

test('the build lowers bundled scripts and styles to Safari 14', async () => {
    const build = await viteBuildConfig()
    const targets = {
        'build.target': build.target,
        // Vite uses build.target for CSS unless cssTarget overrides it.
        'build.cssTarget': build.cssTarget ?? build.target,
    }
    for (const [setting, value] of Object.entries(targets)) {
        const list = [value].flat()
        for (const browser of ['safari14', 'ios14']) {
            assert.ok(
                list.includes(browser),
                `vite.config.js ${setting} lacks ${browser}: ${JSON.stringify(value)}`,
            )
        }
    }
})
