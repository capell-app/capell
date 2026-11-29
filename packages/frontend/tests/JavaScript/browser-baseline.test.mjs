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
// writes inline, is not lowered at all. So every script in the package is held to the
// baseline as written, bundled or not.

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
// Array with() (Safari 16) is left out: `.with(` is a common method name in libraries, so a
// name match would flag them. The baseline doc tells authors to avoid it.

const relative = (filename) => path.relative(packageRoot, filename)

// The package's own installed dependencies, skipped only at the package root. A directory of
// the same name deeper in, such as resources/js/vendor or resources/views/vendor, is part of
// what the package ships, so it is scanned.
const skippedDirectories = new Set(['node_modules', 'vendor'])

const filesUnder = (directory, pattern) =>
    readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const filename = path.join(directory, entry.name)
        if (entry.isDirectory()) {
            return skippedDirectories.has(relative(filename))
                ? []
                : filesUnder(filename, pattern)
        }
        return pattern.test(entry.name) ? [filename] : []
    })

// Files that only Node runs, never a browser: the Vite config, and the helper an application's
// own Vite config imports to find Capell's inputs. They may use anything Node supports, such
// as top-level await. Named exactly, so the exemption cannot reach a browser script, and
// checked to exist, so it cannot outlive a rename.
const nodeOnlyScripts = new Set([
    'vite.config.js',
    'resources/js/capell-vite-inputs.js',
])

// Every JavaScript file in the package, outside its tests and the Node-only files. PHP can
// inline any of them as written, so all of them are held to the baseline, whether or not
// anything names them today. That includes sources Vite bundles: they must not rely on Vite
// lowering newer syntax either.
const javaScriptFiles = filesUnder(packageRoot, /\.[cm]?js$/)
    .map(relative)
    .filter((name) => !name.startsWith('tests/'))

const packageScripts = javaScriptFiles
    .filter((name) => !nodeOnlyScripts.has(name))
    .map((name) => ({
        name,
        code: readFileSync(path.join(packageRoot, name), 'utf8'),
        sourceType: null,
    }))

// Executable inline scripts in Blade views: no src, and no data type such as application/json.
const bladeScripts = filesUnder(
    path.join(packageRoot, 'resources/views'),
    /\.blade\.php$/,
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

const allScripts = [...packageScripts, ...bladeScripts]

// A file's delivery decides whether it runs as a module or a classic script, so a file parses
// if either reading accepts it. A Blade script's type attribute fixes its reading.
const parseScript = ({ code, sourceType }, ecmaVersion) => {
    const readings = sourceType === null ? ['module', 'script'] : [sourceType]
    let firstError = null
    for (const reading of readings) {
        try {
            return parse(code, {
                ecmaVersion,
                sourceType: reading,
                locations: true,
            })
        } catch (error) {
            firstError ??= error
        }
    }
    throw firstError
}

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

// The fixed text of a string or template literal argument; a template's ${} parts read as
// empty, which keeps a lookbehind or flag written around them visible.
const staticText = (argument) => {
    if (typeof argument?.value === 'string') return argument.value
    if (argument?.type === 'TemplateLiteral')
        return argument.quasis.map((quasi) => quasi.value.cooked ?? '').join('')
    return ''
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
        // Globals are matched bare or as a member, such as window.structuredClone(); method
        // names only as members, since a minified bundle may name a local function `at`.
        const name = propertyName(callee)
        const global = callee.type === 'Identifier' ? callee.name : name
        if (global === 'structuredClone')
            report(node, 'structuredClone() (Safari 15.4)')
        if (global === 'RegExp') {
            const [pattern, flags] = node.arguments.map(staticText)
            newerRegExp(pattern ?? '', flags ?? '').forEach((feature) =>
                report(node, feature),
            )
        }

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

test('the scan covers every runtime the package ships', () => {
    const names = allScripts.map(({ name }) => name)
    for (const expected of [
        'resources/js/activity-beacon.js',
        'resources/js/privacy-runtime.js',
        'resources/js/agent-bridge.js',
        'resources/js/widget-runtime.js',
        'publishes/build/stylesheet-recovery.js',
    ]) {
        assert.ok(names.includes(expected), `${expected} not in ${names}`)
    }
    assert.ok(
        names.some((name) => name.startsWith('publishes/build/assets/')),
        'no built bundle found in publishes/build/assets',
    )
    assert.ok(
        names.some((name) =>
            name.startsWith(
                'resources/views/components/language-suggestion-banner.blade.php',
            ),
        ),
        names.join(),
    )
})

test('every Node-only exemption names a file the package still has', () => {
    for (const name of nodeOnlyScripts) {
        assert.ok(
            javaScriptFiles.includes(name),
            `${name} is exempt as Node-only but no longer exists; remove it from nodeOnlyScripts`,
        )
    }
})

test('every script parses as ES2021, which Safari 14 supports', () => {
    const failures = allScripts.flatMap((script) => {
        try {
            parseScript(script, baselineEcmaVersion)
            return []
        } catch (error) {
            return [`${script.name}: ${error.message}`]
        }
    })
    assert.deepEqual(failures, [])
})

test('no script uses a built-in or regular expression feature newer than Safari 14', () => {
    assert.deepEqual(allScripts.flatMap(newerBuiltIns), [])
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
