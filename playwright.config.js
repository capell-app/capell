const { defineConfig, devices } = require('@playwright/test')

// The editor journey also runs in the engines of Firefox and Safari. Only the named one is added, so a
// command that names no project still runs in Chromium alone.
const otherBrowsers = {
    firefox: devices['Desktop Firefox'],
    webkit: devices['Desktop Safari'],
}
const browser = process.env.CAPELL_GOLDEN_PATH_BROWSER

module.exports = defineConfig({
    testDir: '.',
    testMatch: [
        'packages/**/tests/Browser/**/*.spec.js',
        'tests/Browser/**/*.spec.js',
    ],
    testIgnore: ['.worktrees/**'],
    timeout: 60_000,
    expect: {
        timeout: 10_000,
    },
    projects: [
        {
            name: 'chromium',
            use: {
                ...devices['Desktop Chrome'],
            },
        },
        ...(otherBrowsers[browser]
            ? [{ name: browser, use: { ...otherBrowsers[browser] } }]
            : []),
    ],
})
