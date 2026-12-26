#!/usr/bin/env node
// Builds the finished stylesheets a release brings, for sites that have no Node.js:
//
//   packages/admin/publishes/styles/admin-theme.css   the admin panel
//   packages/frontend/publishes/styles/frontend.css   public pages without a theme package
//
//   node scripts/build-finished-styles.mjs           write them
//   node scripts/build-finished-styles.mjs --check   write nothing, fail when one is not what its source makes
//
// They depend on the views and styles of the packages, on Filament (composer.lock) and on Tailwind
// (package-lock.json), so all of those must be installed as locked.

import { spawnSync } from 'node:child_process'
import {
    existsSync,
    mkdirSync,
    mkdtempSync,
    readFileSync,
    rmSync,
    writeFileSync,
} from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = join(dirname(fileURLToPath(import.meta.url)), '..')
const views = (name) =>
    `@source "${join(root, 'packages', name, 'resources/views/**/*.blade.php')}";`

const stylesheets = {
    'packages/admin/publishes/styles/admin-theme.css': [
        `@import "${join(root, 'vendor/filament/filament/resources/css/theme.css')}";`,
        ...['admin', 'core', 'frontend', 'marketplace'].map(views),
    ],
    'packages/frontend/publishes/styles/frontend.css': [
        '@import "tailwindcss" source(none);',
        `@import "${join(root, 'packages/frontend/resources/css/capell-frontend.css')}";`,
        ...['core', 'frontend'].map(views),
    ],
}

function build(lines) {
    // Inside the checkout, so Tailwind finds its plugins in node_modules.
    const folder = mkdtempSync(join(root, 'node_modules/.finished-styles-'))

    try {
        const input = join(folder, 'input.css')
        const output = join(folder, 'output.css')
        writeFileSync(input, `${lines.join('\n')}\n`)
        const result = spawnSync(
            join(root, 'node_modules/.bin/tailwindcss'),
            ['--input', input, '--output', output, '--minify'],
            { cwd: root, encoding: 'utf8' },
        )

        if (result.status !== 0) {
            throw new Error(result.stderr || String(result.error))
        }

        // One rule on a line: still small, and two changes to different rules merge without a conflict.
        return `${readFileSync(output, 'utf8').trim().replaceAll('}', '}\n').trim()}\n`
    } finally {
        rmSync(folder, { recursive: true, force: true })
    }
}

const check = process.argv.includes('--check')
const stale = []

for (const [file, lines] of Object.entries(stylesheets)) {
    const target = join(root, file)
    const css = build(lines)

    if (check) {
        if (!existsSync(target) || readFileSync(target, 'utf8') !== css) {
            stale.push(file)
        }
    } else {
        mkdirSync(dirname(target), { recursive: true })
        writeFileSync(target, css)
        console.log(`${file} (${Math.round(css.length / 1024)} KB)`)
    }
}

if (stale.length > 0) {
    console.error(
        `Older than their source: ${stale.join(', ')}\nRun: node scripts/build-finished-styles.mjs`,
    )
    process.exitCode = 1
}
