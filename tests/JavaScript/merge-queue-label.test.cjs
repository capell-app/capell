const fs = require('node:fs')
const assert = require('node:assert/strict')
const text = fs.readFileSync(
    process.env.QUEUE_WORKFLOW_FILE ||
        '.github/workflows/enqueue-approved-pr.yml',
    'utf8',
)
const script = text
    .split('          script: |\n')[1]
    .split('\n')
    .map((line) => (line.startsWith('            ') ? line.slice(12) : line))
    .join('\n')
const execute = new (Object.getPrototypeOf(async function () {}).constructor)(
    'github',
    'context',
    'core',
    'getOctokit',
    script,
)
const pr = (number, extra = {}) => ({
    number,
    state: 'open',
    draft: false,
    base: { ref: 'main' },
    labels: [{ name: 'ready-to-merge' }],
    head: { sha: String(number).padStart(40, 'a'), repo: { full_name: 'x/y' } },
    node_id: `PR_${number}`,
    ...extra,
})

// What GitHub reports for the gate: a skipped run leaves one bare "Fast PR gate" check and no shards.
const gateRuns = (state) =>
    ({
        pass: [1, 2, 3].map((n) => ({
            name: `Fast PR gate / Test - L13.* - shard ${n}/3`,
            conclusion: 'success',
        })),
        skipped: [{ name: 'Fast PR gate', conclusion: 'skipped' }],
        cancelled: [
            {
                name: 'Fast PR gate / Test - L13.* - shard 1/3',
                conclusion: 'cancelled',
            },
        ],
        running: [
            {
                name: 'Fast PR gate / Test - L13.* - shard 1/3',
                conclusion: null,
            },
        ],
        none: [],
        // A Dependabot head: most jobs skip, so these are every check that ran on it.
        botPass: [
            { name: 'Content guards', conclusion: 'success' },
            { name: 'Fast PR gate', conclusion: 'skipped' },
            { name: 'enqueue', conclusion: null },
        ],
        botFailed: [
            { name: 'Content guards', conclusion: 'success' },
            { name: 'build-frontend-package', conclusion: 'failure' },
        ],
        botRunning: [
            { name: 'Content guards', conclusion: 'success' },
            { name: 'build-frontend-package', conclusion: null },
        ],
    })[state]

async function run(pulls, options = {}) {
    const calls = []
    const notices = []
    const warnings = []
    const comments = (options.priorComments || []).map((body) => [0, body])
    const byNumber = new Map(
        pulls.map((candidate) => [candidate.number, candidate]),
    )
    const app = {
        graphql: async (query, vars) => {
            if (query.includes('query State')) {
                const state = options.states?.[vars.id] || {}
                return {
                    node: {
                        autoMergeRequest: state.autoMerge
                            ? { enabledAt: 'now' }
                            : null,
                        mergeQueueEntry: state.queued ? { id: 'entry' } : null,
                    },
                }
            }
            if (query.includes('disablePullRequestAutoMerge')) {
                calls.push(['disable', vars.id])
                return {}
            }
            if (query.includes('enablePullRequestAutoMerge')) {
                if (options.cleanStatus) {
                    throw new Error('Pull request is in clean status')
                }
                calls.push(['enable', vars.id, vars.sha])
                return {}
            }
            if (query.includes('enqueuePullRequest')) {
                calls.push(['enqueue', vars.id, vars.sha])
                return {}
            }
            throw new Error(`Unexpected query: ${query}`)
        },
    }
    const github = {
        rest: {
            pulls: {
                list: 'list',
                get: async ({ pull_number }) => ({
                    data: byNumber.get(pull_number),
                }),
                listFiles: 'listFiles',
            },
            repos: {
                getContent: async () => ({
                    data: {
                        content: fs
                            .readFileSync('.github/workflows/test-full.yml')
                            .toString('base64'),
                    },
                }),
            },
            checks: { listForRef: 'listForRef' },
            issues: {
                listComments: 'listComments',
                createComment: async ({ issue_number, body }) =>
                    comments.push([issue_number, body]),
            },
        },
        paginate: async (method) => {
            if (method === 'listFiles') {
                return (options.files || ['packages/core/src/A.php']).map(
                    (filename) => ({ filename }),
                )
            }
            if (method === 'listForRef') {
                return gateRuns(options.gate || 'pass')
            }
            if (method === 'listComments') {
                return comments.map(([, body]) => ({ body }))
            }
            return pulls.filter((candidate) => candidate.state === 'open')
        },
    }
    process.env.QUEUE_TOKEN = 'token'
    process.env.PR_NUMBER =
        options.number === undefined ? '' : String(options.number)
    let error = null
    try {
        await execute(
            github,
            { repo: { owner: 'x', repo: 'y' } },
            {
                notice: (message) => notices.push(message),
                info: () => {},
                warning: (message) => warnings.push(message),
            },
            () => app,
        )
    } catch (e) {
        error = e
    }
    return { calls, comments: comments.filter(([n]) => n), error, notices, warnings }
}

