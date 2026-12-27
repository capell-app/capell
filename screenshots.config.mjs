import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const repositoryRoot = dirname(fileURLToPath(import.meta.url))
const workbenchPhpConfig = join(repositoryRoot, 'workbench/php')
const inheritedPhpScanDirectory = process.env.PHP_INI_SCAN_DIR
const phpScanDirectory = inheritedPhpScanDirectory
    ? `${inheritedPhpScanDirectory}:${workbenchPhpConfig}`
    : `:${workbenchPhpConfig}`
const portValue = process.env.CAPELL_SCREENSHOT_PORT ?? '8145'
if (!/^\d+$/.test(portValue) || Number(portValue) < 1024 || Number(portValue) > 65535) {
    throw new Error('CAPELL_SCREENSHOT_PORT must be an integer from 1024 to 65535.')
}
const screenshotPort = Number(portValue)
const appUrl = `http://127.0.0.1:${screenshotPort}`

// Absolute URLs the app renders end up visible in captures — Filament shows one
// in the page URL badge and the slug field — and a localhost URL reads as
// unfinished in published documentation. The app is told it lives at this
// domain; the runner serves every request for it from appUrl and aborts rather
// than ever contacting the real host.
const displayUrl =
    process.env.CAPELL_SCREENSHOT_DISPLAY_ORIGIN ?? 'https://capell.example'

export default {
    schemaVersion: 1,
    preCapture:
        'scripts/screenshots/initialize-record-state-screenshot-fixture.mjs',
    repoRoots: ['.'],
    outputRoots: [
        'docs/images',
        'packages/admin/docs/images',
        'packages/core/docs/images',
        'packages/frontend/docs/images',
        'packages/marketplace/docs/images',
    ],
    app: {
        cwd: '.',
        serve: {
            command: 'php',
            args: [
                '-d',
                'memory_limit=-1',
                '-d',
                'display_errors=0',
                '-d',
                'log_errors=1',
                'vendor/bin/testbench',
                'serve',
                '--host=127.0.0.1',
                `--port=${screenshotPort}`,
                '--no-reload',
                '--no-interaction',
            ],
            readyUrl: `${appUrl}/__ping`,
            environment: {
                // Remove inherited PHPRC: replacing the main ini loses host extension paths.
                PHPRC: undefined,
                PHP_INI_SCAN_DIR: phpScanDirectory,
            },
        },
    },
    urls: {
        frontend: appUrl,
        admin: `${appUrl}/admin`,
    },
    environment: {
        XDG_CONFIG_HOME: join(
            repositoryRoot,
            'storage/framework/testing/screenshot-config',
        ),
        APP_ENV: 'production',
        APP_DEBUG: 'false',
        APP_URL: displayUrl,
        CAPELL_SCREENSHOT_DISPLAY_ORIGIN: displayUrl,
        CAPELL_SCREENSHOT_PORT: String(screenshotPort),
        APP_KEY: 'base64:/MjiNkPfjAngJBfuMDsnFBxDynZGOKk3O6P0u0MhvJE=',
        DB_CONNECTION: 'sqlite',
        // Laravel lets DB_URL win over DB_CONNECTION and DB_DATABASE.
        DB_URL: '',
        DB_DATABASE: join(
            repositoryRoot,
            'workbench/database/screenshots.sqlite',
        ),
        CAPELL_SCREENSHOT_DATABASE: join(
            repositoryRoot,
            'workbench/database/screenshots.sqlite',
        ),
        CACHE_STORE: 'array',
        SESSION_DRIVER: 'file',
        QUEUE_CONNECTION: 'sync',
        DEBUGBAR_ENABLED: 'false',
        BLAZE_DEBUG: 'false',
        CAPELL_FRONTEND_PUBLIC_VIEW_QUERY_GUARD_ENABLED: 'false',
        CAPELL_MARKETPLACE_URL: `${appUrl}/api/v1`,
        CAPELL_MARKETPLACE_WEB_URL: appUrl,
    },
    authentication: {
        defaultUser: 'admin',
        profiles: {
            admin: {
                email: 'admin@example.com',
                password: 'password',
            },
            // Seeded by TemporaryPasswordScreenshotFixture with a temporary password, so the panel
            // opens on the change-password page for this profile only.
            'temporary-password': {
                email: 'temporary.password@example.test',
                password: 'password',
            },
        },
    },
    capture: {
        concurrency: 3,
        serverWorkers: 4,
    },
    report: {
        path: 'storage/framework/testing/core-screenshot-report.json',
    },
}
