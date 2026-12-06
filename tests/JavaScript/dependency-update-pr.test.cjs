// Runs the proposer script from .github/workflows/dependency-update-pr.yml against a fake
// GitHub API. Bugs caught: proposing the same release twice, deleting a branch someone has
// pushed a fix to, leaving a superseded proposal open, and creating the branch from a lock
// that does not match the plan.
const fs = require('node:fs')
const os = require('node:os')
const path = require('node:path')
const assert = require('node:assert/strict')

const text = fs.readFileSync(
    '.github/workflows/dependency-update-pr.yml',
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
    'require',
    script,
)
const BOT = 'capell-app[bot]'
const lock = '{"packages":[]}\n'
const lockSha = require('node:crypto')
    .createHash('sha1')
    .update(`blob ${Buffer.byteLength(lock)}\0${lock}`)
    .digest('hex')

const proposal = (number, ref, authors = [BOT]) => ({
    number,
    head: { ref, repo: { full_name: 'capell-app/capell' } },
    authors,
})

async function run(
    plan,
    {
        pulls = [],
        closed = [],
        staleBranchAuthor = null,
        branchLockSha = null,
        blobSha = lockSha,
    } = {},
) {
    const directory = fs.mkdtempSync(
        path.join(os.tmpdir(), 'dependency-update-'),
    )
    fs.writeFileSync(path.join(directory, 'plan.json'), JSON.stringify(plan))
    fs.writeFileSync(path.join(directory, 'composer.lock'), lock)
    process.env.PLAN_DIR = directory
    process.env.BOT_LOGIN = BOT
    process.env.WORKFLOW_TOKEN = 'workflow-token'
    const calls = []
    const warnings = []
    const record = (name) => async (args) => {
        calls.push([name, args])
        return { data: {} }
    }
    const github = {
        paginate: async (method, args) => method(args),
        rest: {
            pulls: {
                list: async ({ state, head }) =>
                    state === 'closed'
                        ? closed.filter(
                              (pull) => `capell-app:${pull.head.ref}` === head,
                          )
                        : pulls,
                listCommits: async ({ pull_number }) =>
                    pulls
                        .find((pull) => pull.number === pull_number)
                        .authors.map((login) => ({ author: { login } })),
                update: record('close'),
                create: async (args) => {
                    calls.push(['pull', args])
                    return {
                        data: {
                            number: 99,
                            html_url: 'https://example.test/pull/99',
                        },
                    }
                },
            },
            issues: {
                createComment: record('comment'),
                addLabels: record('label'),
                get: async ({ issue_number }) => ({
                    data: {
                        closed_by: {
                            login: closed.find(
                                (pull) => pull.number === issue_number,
                            ).closedBy,
                        },
                    },
                }),
            },
            repos: {
                getContent: async () => ({ data: { sha: branchLockSha } }),
                getCommit: async () => ({
                    data: { author: { login: staleBranchAuthor } },
                }),
            },
            git: {
                deleteRef: record('delete'),
                getRef: async ({ ref }) => {
                    if (staleBranchAuthor === null) {
                        throw Object.assign(new Error('Not Found'), {
                            status: 404,
                        })
                    }
                    return { data: { ref, object: { sha: 'stale-sha' } } }
                },
                getCommit: async ({ commit_sha }) => ({
                    data: {
                        sha: commit_sha,
                        tree: { sha: `${commit_sha}-tree` },
                    },
                }),
                createBlob: async () => ({ data: { sha: blobSha } }),
                createTree: async (args) => {
                    calls.push(['tree', args])
                    return { data: { sha: 'tree-sha' } }
                },
                createCommit: async (args) => {
                    calls.push(['commit', args])
                    return { data: { sha: 'commit-sha' } }
                },
                createRef: record('ref'),
            },
        },
    }
    const getOctokit = (token) => ({
        rest: {
            actions: {
                createWorkflowDispatch: async (args) =>
                    calls.push(['dispatch', token, args]),
            },
        },
    })
    const core = {
        info() {},
        notice() {},
        warning: (message) => warnings.push(message),
    }
    let error = null
    try {
        await execute(
            github,
            { repo: { owner: 'capell-app', repo: 'capell' }, sha: 'run-sha' },
            core,
            getOctokit,
            require,
        )
    } catch (caught) {
        error = caught
    } finally {
        fs.rmSync(directory, { recursive: true, force: true })
    }
    return { calls, warnings, error, names: calls.map(([name]) => name) }
}

