import { prepareMarketplaceGallery } from './prepare-marketplace-gallery.mjs'
import { spawn } from 'node:child_process'

function isFirstRunEntry(entry) {
    return entry.id.startsWith('admin-dashboard-first-run')
}

const GUIDED_SETUP_LAST_STEP_PREFIX = 'guided-setup-last-step-'

function isGuidedSetupEntry(entry) {
    return (
        entry.id === 'action-coverage-guided-setup' ||
        entry.id.replace(/-dark$/, '') === 'guided-setup-developer' ||
        entry.id.startsWith(GUIDED_SETUP_LAST_STEP_PREFIX)
    )
}

// The last step's entries each need setup carried to a different point, so one run covers one state (its light and dark captures).
function guidedSetupState(entry) {
    return entry.id.startsWith(GUIDED_SETUP_LAST_STEP_PREFIX)
        ? entry.id
              .slice(GUIDED_SETUP_LAST_STEP_PREFIX.length)
              .replace(/-dark$/, '')
        : null
}

function hasRecordStateSeed(entries) {
    const seededEntryIds = new Set([
        'admin-pages-list',
        'admin-layouts-list',
        'admin-media-list',
        'admin-media-edit-focal-point',
        'admin-media-edit-localized-metadata',
        'admin-page-layout-select-record-states',
        'admin-page-translation-tabs-horizontal',
        'admin-page-translation-tabs-vertical',
    ])

    return entries.some(
        (entry) =>
            seededEntryIds.has(entry.id) ||
            entry.id.startsWith('admin-dashboard') ||
            entry.url?.startsWith('/screenshot-fixtures/record-states/'),
    )
}

function hasPageHistorySeed(entries) {
    return entries.some((entry) =>
        ['page-history-timeline', 'page-history-rollback-preview'].includes(
            entry.id,
        ),
    )
}

function hasFrontendPublishedPageSeed(entries) {
    return entries.some(
        (entry) =>
            entry.id.startsWith('frontend-published-page') ||
            entry.id === 'frontend-media-rendering',
    )
}

function hasSiteAdminMetricsSeed(entries) {
    return entries.some((entry) => entry.id === 'site-admin-metrics-page')
}

function frontendSeedCommand(frontendOrigin) {
    const origin = new URL(frontendOrigin)
    const localHostnames = new Set(['127.0.0.1', '::1', '[::1]', 'localhost'])

    if (!localHostnames.has(origin.hostname)) {
        throw new Error(
            `Frontend screenshot fixtures require a local origin, received ${origin.origin}.`,
        )
    }

    return `Workbench\\App\\Support\\FrontendScreenshotSeed::initialize(${JSON.stringify(origin.origin)});`
}

