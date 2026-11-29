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
// Array with() (Safari 16) is left out: `.with(` is a common method name in libraries, so a
// name match would flag them. The baseline doc tells authors to avoid it.

const skippedDirectories = new Set(['node_modules', 'vendor'])

const filesUnder = (directory, extension) =>
    readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const filename = path.join(directory, entry.name)
        if (entry.isDirectory()) {
            return skippedDirectories.has(entry.name)
                ? []
                : filesUnder(filename, extension)
        }
        return entry.name.endsWith(extension) ? [filename] : []
    })

const relative = (filename) => path.relative(packageRoot, filename)

// Discovery fails closed: every `.js` string in the package's PHP (src, routes, config, Blade
// views; everything but tests) that names a file under resources/js or publishes/build,
// however the path is built, is treated as a script PHP inlines as written, unless it is
// listed here as only named, never read into a page. The test fails if PHP reads a listed file.
const namedOnly = new Map([
    [
        'resources/js/capell-vite-inputs.js',
        "imported by an application's vite.config.js, which runs in Node",
    ],
    [
        'resources/js/capell-frontend.js',
        'a Vite input; browsers get its built bundle, scanned below',
    ],
    [
        'resources/js/agent-bridge.js',
        'a Vite input; browsers get its built bundle, scanned below',
    ],
])

const scriptDirectories = ['resources/js/', 'publishes/build/']

const existingFile = (filename) => {
    try {
        return readdirSync(path.dirname(filename)).includes(
            path.basename(filename),
        )
    } catch {
        return false
    }
}

// The package file a PHP string names, from a resources/js or publishes/build segment, or
// from a bare name such as '/x.js' joined to a directory constant.
const resolveScriptPath = (literal) => {
    for (const directory of scriptDirectories) {
        const at = literal.lastIndexOf(directory)
        if (at !== -1) {
            const filename = path.join(packageRoot, literal.slice(at))
            return existingFile(filename) ? filename : null
        }
    }
    const name = literal.replace(/^\.?\//, '')
    if (!/^[\w.-]+\.js$/.test(name) || name === '.js') return null
    return (
        scriptDirectories
            .map((directory) => path.join(packageRoot, directory, name))
            .find(existingFile) ?? null
    )
}

const packagePhp = filesUnder(packageRoot, '.php').filter(
    (filename) => !relative(filename).startsWith('tests/'),
)

const jsLiteralPattern = /(['"])((?:(?!\1)[^\\\n]|\\.)*?\.js)\1/g

// The arguments of every call that reads a file into PHP, up to the end of the statement.
const readCallPattern =
    /\b(?:file_get_contents|readfile|fopen|file|File::get|files->get|Storage::get|include|include_once|require|require_once)\s*\(([^;]*)/g

// Whether PHP reads the file a literal names: the literal sits in a read call, or it is
// assigned to a variable, property or constant, or returned from a method, whose name a
// read call in the same file uses. Longer chains are a documented limit.
const readsLiteral = (php, index, quoted) => {
    const readArguments = [...php.matchAll(readCallPattern)]
        .map((match) => match[1])
        .join('\n')
    const before = php.slice(0, index)
    const statementStart = Math.max(
        before.lastIndexOf(';'),
        before.lastIndexOf('{'),
        before.lastIndexOf('}'),
    )
    const end = php.indexOf(';', index)
    const statement = php.slice(
        statementStart + 1,
        end === -1 ? undefined : end,
    )
    if (readArguments.includes(quoted)) return true
    const constant = statement.match(/\bconst\s+(?:\w+\s+)?(\w+)\s*=/)
    if (constant) return new RegExp(`::${constant[1]}\\b`).test(readArguments)
    const variable = statement.match(
        /^\s*(?:(?:private|protected|public|static|readonly|\??[\w\\|]+)\s+)*\$(\w+)\s*=/,
    )
    if (variable) {
        return new RegExp(`(?:\\$|->)${variable[1]}\\b(?!\\s*\\()`).test(
            readArguments,
        )
    }
    if (/^\s*return\b/.test(statement)) {
        const method = [...before.matchAll(/\bfunction\s+(\w+)\s*\(/g)].at(-1)
        return (
            method !== undefined &&
            new RegExp(`\\b${method[1]}\\s*\\(`).test(readArguments)
        )
    }
    return false
}

const phpScriptReferences = packagePhp.flatMap((filename) => {
    const php = readFileSync(filename, 'utf8')
    return [...php.matchAll(jsLiteralPattern)].map((match) => ({
        php: relative(filename),
        literal: match[2],
        read: readsLiteral(php, match.index, match[0]),
        resolved: resolveScriptPath(match[2]),
    }))
})

// A script PHP reads with file_get_contents must be a file the scan can find.
const unresolvedReads = phpScriptReferences
    .filter(({ read, resolved }) => read && resolved === null)
    .map(
        ({ php, literal }) =>
            `${php} reads ${literal}, which is not a package file`,
    )

// A named-only file PHP reads is inlined after all, so its reason no longer holds.
const readNamedOnly = phpScriptReferences
    .filter(
        ({ read, resolved }) =>
            read && resolved !== null && namedOnly.has(relative(resolved)),
    )
    .map(
        ({ php, literal }) =>
            `${php} reads ${literal}, which is listed as named only`,
    )

const referencedScripts = new Set(
    phpScriptReferences
        .filter(({ resolved }) => resolved !== null)
        .map(({ resolved }) => relative(resolved)),
)

const inlinedRuntimes = [...referencedScripts]
    .filter((name) => !namedOnly.has(name))
    .map((name) => path.join(packageRoot, name))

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

test('every script the PHP names is scanned or listed as named only', () => {
    assert.deepEqual(unresolvedReads, [])
    assert.deepEqual(readNamedOnly, [])
    for (const name of namedOnly.keys()) {
        assert.ok(
            referencedScripts.has(name),
            `${name} is listed as named only, but no PHP names it any more`,
        )
    }
})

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