const plan = {
    changed: true,
    branch: 'deps/filament-5.12.5',
    branch_prefix: 'deps/filament-',
    title: 'Update Filament to 5.12.5',
    body: 'body',
    lock_blob_sha: lockSha,
}

;(async () => {
    const fresh = await run(plan)
    assert.equal(fresh.error, null)
    assert.deepEqual(fresh.names, [
        'tree',
        'commit',
        'ref',
        'pull',
        'label',
        'dispatch',
    ])
    assert.deepEqual(fresh.calls[2][1].ref, 'refs/heads/deps/filament-5.12.5')
    // Built on the commit the resolve job read, not on whatever main is now.
    assert.deepEqual(fresh.calls[0][1].base_tree, 'run-sha-tree')
    assert.deepEqual(fresh.calls[1][1].parents, ['run-sha'])
    assert.deepEqual(fresh.calls[4][1].labels, ['dependencies'])
    assert.deepEqual(fresh.calls[5], [
        'dispatch',
        'workflow-token',
        {
            owner: 'capell-app',
            repo: 'capell',
            workflow_id: 'test-full.yml',
            ref: 'deps/filament-5.12.5',
        },
    ])

    const proposed = await run(plan, {
        pulls: [proposal(7, 'deps/filament-5.12.5')],
        branchLockSha: lockSha,
    })
    assert.deepEqual(proposed.calls, [], 'the same lock is proposed once')

    const superseded = await run(plan, {
        pulls: [
            proposal(6, 'deps/filament-5.12.4'),
            proposal(3, 'feature/other'),
        ],
    })
    assert.deepEqual(superseded.names, [
        'comment',
        'close',
        'delete',
        'tree',
        'commit',
        'ref',
        'pull',
        'label',
        'dispatch',
    ])
    assert.equal(superseded.calls[1][1].pull_number, 6)
    assert.equal(superseded.calls[2][1].ref, 'heads/deps/filament-5.12.4')

    const fixed = await run(plan, {
        pulls: [proposal(7, 'deps/filament-5.12.5', [BOT, 'a-developer'])],
        branchLockSha: 'stale',
    })
    assert.deepEqual(
        fixed.calls,
        [],
        'a proposal someone pushed to is never closed or replaced',
    )
    assert.match(fixed.warnings[0], /#7 has commits from someone else/)

    const current = await run(
        { changed: false, branch_prefix: 'deps/filament-' },
        { pulls: [proposal(7, 'deps/filament-5.12.5')] },
    )
    assert.deepEqual(current.names, ['comment', 'close', 'delete'])

    const mismatched = await run(plan, { blobSha: 'other' })
    assert.match(String(mismatched.error), /does not match the plan/)
    assert.equal(mismatched.names.includes('ref'), false)

    const declined = await run(plan, {
        closed: [
            { ...proposal(5, 'deps/filament-5.12.5'), closedBy: 'a-developer' },
        ],
        staleBranchAuthor: BOT,
    })
    assert.deepEqual(
        declined.calls,
        [],
        'a release a person declined is not proposed again',
    )

    const replaced = await run(plan, {
        closed: [{ ...proposal(5, 'deps/filament-5.12.5'), closedBy: BOT }],
    })
    assert.equal(
        replaced.names.includes('pull'),
        true,
        'a proposal the bot closed does not count as declined',
    )

    const leftover = await run(plan, { staleBranchAuthor: BOT })
    assert.deepEqual(leftover.names.slice(0, 2), ['delete', 'tree'])

    const foreign = await run(plan, { staleBranchAuthor: 'a-developer' })
    assert.deepEqual(foreign.calls, [])
    assert.match(foreign.warnings[0], /commits from someone else/)

    console.log('dependency-update-pr proposer: 10 scenarios passed')
})().catch((error) => {
    console.error(error)
    process.exitCode = 1
})