export function commandsForEntries(entries, frontendOrigin = null) {
    const commands = []
    const firstRun = entries.filter(isFirstRunEntry)

    // The first-run state undoes the demo install's publish, which every other
    // capture needs. Mixing them would produce a wrong image for one of the two.
    if (firstRun.length > 0 && firstRun.length !== entries.length) {
        throw new Error(
            'First-run dashboard entries change shared data and must be captured on their own: run them with --only admin-dashboard-first-run and none of the published-state entries.',
        )
    }

    // Setup is owed only to a site nobody has published, which undoes the demo install's publish for every other capture.
    const guidedSetup = entries.filter(isGuidedSetupEntry)

    if (
        guidedSetup.length > 0 &&
        (guidedSetup.length !== entries.length ||
            new Set(guidedSetup.map((entry) => entry.id.replace(/-dark$/, '')))
                .size !== 1)
    ) {
        throw new Error(
            'A guided setup entry changes shared data and must be captured on its own: run it with --only documentation:<entry id> and no other entry.',
        )
    }

    if (
        entries.some(
            (entry) =>
                entry.target === 'InstallGuidePage' ||
                entry.url === '/install-guide',
        )
    ) {
        commands.push(
            'Workbench\\App\\Support\\InstallerScreenshotFixture::initialize();',
        )
    }

    // Setup is refused once a person has edited a page, and the action fixture saves pages.
    if (
        entries.some(
            (entry) =>
                entry.id.startsWith('action-coverage-') &&
                !isGuidedSetupEntry(entry),
        )
    ) {
        commands.push(
            'Workbench\\App\\Support\\ActionScreenshotFixture::initialize();',
        )
    }

    if (guidedSetup.length > 0) {
        commands.push(
            guidedSetupState(guidedSetup[0]) === null
                ? 'Workbench\\App\\Support\\GuidedSetupScreenshotFixture::initialize();'
                : `Workbench\\App\\Support\\GuidedSetupScreenshotFixture::initialize(${JSON.stringify(guidedSetupState(guidedSetup[0]))});`,
        )
    }

    if (hasRecordStateSeed(entries)) {
        commands.push(
            'Workbench\\App\\Support\\RecordStateScreenshotFixture::initialize();',
        )
    }

    if (firstRun.length > 0) {
        commands.push(
            'Workbench\\App\\Support\\FirstRunDashboardScreenshotFixture::initialize();',
        )
    }

    if (hasPageHistorySeed(entries)) {
        commands.push('Workbench\\App\\Support\\PageHistoryFixture::editUrl();')
    }

    if (hasFrontendPublishedPageSeed(entries)) {
        commands.push(frontendSeedCommand(frontendOrigin))
    }

    if (entries.some((entry) => entry.id.startsWith('custom-page-fields-'))) {
        const origin = new URL(frontendOrigin)
        if (
            !['127.0.0.1', 'localhost', '::1', '[::1]'].includes(
                origin.hostname,
            )
        ) {
            throw new Error('Custom-field screenshots require a local origin.')
        }
        commands.push(
            `Workbench\\App\\Support\\CustomPageFieldsFixture::initialize(${JSON.stringify(origin.origin)});`,
        )
    }

    if (
        entries.some(
            (entry) => entry.id === 'action-coverage-change-temporary-password',
        )
    ) {
        commands.push(
            'Workbench\\App\\Support\\TemporaryPasswordScreenshotFixture::initialize();',
        )
    }

    if (hasSiteAdminMetricsSeed(entries)) {
        commands.push(
            'Workbench\\App\\Support\\SiteAdminMetricsScreenshotFixture::initialize();',
        )
    }

    return commands
}

export function fixtureEnvironment(config, processEnvironment = process.env) {
    return {
        ...processEnvironment,
        ...(config.environment ?? {}),
        ...(config.serve?.environment ?? {}),
    }
}

function initializeFixture(config, command) {
    return new Promise((resolvePromise, rejectPromise) => {
        const child = spawn(
            'php',
            [
                '-d',
                'memory_limit=-1',
                'vendor/bin/testbench',
                'tinker',
                '--execute',
                command,
            ],
            {
                cwd: config.appPath,
                env: fixtureEnvironment(config),
                stdio: 'inherit',
            },
        )

        child.on('error', rejectPromise)
        child.on('close', (code) => {
            if (code === 0) {
                resolvePromise()

                return
            }

            rejectPromise(
                new Error(
                    `Could not initialize the selected screenshot fixtures (exit ${code ?? 'unknown'}).`,
                ),
            )
        })
    })
}

export default async function preCaptureRecordStateFixture({
    config,
    entries,
}) {
    if (
        entries.some((entry) =>
            entry.url?.includes('/extensions/marketplace/seo-suite'),
        )
    ) {
        await prepareMarketplaceGallery(config)
    }

    const commands = commandsForEntries(entries, config.frontendUrl)

    await initializeFixture(
        config,
        [
            'Workbench\\App\\Support\\ScreenshotEnvironment::verify();',
            ...commands,
        ].join(' '),
    )
}