;(async () => {
    const a = pr(1)
    assert.deepEqual((await run([a], { number: 1 })).calls, [
        ['enable', 'PR_1', a.head.sha],
    ])
    assert.deepEqual((await run([a], { number: 1, cleanStatus: true })).calls, [
        ['enqueue', 'PR_1', a.head.sha],
    ])
    assert.deepEqual(
        (await run([a], { number: 1, states: { PR_1: { autoMerge: true } } }))
            .calls,
        [],
    )
    assert.deepEqual(
        (await run([a], { number: 1, states: { PR_1: { queued: true } } }))
            .calls,
        [],
    )

    const draft = pr(2, { draft: true })
    assert.deepEqual((await run([draft], { number: 2 })).calls, [])
    assert.deepEqual(
        (
            await run([draft], {
                number: 2,
                states: { PR_2: { autoMerge: true } },
            })
        ).calls,
        [['disable', 'PR_2']],
    )
    const held = pr(3, {
        labels: [{ name: 'ready-to-merge' }, { name: 'awaiting-merge' }],
    })
    assert.deepEqual(
        (
            await run([held], {
                number: 3,
                states: { PR_3: { autoMerge: true } },
            })
        ).calls,
        [['disable', 'PR_3']],
    )
    const unlabelled = pr(4, { labels: [] })
    assert.deepEqual(
        (
            await run([unlabelled], {
                number: 4,
                states: { PR_4: { autoMerge: true } },
            })
        ).calls,
        [['disable', 'PR_4']],
    )
    assert.deepEqual(
        (
            await run([unlabelled], {
                number: 4,
                states: { PR_4: { queued: true } },
            })
        ).calls,
        [],
        'a queued pull request is left for GitHub to dequeue',
    )

    const fork = pr(5, {
        head: { sha: 'b'.repeat(40), repo: { full_name: 'other/y' } },
    })
    const forked = await run([fork], { number: 5 })
    assert.deepEqual(forked.calls, [])
    assert.match(forked.warnings[0], /fork/)

    const sweep = await run([
        pr(6),
        pr(7, { draft: true }),
        pr(8, { labels: [] }),
    ])
    assert.deepEqual(sweep.calls, [['enable', 'PR_6', pr(6).head.sha]])

    // Pull request 1672: the final head's gate was skipped by a draft push, so it must not enqueue.
    const noEvidence = pr(10)
    for (const gate of ['skipped', 'cancelled', 'running', 'none']) {
        const refused = await run([noEvidence], { number: 10, gate })
        assert.deepEqual(refused.calls, [], `gate ${gate} must not enqueue`)
        // A gate that has not finished is a wait, not a result: no comment until it ends badly.
        assert.equal(
            refused.comments.length,
            gate === 'running' || gate === 'none' ? 0 : 1,
            `comment for gate ${gate}`,
        )
    }
    const repeat = await run([noEvidence], {
        number: 10,
        gate: 'skipped',
        priorComments: [`<!-- fast-gate:${noEvidence.head.sha} -->`],
    })
    assert.equal(repeat.comments.length, 0, 'one comment per head')
    const docsOnly = await run([pr(11)], {
        number: 11,
        gate: 'none',
        files: ['docs/development/ci.md'],
    })
    assert.deepEqual(
        docsOnly.calls,
        [['enable', 'PR_11', pr(11).head.sha]],
        'a change Test All does not cover needs no gate',
    )
    assert.deepEqual(
        (await run([pr(12)], { number: 12, gate: 'pass' })).calls,
        [['enable', 'PR_12', pr(12).head.sha]],
    )

    const armed = await run([noEvidence], {
        number: 10,
        gate: 'skipped',
        states: { PR_10: { autoMerge: true } },
    })
    assert.deepEqual(
        armed.calls,
        [['disable', 'PR_10']],
        'auto-merge armed for an earlier head is disarmed',
    )
    const bot = pr(13, { user: { login: 'dependabot[bot]' } })
    for (const gate of ['botPass', 'skipped']) {
        assert.deepEqual((await run([bot], { number: 13, gate })).calls, [
            ['enable', 'PR_13', bot.head.sha],
        ])
    }
    // Pull request 1910: a vite bump changed the published bundles and its asset
    // check failed. That check is not required, so the queue alone would merge it.
    const botFailed = await run([bot], { number: 13, gate: 'botFailed' })
    assert.deepEqual(botFailed.calls, [], 'a failed Dependabot check must not enqueue')
    assert.equal(botFailed.comments.length, 1)
    assert.match(botFailed.comments[0][1], /build-frontend-package was failure/)
    // Checks still running, or not yet registered after a push, are a wait without a comment.
    for (const gate of ['botRunning', 'none']) {
        const waiting = await run([bot], { number: 13, gate })
        assert.deepEqual(waiting.calls, [], `gate ${gate} must not enqueue`)
        assert.equal(waiting.comments.length, 0, `no comment for gate ${gate}`)
    }
    // A change Test All does not cover still waits for the checks a Dependabot head ran.
    assert.deepEqual(
        (
            await run([bot], {
                number: 13,
                gate: 'botFailed',
                files: ['packages/frontend/package-lock.json'],
            })
        ).calls,
        [],
    )
    // A person pushed a fix onto the Dependabot branch, so the gate ran and its result counts.
    assert.deepEqual(
        (await run([bot], { number: 13, gate: 'cancelled' })).calls,
        [],
    )

    const failing = pr(9)
    const broken = await run([failing], { number: 9, cleanStatus: false })
    assert.equal(broken.error, null)
})().catch((error) => {
    console.error(error)
    process.exitCode = 1
})
